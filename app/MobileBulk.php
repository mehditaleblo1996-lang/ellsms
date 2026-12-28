<?php
/**
 * ELLSMS — bulk sending from the Android app (docs/mobile-app.md «Bulk sending»): a file picked on the
 * phone, a contact group or a typed list, sent as one bulk job — the same text for everyone, a text per
 * row (نظیر به نظیر) or a template filled from the file's columns (پیامک هوشمند), now or gradually.
 *
 * Everything goes through the panel's own pipeline, exactly as public/new-send.php, p2p-send.php and
 * smart-send.php use it:
 *   - up to import_sync_max_recipients() rows: estimate_bulk_cost() for the preview, bulk_queue_job()
 *     on confirm (the cost is re-derived and the wallet reserved there);
 *   - more rows: the rows are written to a normalized CSV (mobile, text) in the import storage and
 *     handed to import_create_job(); the import workers analyse and price them, the app shows the
 *     result (GET /imports/{id}) and the user confirms it (POST /imports/{id}/confirm →
 *     import_confirm_job()) or cancels it.
 * Same gates as those pages: the send menu, messages.send, the bulk-send plan entitlement for p2p and
 * smart, the KYC gates, the opt-out suffix rule.
 */

declare(strict_types=1);

require_once __DIR__ . '/MobileApi.php';
require_once __DIR__ . '/xlsx_reader.php';

const MOBILE_UPLOAD_TTL_HOURS = 24;
const MOBILE_BULK_KINDS = ['simple', 'p2p', 'smart'];

/* ==========================================================================
   Uploads
   ========================================================================== */

/** Deletes uploads (files and rows) that were never used within MOBILE_UPLOAD_TTL_HOURS. */
function mobile_uploads_housekeeping(): void {
    try {
        $st = db()->query('SELECT id, storage_key FROM ellsms_mobile_uploads WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . MOBILE_UPLOAD_TTL_HOURS . ' HOUR) LIMIT 200');
        foreach ($st->fetchAll() as $r) {
            import_delete_storage((string)$r['storage_key']);
            db()->prepare('DELETE FROM ellsms_mobile_uploads WHERE id = ?')->execute([$r['id']]);
        }
    } catch (Throwable $e) {
        Logger::warning('mobile.uploads.housekeeping_failed', ['error' => $e->getMessage()]);
    }
}

/** The caller's own upload, or 404. */
function mobile_upload_find(array $me, string $id): array {
    if (!preg_match('/^[0-9a-f]{32}$/', $id)) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'فایل پیدا نشد؛ دوباره انتخابش کنید.');
    $st = db()->prepare('SELECT * FROM ellsms_mobile_uploads WHERE id = ? AND user_id = ?');
    $st->execute([$id, (int)$me['id']]);
    $row = $st->fetch();
    if (!$row || !is_file(import_storage_path((string)$row['storage_key']))) {
        mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'فایل پیدا نشد یا منقضی شده است؛ دوباره انتخابش کنید.');
    }
    return $row;
}

/** POST /uploads (multipart: file) — stores an Excel/CSV/TXT file and describes it. */
function mobile_handle_upload(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'new_send', 'send', 'p2p', 'smart');
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    $file = $_FILES['file'] ?? [];
    $valid = import_validate_upload(is_array($file) ? $file : []);
    if (!$valid['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$valid['error']);
    $stored = import_store_upload($file);
    if (!$stored['ok']) mobile_fail(500, ApiResponse::CODE_INTERNAL_ERROR, (string)$stored['error']);
    $key = (string)$stored['storage_key'];
    $count = import_count_rows($key);
    if (!$count['ok']) {
        import_delete_storage($key);
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)($count['error'] ?? 'خواندن فایل ممکن نشد.'));
    }
    if ((int)$count['count'] === 0) {
        import_delete_storage($key);
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'فایل خالی است.');
    }
    if ((int)$count['count'] > import_max_rows()) {
        import_delete_storage($key);
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'تعداد ردیف‌های فایل از سقف مجاز بیشتر است.');
    }
    try {
        $header = array_map(static fn($c): string => trim((string)$c), import_read_header_cells($key));
        $sample = array_map(static fn(array $r): array => array_map(static fn($c): string => mb_substr(trim((string)$c), 0, 120), $r['cells']),
            import_read_row_range($key, 1, 4));
    } catch (Throwable $e) {
        import_delete_storage($key);
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'خواندن فایل ممکن نشد.');
    }
    // The first row is a header when its first cell is not a mobile number (the reader skips it then).
    $hasHeader = $header !== [] && normalize_msisdn(from_persian_digits($header[0])) === null;
    $id = bin2hex(random_bytes(16));
    mobile_uploads_housekeeping();
    db()->prepare('INSERT INTO ellsms_mobile_uploads (id, user_id, storage_key, original_name, total_rows, headers_json) VALUES (?,?,?,?,?,?)')
        ->execute([$id, (int)$me['id'], $key, mb_substr(import_upload_original_name($file), 0, 190), (int)$count['count'], json_encode($hasHeader ? $header : [], JSON_UNESCAPED_UNICODE)]);
    mobile_ok([
        'id' => $id,
        'name' => import_upload_original_name($file),
        'rows' => (int)$count['count'] - ($hasHeader ? 1 : 0),
        'headers' => $hasHeader ? $header : [],
        'columns' => max(count($header), ...array_map('count', $sample ?: [[]])),
        'sample' => array_slice($sample, 0, 3),
    ], [], 201);
}

/* ==========================================================================
   The rows of a bulk send
   ========================================================================== */

/**
 * Streams the send's rows as ['mobile' => raw number, 'content' => text]: typed numbers and a contact
 * group (simple only), then the file — column A the number, and the text from the request (simple),
 * column B (p2p, and smart without a template) or the template filled from the file's columns
 * ({header} → that column; smart).
 *
 * @return Generator<array{mobile:string, content:string}>
 */
function mobile_bulk_rows(array $me, array $req, ?array $upload): Generator {
    $kind = $req['kind'];
    $addOptout = optout_suffix_for_user((int)$me['id']);
    $finish = static fn(string $c): string => optout_suffix_maybe(trim($c), $addOptout);
    if ($kind === 'simple') {
        $content = $finish($req['content']);
        foreach ($req['destinations'] as $d) yield ['mobile' => $d, 'content' => $content];
        if ($req['group'] !== '') {
            $st = db()->prepare('SELECT mobile FROM ellsms_contacts WHERE (organization_id = ? OR (organization_id IS NULL AND user_id = ?)) AND group_name = ?');
            $st->execute([$me['organization_id'] ?? null, $me['id'], $req['group']]);
            while ($c = $st->fetch()) yield ['mobile' => (string)$c['mobile'], 'content' => $content];
        }
    }
    if ($upload === null) return;
    $key = (string)$upload['storage_key'];
    $headers = json_decode((string)$upload['headers_json'], true) ?: [];
    $total = (int)$upload['total_rows'];
    $template = $kind === 'smart' ? $req['template'] : '';
    for ($first = 1; $first <= $total; $first += 2000) {
        foreach (import_read_row_range($key, $first, min($total, $first + 1999)) as $row) {
            $cells = array_map(static fn($c): string => trim((string)$c), $row['cells']);
            $mobile = from_persian_digits($cells[0] ?? '');
            if ($kind === 'simple') {
                $content = $finish($req['content']);
            } elseif ($kind === 'p2p') {
                $content = $finish($cells[1] ?? '');
            } else {
                $vars = [];
                foreach ($headers as $i => $h) {
                    if ($h !== '' && $i > 0) $vars[$h] = $cells[$i] ?? '';
                }
                // The panel's file format (column B = the text with {header} placeholders) when no
                // template is typed in the app.
                $content = $finish(render_bulk_template($template !== '' ? $template : ($cells[1] ?? ''), $vars));
            }
            yield ['mobile' => $mobile, 'content' => $content];
        }
    }
}

/** Reads and checks a POST /bulk body. */
function mobile_bulk_request(array $me, array $body): array {
    $kind = mobile_str($body, 'kind', 10) ?: 'simple';
    if (!in_array($kind, MOBILE_BULK_KINDS, true)) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'نوع ارسال معتبر نیست.');
    $raw = $body['destinations'] ?? [];
    $text = is_array($raw) ? implode("\n", array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $raw)) : (string)$raw;
    $mode = mobile_str($body, 'mode', 10) ?: 'now';
    if (!in_array($mode, ['now', 'gradual'], true)) $mode = 'now';
    return [
        'kind' => $kind,
        'originator' => mobile_str($body, 'originator', 30) ?: user_default_send_originator($me),
        'title' => mobile_str($body, 'title', 190),
        'content' => sms_text_from_form($body['content'] ?? ''),
        'template' => sms_text_from_form($body['template'] ?? ''),
        'destinations' => preg_split('/[\s,;،]+/u', from_persian_digits($text), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        'group' => mobile_str($body, 'group', 80),
        'upload_id' => mobile_str($body, 'upload_id', 40),
        'mode' => $mode,
        'throttle_count' => max(1, min(100000, (int)($body['throttle_count'] ?? 10))),
        'throttle_minutes' => max(1, min(1440, (int)($body['throttle_minutes'] ?? 5))),
    ];
}

/** The send's gates, as on the panel's pages for that kind of send. */
function mobile_bulk_gates(array $me, string $kind): void {
    if ($kind === 'simple') mobile_require_menu($me, 'new_send', 'send');
    else mobile_require_menu($me, $kind);
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    mobile_require_kyc($me, 'sms_send');
    if ($kind !== 'simple') {
        mobile_require_kyc($me, 'high_volume_send');
        if (!mobile_is_admin($me) && !organization_has_entitlement((int)($me['organization_id'] ?? 0), Entitlements::BULK_SEND)) {
            mobile_fail(403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE, 'ارسال گروهی از فایل در پلن فعلی سازمان شما موجود نیست.');
        }
    }
    if (user_has_no_send_line($me)) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, NO_ASSIGNED_LINE_MESSAGE);
}

/**
 * POST /bulk — {kind, originator, content | template, destinations[], group, upload_id, mode,
 * throttle_count, throttle_minutes, title, preview}. preview=true prices a small send without sending;
 * a large one answers {large: true, rows} (its price comes from the import analysis).
 */
function mobile_handle_bulk(array $ctx, array $params): void {
    $me = $ctx['me'];
    $req = mobile_bulk_request($me, $ctx['body']);
    mobile_bulk_gates($me, $req['kind']);
    $upload = $req['upload_id'] !== '' ? mobile_upload_find($me, $req['upload_id']) : null;
    if ($req['kind'] !== 'simple' && $upload === null) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'فایل گیرندگان را انتخاب کنید.');
    if ($req['kind'] === 'simple' && $req['content'] === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'متن پیام خالی است.');
    $preview = !empty($ctx['body']['preview']);

    $estimatedRows = count($req['destinations']) + ($upload ? (int)$upload['total_rows'] : 0);
    if ($req['group'] !== '') {
        $c = db()->prepare('SELECT COUNT(*) FROM ellsms_contacts WHERE (organization_id = ? OR (organization_id IS NULL AND user_id = ?)) AND group_name = ?');
        $c->execute([$me['organization_id'] ?? null, $me['id'], $req['group']]);
        $estimatedRows += (int)$c->fetchColumn();
    }
    if ($estimatedRows === 0) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'هیچ گیرنده‌ای انتخاب نشده است.');
    $title = $req['title'] !== '' ? $req['title'] : ($upload ? (string)$upload['original_name'] : bulk_default_send_title((int)$me['id'], $req['mode'] === 'gradual' ? 'ارسال تدریجی' : 'ارسال دسته‌ای'));
    // A «simple» send is one text for many numbers: «پیامک انبوه» ('onetomany'), not p2p.
    $type = $req['mode'] === 'gradual' ? 'gradual' : ($req['kind'] === 'smart' ? 'smart' : ($req['kind'] === 'simple' ? 'onetomany' : 'p2p'));
    $throttleCount = $req['mode'] === 'gradual' ? $req['throttle_count'] : null;
    $throttleMinutes = $req['mode'] === 'gradual' ? $req['throttle_minutes'] : null;

    // Large: normalized CSV → import job (analysed and priced by the import workers, then confirmed).
    if ($estimatedRows > import_sync_max_recipients()) {
        if ($preview) {
            mobile_ok(['large' => true, 'rows' => $estimatedRows, 'message' => 'این ارسال بزرگ است؛ پس از ثبت، فایل بررسی و هزینه‌ی دقیق برای تأیید شما نمایش داده می‌شود.']);
            return;
        }
        $storageKey = 'imports/' . date('Ymd') . '/' . bin2hex(random_bytes(16)) . '.csv';
        $path = import_storage_path($storageKey);
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0750, true) && !is_dir(dirname($path))) {
            mobile_fail(500, ApiResponse::CODE_INTERNAL_ERROR, 'امکان ساخت مسیر ذخیره‌سازی وجود ندارد.');
        }
        $fh = fopen($path, 'w');
        $written = 0;
        foreach (mobile_bulk_rows($me, $req, $upload) as $row) {
            if ($row['mobile'] === '' || $row['content'] === '') continue;
            fputcsv($fh, [$row['mobile'], $row['content']], ',', '"', '\\');
            $written++;
        }
        fclose($fh);
        if ($written === 0) {
            import_delete_storage($storageKey);
            mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'هیچ ردیف معتبری (شماره و متن) پیدا نشد.');
        }
        $created = import_create_job($me, $type, $req['originator'], $title, $storageKey, $throttleCount, $throttleMinutes, null, null, null, $upload ? (string)$upload['original_name'] : null);
        if (!$created['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$created['error']);
        mobile_upload_consume($upload);
        audit((int)$me['id'], 'mobile.bulk.large', "{$req['kind']} {$written} rows, import #" . $created['job_id']);
        mobile_ok(['status' => 'analyzing', 'import_id' => (int)$created['job_id'], 'rows' => $written,
            'message' => 'فایل در حال بررسی است؛ پس از آماده شدن، هزینه را ببینید و ارسال را تأیید کنید.'], [], 201);
        return;
    }

    // Small: price now, queue on confirm.
    $items = [];
    $skipped = 0;
    foreach (mobile_bulk_rows($me, $req, $upload) as $row) {
        $mobile = normalize_msisdn($row['mobile']);
        if (!$mobile || $row['content'] === '') { $skipped++; continue; }
        $items[] = ['mobile' => $mobile, 'content' => $row['content']];
    }
    if (!$items) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'هیچ ردیف معتبری (شماره و متن) پیدا نشد.');
    if ($preview) {
        $est = estimate_bulk_cost($me, $req['originator'], $items);
        if (!$est['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, cost_preview_reason_message((string)($est['reason'] ?? '')));
        mobile_ok([
            'large' => false,
            'rows' => count($items),
            'skipped' => $skipped,
            'recipients' => $est['recipients'] ?? null,
            'segments' => ['total' => (int)($est['segments']['total'] ?? 0), 'exact' => (bool)($est['segments']['exact'] ?? true)],
            'estimated_cost' => (int)($est['pricing']['estimated_cost'] ?? 0),
            'wallet' => $est['wallet'] ?? null,
            'sample' => array_map(static fn(array $i): array => ['mobile' => $i['mobile'], 'content' => $i['content']], array_slice($items, 0, 3)),
        ]);
        return;
    }
    $result = bulk_queue_job($me, $type, $title, $req['originator'], null, $items, $throttleCount, $throttleMinutes);
    [$ok, $info, $jobId] = $result + [null, null, null];
    if (!$ok) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$info);
    mobile_upload_consume($upload);
    audit((int)$me['id'], 'mobile.bulk', "{$req['kind']} " . count($items) . " rows, job #{$jobId}");
    mobile_ok(['status' => 'queued', 'bulk_job_id' => (int)$jobId, 'rows' => count($items), 'skipped' => $skipped,
        'message' => (string)$info . ($throttleCount ? ' — ' . to_persian_digits((string)$throttleCount) . ' پیام هر ' . to_persian_digits((string)$throttleMinutes) . ' دقیقه.' : '')], [], 201);
}

/** An upload is used once: its file is deleted (the rows now live in the bulk job / import CSV). */
function mobile_upload_consume(?array $upload): void {
    if ($upload === null) return;
    import_delete_storage((string)$upload['storage_key']);
    db()->prepare('DELETE FROM ellsms_mobile_uploads WHERE id = ?')->execute([$upload['id']]);
}

/* ==========================================================================
   Import jobs (large sends) and bulk jobs
   ========================================================================== */

const MOBILE_IMPORT_STATUS_FA = [
    'uploaded' => 'در صف بررسی', 'analyzing' => 'در حال بررسی فایل', 'ready_for_confirmation' => 'آماده‌ی تأیید',
    'queued' => 'در صف ارسال', 'sending' => 'در حال ارسال', 'completed' => 'پایان‌یافته', 'failed' => 'ناموفق', 'cancelled' => 'لغوشده',
];

function mobile_import_job(array $me, int $id): array {
    $job = import_load_job($id, mobile_is_admin($me) ? null : (isset($me['organization_id']) ? (int)$me['organization_id'] : null));
    if ($job === null || (!mobile_is_admin($me) && (int)$job['user_id'] !== (int)$me['id'])) {
        mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این درخواست پیدا نشد.');
    }
    return $job;
}

function mobile_import_payload(array $job): array {
    $bulk = db()->prepare('SELECT id FROM ellsms_bulk_jobs WHERE source_import_job_id = ? ORDER BY id DESC LIMIT 1');
    $bulk->execute([(int)$job['id']]);
    $total = (int)$job['total_rows'];
    return [
        'id' => (int)$job['id'],
        'title' => import_job_display_title($job),
        'status' => (string)$job['status'],
        'status_label' => MOBILE_IMPORT_STATUS_FA[$job['status']] ?? (string)$job['status'],
        'total_rows' => $total,
        'processed_rows' => (int)$job['processed_rows'],
        'percent' => $total > 0 ? min(100, (int)round((int)$job['processed_rows'] / $total * 100)) : 0,
        'valid_rows' => (int)$job['valid_rows'],
        'invalid_rows' => (int)$job['invalid_rows'],
        'duplicate_rows' => (int)$job['duplicate_rows'],
        'blacklisted_rows' => (int)$job['blacklisted_rows'],
        'unpriced_rows' => (int)($job['unpriced_rows'] ?? 0),
        'estimated_cost' => (int)$job['estimated_cost_credits'],
        'error' => $job['error_message'] ? (string)$job['error_message'] : null,
        'can_confirm' => $job['status'] === 'ready_for_confirmation',
        'can_cancel' => in_array($job['status'], ['uploaded', 'analyzing', 'ready_for_confirmation'], true),
        'bulk_job_id' => ($b = (int)$bulk->fetchColumn()) > 0 ? $b : null,
    ];
}

function mobile_handle_import(array $ctx, array $params): void {
    mobile_ok(mobile_import_payload(mobile_import_job($ctx['me'], (int)$params['id'])));
}

function mobile_handle_import_confirm(array $ctx, array $params): void {
    $me = $ctx['me'];
    $job = mobile_import_job($me, (int)$params['id']);
    mobile_bulk_gates($me, 'simple');
    $r = import_confirm_job((int)$job['id'], $me);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.import.confirm', '#' . (int)$job['id']);
    mobile_ok(['status' => 'queued', 'bulk_job_id' => (int)$r['bulk_job_id'], 'message' => 'ارسال تأیید شد و در صف قرار گرفت.']);
}

function mobile_handle_import_cancel(array $ctx, array $params): void {
    $me = $ctx['me'];
    $job = mobile_import_job($me, (int)$params['id']);
    if (!import_cancel_job((int)$job['id'], $me)) mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این درخواست دیگر قابل لغو نیست.');
    audit((int)$me['id'], 'mobile.import.cancel', '#' . (int)$job['id']);
    mobile_ok(['status' => 'cancelled']);
}

const MOBILE_BULK_TYPE_FA = ['p2p' => 'نظیر به نظیر', 'onetomany' => 'پیامک انبوه', 'smart' => 'پیامک هوشمند', 'gradual' => 'ارسال تدریجی', 'aimed' => 'ارسال با کد پستی', 'regional' => 'ارسال منطقه‌ای', 'api' => 'API'];

function mobile_bulk_job_payload(array $j): array {
    $total = (int)$j['total_rows'];
    $done = (int)$j['sent_rows'] + (int)$j['failed_rows'];
    return [
        'id' => (int)$j['id'],
        'title' => (string)($j['title'] ?: ('ارسال #' . $j['id'])),
        'type' => (string)$j['type'],
        'type_label' => MOBILE_BULK_TYPE_FA[$j['type']] ?? (string)$j['type'],
        'status' => (string)$j['status'],
        'status_label' => ['pending' => 'در صف', 'processing' => 'در حال ارسال', 'done' => 'پایان‌یافته', 'cancelled' => 'لغوشده', 'staged' => 'در انتظار تأیید', 'paused' => 'متوقف'][$j['status']] ?? (string)$j['status'],
        'originator' => (string)($j['originator'] ?? ''),
        'total' => $total,
        'sent' => (int)$j['sent_rows'],
        'failed' => (int)$j['failed_rows'],
        'percent' => $total > 0 ? min(100, (int)floor($done / $total * 100)) : 0,
        'throttle' => !empty($j['throttle_count']) ? to_persian_digits((string)$j['throttle_count']) . ' پیام هر ' . to_persian_digits((string)$j['throttle_minutes']) . ' دقیقه' : null,
        'created_at' => jdate_from_utc((string)$j['created_at']),
        'can_cancel' => in_array($j['status'], ['pending', 'processing', 'staged', 'paused'], true),
    ];
}

/** GET /bulk-jobs?page= — the user's bulk sends (all for admins), newest first. */
function mobile_handle_bulk_jobs(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'reports_bulk', 'reports', 'p2p', 'smart', 'new_send');
    $scope = dashboard_scope_user_ids($me);
    $where = "status IN ('pending','processing','done','cancelled','staged','paused')";
    $args = [];
    if ($scope !== null) {
        $where .= ' AND user_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')' . hidden_messages_exclude_sql('bulk_job', 'ellsms_bulk_jobs.id');
        $args = array_values(array_map('intval', $scope));
    }
    $count = db()->prepare("SELECT COUNT(*) FROM ellsms_bulk_jobs WHERE {$where}");
    $count->execute($args);
    $total = (int)$count->fetchColumn();
    [$page, $offset] = pager_offset($total, 20);
    $st = db()->prepare("SELECT * FROM ellsms_bulk_jobs WHERE {$where} ORDER BY id DESC LIMIT 20 OFFSET {$offset}");
    $st->execute($args);
    $imports = [];
    if ($page === 1) {
        $isql = "SELECT * FROM ellsms_import_jobs WHERE status IN ('uploaded','analyzing','ready_for_confirmation')";
        $iargs = [];
        if (!mobile_is_admin($me)) { $isql .= ' AND user_id = ?'; $iargs[] = (int)$me['id']; }
        $is = db()->prepare($isql . ' ORDER BY id DESC LIMIT 10');
        $is->execute($iargs);
        $imports = array_map('mobile_import_payload', $is->fetchAll());
    }
    mobile_ok(['jobs' => array_map('mobile_bulk_job_payload', $st->fetchAll()), 'imports' => $imports],
        ['page' => $page, 'pages' => pager_pages($total, 20), 'total' => $total]);
}

function mobile_bulk_job_find(array $me, int $id): array {
    $st = db()->prepare('SELECT * FROM ellsms_bulk_jobs WHERE id = ?');
    $st->execute([$id]);
    $j = $st->fetch();
    $scope = dashboard_scope_user_ids($me);
    if (!$j || ($scope !== null && !in_array((int)$j['user_id'], $scope, true))) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این ارسال پیدا نشد.');
    return $j;
}

/** GET /bulk-jobs/{id} — progress and the delivery breakdown of one bulk send. */
function mobile_handle_bulk_job(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'reports_bulk', 'reports', 'p2p', 'smart', 'new_send');
    $j = mobile_bulk_job_find($me, (int)$params['id']);
    $st = db()->prepare("SELECT status, delivery_status, COUNT(*) c, COALESCE(SUM(parts),0) p FROM ellsms_bulk_items WHERE job_id = ? GROUP BY status, delivery_status");
    $st->execute([(int)$j['id']]);
    $b = ['delivered' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0, 'cancelled' => 0, 'parts' => 0];
    foreach ($st->fetchAll() as $r) {
        $c = (int)$r['c'];
        $b['parts'] += (int)$r['p'];
        if ($r['status'] === 'sent') {
            if ($r['delivery_status'] === 'delivered') $b['delivered'] += $c;
            elseif (in_array($r['delivery_status'], DASHBOARD_UNDELIVERED, true)) $b['failed'] += $c;
            else $b['sent'] += $c;
        } elseif ($r['status'] === 'failed') $b['failed'] += $c;
        elseif ($r['status'] === 'cancelled') $b['cancelled'] += $c;
        else $b['pending'] += $c;
    }
    $sample = db()->prepare('SELECT content FROM ellsms_bulk_items WHERE job_id = ? ORDER BY id LIMIT 1');
    $sample->execute([(int)$j['id']]);
    mobile_ok(mobile_bulk_job_payload($j) + [
        'breakdown' => $b,
        'delivery_status' => delivery_status_visible($me),
        'sample_content' => (string)($sample->fetchColumn() ?: ''),
        'panel_path' => '/bulk-job.php?id=' . (int)$j['id'],
    ]);
}

function mobile_handle_bulk_job_cancel(array $ctx, array $params): void {
    $me = $ctx['me'];
    $j = mobile_bulk_job_find($me, (int)$params['id']);
    $r = bulk_cancel_campaign((int)$j['id'], $me, 'mobile app cancel');
    if (empty($r['ok'])) mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این ارسال دیگر قابل لغو نیست.');
    audit((int)$me['id'], 'mobile.bulk.cancel', '#' . (int)$j['id']);
    $n = (int)($r['cancelled_items'] ?? 0);
    mobile_ok(['status' => 'cancelled', 'message' => 'ارسال لغو شد' . ($n > 0 ? ' — ' . to_persian_digits(number_format($n)) . ' پیام ارسال‌نشده برگشت خورد.' : '.')]);
}
