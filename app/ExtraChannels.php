<?php
/**
 * «به Bale هم ارسال شود» and «به تلگرام هم ارسال شود» on the send pages: the SMS goes out as it always
 * did, and the same text also goes to the recipients' Bale (app/BaleGateways.php) and / or from the
 * customer's own Telegram account (app/TelegramUser.php), each at its own price. docs/bale-gateways.md.
 *
 * A choice travels as a short list ('bale,telegram,telegram_ack'): the form's checkboxes now, or the
 * `extra_channels` column of a schedule or an import that leaves later. An option the customer cannot
 * use is shown disabled with the reason.
 */

declare(strict_types=1);

const EXTRA_CHANNELS = ['bale', 'telegram', 'telegram_ack'];

/**
 * @param list<string> $offer which channels this page has
 * @return array<string, array{label:string, reason:?string, price:int}>
 */
function extra_channel_options(array $user, array $offer = ['bale', 'telegram']): array {
    $out = [];
    if (in_array('bale', $offer, true) && balegw_ready()) {
        $o = balegw_offer($user, 'text');
        $out['bale'] = ['label' => 'به Bale هم ارسال شود', 'reason' => $o['reason'], 'price' => $o['price']];
    }
    if (in_array('telegram', $offer, true)) {
        $reason = extra_telegram_problem($user);
        $out['telegram'] = ['label' => 'به تلگرام هم ارسال شود', 'reason' => $reason, 'price' => $reason === null ? tg_user_config($user)['price_text'] : 0];
    }
    return $out;
}

function extra_telegram_problem(array $user): ?string {
    if (!tg_service_enabled()) return 'سرویس تلگرام فعال نیست.';
    if (!tg_user_config($user)['enabled'] || !menu_access_allows($user, 'telegram_send')) return 'سرویس تلگرام برای حساب شما فعال نیست.';
    return tg_accounts_for_user((int)$user['id'], true) === [] ? 'هنوز اکانت تلگرامی وصل نکرده‌اید.' : null;
}

/** The checkboxes of a posted form, as the stored list. */
function extra_channels_from_post(array $post): string {
    return implode(',', array_filter(EXTRA_CHANNELS, static fn(string $c): bool => !empty($post['also_' . $c])));
}

/** @return list<string> */
function extra_channels_parse(?string $csv): array {
    return array_values(array_intersect(EXTRA_CHANNELS, explode(',', (string)$csv)));
}

/** Why the chosen channels cannot carry this send — asked before the SMS goes out — or null. */
function extra_channels_error(array $user, string $csv, int $count, ?string $content): ?string {
    $chosen = extra_channels_parse($csv);
    $options = extra_channel_options($user);
    foreach (['bale' => 'Bale', 'telegram' => 'تلگرام'] as $channel => $name) {
        if (!in_array($channel, $chosen, true)) continue;
        if (!isset($options[$channel])) return "ارسال به {$name} در دسترس نیست.";
        if ($options[$channel]['reason'] !== null) return "ارسال به {$name} ممکن نیست: " . $options[$channel]['reason'];
    }
    if ($content !== null && in_array('bale', $chosen, true) && mb_strlen($content) > BALEGW_MAX_TEXT) return 'متن پیام برای Bale بیش از حد بلند است.';
    if (!in_array('telegram', $chosen, true)) return null;
    if ($count > TG_MAX_RECIPIENTS) return 'ارسال همراه تلگرام حداکثر برای ' . to_persian_digits(number_format(TG_MAX_RECIPIENTS)) . ' گیرنده ممکن است.';
    if (tg_send_needs_ack('notify', $count) && !in_array('telegram_ack', $chosen, true)) {
        return 'برای ارسال تلگرام به این تعداد گیرنده، تیک «احتمال محدود شدن اکانت تلگرامم را می‌پذیرم» را بزنید.';
    }
    return null;
}

/** @return list<array{label:string, count:int, price:int, cost:int}> what the chosen channels add to a preview */
function extra_channels_costs(array $user, string $csv, int $count): array {
    $out = [];
    foreach (extra_channel_options($user) as $channel => $o) {
        if ($o['reason'] !== null || !in_array($channel, extra_channels_parse($csv), true)) continue;
        $out[] = ['label' => $channel === 'bale' ? 'Bale' : 'تلگرام', 'count' => $count, 'price' => $o['price'], 'cost' => $o['price'] * $count];
    }
    return $out;
}

/** Keeps the choice with a send that leaves later. $table is one of the two literals below. */
function extra_channels_store(string $table, int $id, string $csv): void {
    if ($csv === '' || !in_array($table, ['ellsms_schedule', 'ellsms_import_jobs'], true)) return;
    db()->prepare("UPDATE {$table} SET extra_channels = ? WHERE id = ?")->execute([$csv, $id]);
}

/**
 * Queues the copies of an SMS send that was accepted. Never throws: the SMS is already out, so a copy
 * that could not be made is only reported.
 *
 * $what: either ['recipients' => list, 'content' => text] or ['bulk_job_id' => id]; plus originator,
 * source, ref (unique per SMS send: the same ref never makes a second copy) and throttle.
 *
 * @return string a sentence per channel for the page, '' when none was chosen
 */
function extra_channels_send(array $user, string $csv, array $what): string {
    $chosen = extra_channels_parse($csv);
    $info = [];
    if (in_array('bale', $chosen, true)) {
        try {
            $r = balegw_send_create($user, ['kind' => 'text', 'ref_key' => $what['ref']] + $what);
        } catch (Throwable $t) {
            Logger::error('extra_channels.bale_failed', ['ref' => $what['ref'], 'exception' => $t]);
            $r = ['ok' => false, 'error' => 'خطای داخلی.'];
        }
        $info[] = $r['ok'] ? to_persian_digits(number_format((int)$r['count'])) . ' پیام در صف ارسال Bale قرار گرفت.' : 'ارسال به Bale انجام نشد: ' . $r['error'];
    }
    if (in_array('telegram', $chosen, true)) {
        try {
            $r = extra_telegram_send($user, $what, in_array('telegram_ack', $chosen, true));
        } catch (Throwable $t) {
            Logger::error('extra_channels.telegram_failed', ['ref' => $what['ref'], 'exception' => $t]);
            $r = ['ok' => false, 'error' => 'خطای داخلی.'];
        }
        $info[] = $r['ok'] ? to_persian_digits(number_format((int)$r['count'])) . ' پیام در صف ارسال تلگرام قرار گرفت.' : 'ارسال به تلگرام انجام نشد: ' . $r['error'];
    }
    return implode(' ', $info);
}

function extra_telegram_send(array $user, array $what, bool $acknowledged): array {
    if (($problem = extra_telegram_problem($user)) !== null) return ['ok' => false, 'error' => $problem];
    $st = db()->prepare('SELECT id, total FROM ellsms_tg_campaigns WHERE user_id = ? AND client_message_id = ? LIMIT 1');
    $st->execute([(int)$user['id'], $what['ref']]);
    if ($row = $st->fetch()) return ['ok' => true, 'id' => (int)$row['id'], 'count' => (int)$row['total']];
    if (isset($what['bulk_job_id'])) {
        // Only the one-text sends offer Telegram, so any row's text is the send's text.
        $st = db()->prepare('SELECT mobile, content FROM ellsms_bulk_items WHERE job_id = ? ORDER BY id LIMIT ' . (TG_MAX_RECIPIENTS + 1));
        $st->execute([(int)$what['bulk_job_id']]);
        $rows = $st->fetchAll();
        $what['recipients'] = array_column($rows, 'mobile');
        $what['content'] = (string)($rows[0]['content'] ?? '');
    }
    $recipients = array_values(array_diff(array_map('strval', $what['recipients']), array_map('strval', array_keys(line_optout_filter((string)($what['originator'] ?? ''), $what['recipients'])))));
    return tg_campaign_create($user, [
        'kind' => 'notify', 'title' => 'همراه پیامک', 'content' => $what['content'], 'recipients' => $recipients,
        'acknowledged' => $acknowledged, 'source' => 'panel', 'client_message_id' => $what['ref'],
    ]) + ['count' => count($recipients)];
}

/** The checkboxes. $csv = what is ticked now. */
function extra_channels_html(array $user, string $csv = '', array $offer = ['bale', 'telegram']): string {
    require_once __DIR__ . '/views/panel-icons.php';
    $chosen = extra_channels_parse($csv);
    $html = '';
    foreach (extra_channel_options($user, $offer) as $channel => $o) {
        $off = $o['reason'] !== null;
        $html .= '<label class="check composer-check extra-channel' . ($off ? ' is-disabled' : '') . '">'
            . '<input type="checkbox" name="also_' . $channel . '" value="1"' . ($off ? ' disabled' : (in_array($channel, $chosen, true) ? ' checked' : '')) . '>'
            . '<span class="extra-channel-icon">' . panel_icon($channel) . '</span> ' . e($o['label'])
            . ' <span class="hint" style="display:inline">— ' . ($off ? e($o['reason'])
                : ($o['price'] > 0 ? 'هر گیرنده ' . to_persian_digits(number_format($o['price'])) . ' ریال، جدا از هزینه‌ی پیامک' : 'بدون هزینه')) . '</span></label>';
        if ($channel === 'telegram' && !$off) {
            $html .= '<label class="check composer-check extra-channel-ack"><input type="checkbox" name="also_telegram_ack" value="1"' . (in_array('telegram_ack', $chosen, true) ? ' checked' : '') . '>'
                . ' احتمال محدود شدن اکانت تلگرامم را می‌پذیرم <span class="hint" style="display:inline">— برای بیش از ' . to_persian_digits((string)tg_setting_int('tg_promo_warn_threshold', 30)) . ' گیرنده لازم است</span></label>';
        }
    }
    return $html === '' ? '' : '<div class="extra-channels" role="group" aria-label="ارسال همزمان به پیام‌رسان‌ها">' . $html . '</div>';
}
