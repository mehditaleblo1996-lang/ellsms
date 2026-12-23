<?php
/**
 * ELLSMS — how every bot message to the admin's Telegram looks, and the one place that posts it
 * (docs/telegram-messages.md).
 *
 * Senders keep writing plain Persian text («title», then «label: value» lines);
 * telegram_text_to_html() gives it one look: a bold title, a divider, bold values, tap-to-copy
 * codes. The richer cards (alerts, tickets, deploys) are built with telegram_card().
 *
 * Nothing here reads the database: the infrastructure watchdog and the deploy notice use it while the
 * database is down. All text is escaped here, so a customer's «<b>» is shown, never interpreted.
 */

declare(strict_types=1);

const TELEGRAM_DIVIDER = '➖➖➖➖➖➖➖➖';
/** Telegram refuses a message over 4096 characters; the rest is room for headers and links. */
const TELEGRAM_TEXT_MAX = 3500;

function telegram_escape(string $text): string {
    return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Pure: at most $max characters, ending in «…» when something was cut. */
function telegram_clip(string $text, int $max = TELEGRAM_TEXT_MAX): string {
    return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
}

/**
 * Pure: the value of a «label: value» line. A code, line number, host or username becomes tap-to-copy;
 * a link or @name stays plain so Telegram makes it clickable; a short text is bold, a sentence is not.
 */
function telegram_value_html(string $value): string {
    $html = telegram_escape($value);
    if (preg_match('~^(https?://|@|#)~', $value)) {
        return $html;
    }
    if (preg_match('/^[\x21-\x7E]{3,64}$/', $value)) {
        return '<code>' . $html . '</code>';
    }
    return mb_strlen($value) <= 60 ? '<b>' . $html . '</b>' : $html;
}

/** Pure: one body line, with the value of a «label: value» line emphasised. */
function telegram_line_html(string $line): string {
    if (preg_match('/^(\s*[•◦] )?([^:]{1,40}): (\S.*)$/u', $line, $m)) {
        return telegram_escape($m[1] . $m[2]) . ': ' . telegram_value_html($m[3]);
    }
    return telegram_escape($line);
}

/** Pure: several plain lines as HTML; a short line after a blank one is a section heading. */
function telegram_body_html(string $text): string {
    $out = [];
    $previous = null;
    foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
        $heading = $previous === '' && $line !== '' && mb_strlen($line) <= 60
            && !str_contains($line, ':') && !preg_match('/^\s*[•◦]/u', $line);
        $out[] = $heading ? '<b>' . telegram_escape($line) . '</b>' : telegram_line_html($line);
        $previous = trim($line);
    }
    return implode("\n", $out);
}

/** Pure: a plain message («title», then its lines) as the HTML every bot message uses. */
function telegram_text_to_html(string $text): string {
    [$title, $body] = explode("\n", telegram_clip(trim($text)), 2) + [1 => ''];
    return '<b>' . telegram_escape($title) . '</b>' . (trim($body) !== '' ? "\n" . TELEGRAM_DIVIDER . "\n" . telegram_body_html($body) : '');
}

/**
 * Pure: a card. $quote is free text (a customer's message, an alert's explanation) shown as a quote,
 * folded behind «show more» when it is long. $footer lines are small print under the card.
 *
 * @param array<string, string> $fields label => value; empty values are left out
 * @param list<string> $footer
 */
function telegram_card(string $title, array $fields = [], string $quote = '', array $footer = []): string {
    $blocks = ['<b>' . telegram_escape($title) . '</b>' . "\n" . TELEGRAM_DIVIDER];
    $lines = [];
    foreach ($fields as $label => $value) {
        if (trim($value) !== '') {
            $lines[] = telegram_escape((string)$label) . ': ' . telegram_value_html(trim($value));
        }
    }
    if ($lines !== []) {
        $blocks[] = implode("\n", $lines);
    }
    if (trim($quote) !== '') {
        $long = mb_strlen($quote) > 600 || substr_count($quote, "\n") > 9;
        $blocks[] = '<blockquote' . ($long ? ' expandable' : '') . '>' . telegram_body_html(trim($quote)) . '</blockquote>';
    }
    $footer = array_filter($footer, static fn(string $f): bool => $f !== '');
    if ($footer !== []) {
        $blocks[] = implode("\n", array_map(static fn(string $f): string => '<i>' . telegram_escape($f) . '</i>', $footer));
    }
    return $blocks[0] . (count($blocks) > 1 ? "\n" . implode("\n\n", array_slice($blocks, 1)) : '');
}

/** Pure: how bad it is, readable from across the room. */
function telegram_severity_bar(string $severity): string {
    return match ($severity) {
        'emergency' => '🟥🟥🟥 اضطراری',
        'critical'  => '🟧🟧⬜ بحرانی',
        default     => '🟨⬜⬜ هشدار',
    };
}

/** «چهارشنبه ۲ دی ۱۴۰۵ · ۱۴:۳۵», Tehran time. */
function telegram_time(?int $timestamp = null): string {
    $t = (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone(new DateTimeZone('Asia/Tehran'));
    [$jy, $jm, $jd] = gregorian_to_jalali((int)$t->format('Y'), (int)$t->format('n'), (int)$t->format('j'));
    $weekday = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'][(int)$t->format('w')];
    return to_persian_digits("{$weekday} {$jd} " . JALALI_MONTHS[$jm] . " {$jy} · " . $t->format('H:i'));
}

/** Pure: «۴۲ ثانیه», «۵ دقیقه», «۲ ساعت و ۱۰ دقیقه», «۳ روز». */
function telegram_duration(int $seconds): string {
    $minutes = (int)round($seconds / 60);
    $text = match (true) {
        $seconds < 90       => max(1, $seconds) . ' ثانیه',
        $minutes < 90       => $minutes . ' دقیقه',
        $minutes < 48 * 60  => intdiv($minutes, 60) . ' ساعت' . ($minutes % 60 > 0 ? ' و ' . $minutes % 60 . ' دقیقه' : ''),
        default             => intdiv($minutes, 1440) . ' روز',
    };
    return to_persian_digits($text);
}

/**
 * Link buttons (label => URL or panel path), one per row. A path is opened on APP_URL. Telegram refuses
 * the whole message for a link it cannot open, so an address without a public host name is dropped.
 *
 * @param array<string, string> $links
 * @return list<list<array{text: string, url: string}>>
 */
function telegram_link_buttons(array $links): array {
    $rows = [];
    foreach ($links as $label => $url) {
        if (str_starts_with($url, '/')) {
            $url = app_url() . $url;
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        if (preg_match('~^https?://~', $url) && str_contains($host, '.')) {
            $rows[] = [['text' => (string)$label, 'url' => $url]];
        }
    }
    return $rows;
}

/**
 * Posts one HTML message. If Telegram cannot parse it or refuses a button, the same message goes out
 * once more as plain text with its links written out: a formatting problem must never lose an alert.
 *
 * @param array{links?: array<string, string>, keyboard?: list<list<array>>, silent?: bool, reply_to?: int,
 *              connect_timeout_ms?: int, timeout_ms?: int} $options
 * @return array{0: bool, 1: string, 2: int} ok, Telegram's or curl's reason, message id
 */
function telegram_post_html(string $token, string $chat, string $html, array $options = []): array {
    $links = telegram_link_buttons($options['links'] ?? []);
    $keyboard = $options['keyboard'] ?? [];
    $fields = ['chat_id' => $chat, 'text' => $html, 'parse_mode' => 'HTML', 'link_preview_options' => '{"is_disabled":true}'];
    if (!empty($options['silent'])) {
        $fields['disable_notification'] = 'true';
    }
    if ((int)($options['reply_to'] ?? 0) > 0) {
        $fields['reply_parameters'] = json_encode(['message_id' => (int)$options['reply_to'], 'allow_sending_without_reply' => true]);
    }
    $withKeyboard = static fn(array $f, array $rows): array => $rows === [] ? $f
        : $f + ['reply_markup' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];

    $result = telegram_post_once($token, $withKeyboard($fields, array_merge($keyboard, $links)), $options);
    if (!$result['ok'] && $result['code'] === 400 && preg_match('/entit|parse|button|reply_markup|url/i', $result['detail'])) {
        $fields['text'] = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        foreach ($links as [$link]) {
            $fields['text'] .= "\n{$link['text']}: {$link['url']}";
        }
        unset($fields['parse_mode']);
        $result = telegram_post_once($token, $withKeyboard($fields, $keyboard), $options);
    }
    return [$result['ok'], $result['detail'], $result['message_id']];
}

/** @return array{ok: bool, code: int, detail: string, message_id: int} code 0 = Telegram was not reached */
function telegram_post_once(string $token, array $fields, array $options): array {
    if (isset($GLOBALS['__telegram_transport'])) { // tests
        $body = ($GLOBALS['__telegram_transport'])($fields);
        $error = 'unreachable';
    } else {
        $ch = curl_init("https://api.telegram.org/bot{$token}/sendMessage");
        curl_setopt_array($ch, [
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => http_build_query($fields),
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int)($options['connect_timeout_ms'] ?? 8000),
            CURLOPT_TIMEOUT_MS        => (int)($options['timeout_ms'] ?? 15000),
        ]);
        $body = curl_exec($ch);
        $error = str_replace($token, '***', curl_error($ch));
    }
    if (!is_string($body)) {
        return ['ok' => false, 'code' => 0, 'detail' => $error, 'message_id' => 0];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'code' => -1, 'detail' => 'پاسخ نامعتبر از تلگرام', 'message_id' => 0];
    }
    return empty($decoded['ok'])
        ? ['ok' => false, 'code' => (int)($decoded['error_code'] ?? -1), 'detail' => (string)($decoded['description'] ?? 'خطای نامشخص'), 'message_id' => 0]
        : ['ok' => true, 'code' => 200, 'detail' => 'ok', 'message_id' => (int)($decoded['result']['message_id'] ?? 0)];
}
