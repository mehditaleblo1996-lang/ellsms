<?php
/**
 * ELLSMS — the invoice log («لاگ فاکتور»): who did what to an invoice, when and from which IP
 * (docs/financial-commerce.md «The invoice log»).
 *
 * One row in ellsms_invoice_events per issue, view, payment, admin change and refund. Shown to platform
 * admins on the invoice page. Recording is a log only: before db/migrations/2027_01_02_invoice_events.sql
 * is applied, or when an insert fails, nothing is recorded and the invoice itself is never affected.
 */

declare(strict_types=1);

/** event => label. */
const INVOICE_EVENTS = [
    'issued'        => 'صدور فاکتور',
    'viewed'        => 'مشاهده فاکتور',
    'payment_retry' => 'شروع دوباره‌ی پرداخت',
    'paid'          => 'پرداخت فاکتور',
    'marked_paid'   => 'تأیید دستی پرداخت',
    'disabled'      => 'غیرفعال‌سازی',
    'enabled'       => 'فعال‌سازی',
    'cancelled'     => 'لغو فاکتور',
    'refunded'      => 'بازگشت وجه',
];

/** Opening the same invoice again within this many minutes is the same view. */
const INVOICE_VIEW_REPEAT_MINUTES = 10;

function invoice_log_available(): bool {
    static $has = null;
    if ($has === null) {
        try {
            db()->query('SELECT 1 FROM ellsms_invoice_events LIMIT 0');
            $has = true;
        } catch (Throwable) {
            $has = false;
        }
    }
    return $has;
}

/**
 * Records one event. $userId null = the signed-in user, or the system when there is none (a scheduled
 * job). During a support session the admin behind it is recorded too.
 */
function invoice_event_record(int $invoiceId, string $event, ?int $userId = null, string $note = ''): void {
    if ($invoiceId <= 0 || !isset(INVOICE_EVENTS[$event]) || !invoice_log_available()) return;
    try {
        $userId ??= !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
        $impersonatorId = is_impersonating() ? real_actor_user_id() : null;
        $ip = PHP_SAPI !== 'cli' ? client_ip() : '';
        if ($event === 'viewed') {
            $st = db()->prepare("SELECT 1 FROM ellsms_invoice_events
                                 WHERE invoice_id = ? AND event = 'viewed' AND user_id <=> ? AND impersonator_user_id <=> ? AND ip = ?
                                   AND created_at > UTC_TIMESTAMP() - INTERVAL " . INVOICE_VIEW_REPEAT_MINUTES . ' MINUTE LIMIT 1');
            $st->execute([$invoiceId, $userId, $impersonatorId, $ip]);
            if ($st->fetchColumn() !== false) return;
        }
        db()->prepare('INSERT INTO ellsms_invoice_events (invoice_id, event, user_id, impersonator_user_id, ip, note, created_at)
                       VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())')
            ->execute([$invoiceId, $event, $userId, $impersonatorId, $ip, $note !== '' ? mb_substr($note, 0, 500) : null]);
    } catch (Throwable $e) {
        Logger::warning('invoice.event_record_failed', ['invoice_id' => $invoiceId, 'event' => $event, 'exception' => $e]);
    }
}

/**
 * The log of one invoice, newest first, with usernames.
 *
 * @return list<array{event:string, label:string, user_id:?int, username:string, impersonator:string, ip:string, note:string, created_at:string}>
 */
function invoice_events(int $invoiceId, int $limit = 200): array {
    if (!invoice_log_available()) return [];
    $st = db()->prepare('SELECT event, user_id, impersonator_user_id, ip, note, created_at FROM ellsms_invoice_events
                         WHERE invoice_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$invoiceId]);
    $rows = $st->fetchAll();
    $ids = array_filter(array_merge(array_column($rows, 'user_id'), array_column($rows, 'impersonator_user_id')));
    $names = backend_usernames_by_ids($ids);
    $name = static fn(mixed $id): string => $id === null ? '' : (string)($names[(int)$id] ?? '#' . (int)$id);
    return array_map(static fn(array $r): array => [
        'event' => (string)$r['event'],
        'label' => INVOICE_EVENTS[(string)$r['event']] ?? (string)$r['event'],
        'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
        'username' => $name($r['user_id']),
        'impersonator' => $name($r['impersonator_user_id']),
        'ip' => (string)$r['ip'],
        'note' => (string)($r['note'] ?? ''),
        'created_at' => (string)$r['created_at'],
    ], $rows);
}
