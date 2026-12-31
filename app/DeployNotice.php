<?php
/**
 * ELLSMS — the Telegram messages of a deploy (docs/telegram-messages.md). deploy.sh describes the
 * deploy as `key=value` lines on the standard input of cron/deploy-notify.php; this file turns them
 * into the message. Pure, apart from reading APP_ENV / APP_URL.
 */

declare(strict_types=1);

const DEPLOY_NOTICE_MAX_COMMITS = 12;

/** What each word of deploy.sh's plan does, in Persian. */
const DEPLOY_NOTICE_ACTIONS = [
    'build_app'  => 'ساخت دوباره‌ی ایمیج پنل و ورکرها',
    'build_smpp' => 'ساخت دوباره‌ی ایمیج SMPP',
    'build_monitor' => 'ساخت دوباره‌ی ایمیج پایش API',
    'build_tg'   => 'ساخت دوباره‌ی ایمیج تلگرام',
    'build_mock' => 'ساخت دوباره‌ی درگاه آزمایشی',
    'schema'     => 'اعمال اسکیمای پایه‌ی دیتابیس',
    'migrations' => 'اجرای مایگریشن‌های دیتابیس',
    'workers'    => 'ری‌استارت ورکرها با کد جدید',
];

/** deploy.sh's STEP => what was going on when it failed. */
const DEPLOY_NOTICE_STEPS = [
    'pull'       => 'دریافت کد از گیت',
    'prebuild'   => 'ساخت ایمیج جدید، پیش از گرفتن کد',
    'premigrate' => 'اجرای مایگریشن‌ها، پیش از گرفتن کد',
    'env'        => 'خواندن تنظیمات (.env)',
    'plan'       => 'تشخیص تغییرها',
    'build'      => 'ساخت ایمیج‌ها',
    'schema'     => 'اعمال اسکیمای پایه',
    'migrations' => 'اجرای مایگریشن‌ها',
    'web'        => 'تعویض نوبتی کانتینرهای وب (app و app2)',
    'containers' => 'بالا آوردن و ری‌استارت سرویس‌ها',
    'status'     => 'بررسی وضعیت سرویس‌ها',
];

/**
 * Pure: `key=value` lines as an array; commit, migration and problem may repeat and become lists.
 *
 * @return array<string, mixed>
 */
function deploy_notice_parse(string $input): array {
    $d = ['commit' => [], 'migration' => [], 'problem' => []];
    foreach (explode("\n", $input) as $line) {
        [$key, $value] = explode('=', trim($line), 2) + [1 => ''];
        if ($key === '') {
            continue;
        }
        if (is_array($d[$key] ?? null)) {
            $d[$key][] = $value;
        } else {
            $d[$key] = $value;
        }
    }
    return $d;
}

/** «پروداکشن (panel.example.com)» */
function deploy_notice_environment(): string {
    $env = (string)env('APP_ENV', 'production');
    $name = ['production' => 'پروداکشن', 'staging' => 'استیجینگ'][$env] ?? $env;
    $host = (string)parse_url(app_url(), PHP_URL_HOST);
    return $name . ($host !== '' ? " ({$host})" : '');
}

/** The message (HTML) for one deploy event: start, success or failed. */
function deploy_notice_html(array $d, ?int $now = null): string {
    $event = (string)($d['event'] ?? '');
    $n = static fn(int $value): string => to_persian_digits(number_format($value));
    $environment = deploy_notice_environment();
    $title = match (true) {
        $event === 'start'     => '🚀 دیپلوی شروع شد',
        $event === 'failed'    => '❌ دیپلوی ناموفق بود',
        $d['problem'] !== []   => '🟡 دیپلوی انجام شد، ولی ' . $n(count($d['problem'])) . ' سرویس مشکل دارد',
        default                => '✅ دیپلوی با موفقیت انجام شد',
    };
    $from = (string)($d['from'] ?? '');
    $to = (string)($d['to'] ?? '');
    $out = ['<b>' . telegram_escape($title) . '</b>', TELEGRAM_DIVIDER, '🌍 محیط: <b>' . telegram_escape($environment) . '</b>'];
    if (($d['branch'] ?? '') !== '') {
        $out[] = '🌿 شاخه: <code>' . telegram_escape((string)$d['branch']) . '</code>';
    }
    if ($to !== '') {
        $out[] = '🔖 نسخه: ' . ($from !== '' && $from !== $to ? '<code>' . telegram_escape($from) . '</code> ⬅️ ' : '') . '<code>' . telegram_escape($to) . '</code>';
    }
    if ($event === 'failed') {
        $step = (string)($d['step'] ?? '');
        $out[] = '💥 مرحله‌ی خطا: <b>' . telegram_escape(DEPLOY_NOTICE_STEPS[$step] ?? $step) . '</b>';
        $out[] = '🔢 کد خروج: <code>' . (int)($d['exit_code'] ?? 1) . '</code>';
    }
    if ($event !== 'start') {
        $out[] = '⏱ مدت: <b>' . telegram_duration((int)($d['seconds'] ?? 0)) . '</b>';
    }
    if ((int)($d['files'] ?? 0) > 0) {
        $out[] = '📄 فایل‌ها: <b>' . $n((int)$d['files']) . '</b> (➕ ' . $n((int)($d['added'] ?? 0)) . ' خط، ➖ ' . $n((int)($d['removed'] ?? 0)) . ' خط)';
    }

    if ($event === 'failed') {
        $out[] = '';
        $out[] = in_array($d['step'] ?? '', ['pull', 'prebuild', 'premigrate', 'env'], true)
            ? '🧯 کد جدید اجرا نشده و سرویس‌ها دست نخورده‌اند.'
            : '🧯 فایل‌های جدید روی سرور هستند ولی دیپلوی کامل نشده است؛ ممکن است وب با کد جدید و ورکرها با کد قبلی کار کنند.';
        $out[] = 'خروجی ترمینال (یا لاگ دیپلوی خودکار) را ببینید و پس از رفع مشکل دوباره <code>./deploy.sh</code> را اجرا کنید.';
    }

    $full = ($d['mode'] ?? '') === 'full';
    $actions = $full ? ['migrations' => 'دیپلوی کامل: ساخت همه‌ی ایمیج‌ها، دیتابیس و همه‌ی سرویس‌ها']
        : array_intersect_key(DEPLOY_NOTICE_ACTIONS, array_flip(preg_split('/\s+/', (string)($d['plan'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)));
    if ($to !== '' && isset($d['mode'])) {
        $out[] = '';
        $out[] = '<b>' . ($event === 'success' ? '🛠 کارهای انجام‌شده' : '🛠 کارهای این دیپلوی') . '</b>';
        foreach ($actions ?: ['فقط فایل‌های جدید؛ هیچ سرویسی ری‌استارت نمی‌شود'] as $word => $action) {
            $out[] = '• ' . $action;
            if ($word !== 'migrations') {
                continue;
            }
            foreach (array_slice($d['migration'], 0, 10) as $migration) {
                $out[] = '  ◦ <code>' . telegram_escape($migration) . '</code>';
            }
            if (count($d['migration']) > 10) {
                $out[] = '  ◦ … و ' . $n(count($d['migration']) - 10) . ' مایگریشن دیگر';
            }
        }
    }

    $total = max((int)($d['commits'] ?? 0), count($d['commit']));
    if ($total > 0) {
        $lines = [];
        foreach (array_slice($d['commit'], 0, DEPLOY_NOTICE_MAX_COMMITS) as $commit) {
            [$hash, $author, $subject] = explode('|', $commit, 3) + ['', '', ''];
            $lines[] = '• ' . telegram_escape(telegram_clip($subject, 110)) . ' — ' . telegram_escape(telegram_clip($author, 40)) . ' <code>' . telegram_escape($hash) . '</code>';
        }
        if ($total > count($lines)) {
            $lines[] = '• … و ' . $n($total - count($lines)) . ' کامیت دیگر';
        }
        $out[] = '';
        $out[] = '<b>📦 تغییرها (' . $n($total) . ' کامیت)</b>';
        $out[] = '<blockquote' . (count($lines) > 4 ? ' expandable' : '') . '>' . implode("\n", $lines) . '</blockquote>';
    } elseif ($event === 'success' && $from !== '' && $from === $to) {
        $out[] = '';
        $out[] = '📦 کد نسبت به دیپلوی قبلی تغییری نداشت.';
    }

    if ($event === 'success') {
        $out[] = '';
        if ($d['problem'] !== []) {
            $out[] = '<b>🩺 سرویس‌های مشکل‌دار</b>';
            foreach (array_slice($d['problem'], 0, 15) as $problem) {
                [$service, $state] = explode('|', $problem, 2) + ['', ''];
                $out[] = '• <code>' . telegram_escape($service) . '</code>: ' . telegram_escape($state);
            }
        } elseif (($d['services'] ?? '') !== '') {
            $out[] = '🩺 سرویس‌ها: <b>' . $n((int)$d['services']) . ' سرویس در حال اجرا</b>، بدون مشکل';
        } else {
            $out[] = '🩺 وضعیت سرویس‌ها خوانده نشد.';
        }
    }
    $out[] = '';
    $out[] = '<i>' . (($d['by'] ?? '') !== '' ? '👤 ' . telegram_escape((string)$d['by']) . ' · ' : '') . '🕒 ' . telegram_time($now) . '</i>';
    return implode("\n", $out);
}

/** Pure: the buttons — the changes on GitHub (deploy.sh sends `repo` only for a github.com remote) and the panel. */
function deploy_notice_links(array $d): array {
    $links = [];
    $repo = (string)($d['repo'] ?? '');
    $to = (string)($d['to'] ?? '');
    if ($to !== '' && preg_match('~^[\w.-]+/[\w.-]+$~', $repo)) {
        $from = (string)($d['from'] ?? '');
        $links['🔍 تغییرها در گیت‌هاب'] = "https://github.com/{$repo}/" . ($from !== '' && $from !== $to ? "compare/{$from}...{$to}" : "commit/{$to}");
    }
    if (($d['event'] ?? '') === 'success') {
        $links['🌐 باز کردن سایت'] = '/';
    }
    return $links;
}
