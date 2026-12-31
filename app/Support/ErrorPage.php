<?php
/**
 * ELLSMS — the one designed page for every HTTP error (docs/error-pages.md).
 *
 * A phone with one sent message, the status code, and an empty reply bubble under it: nothing came
 * back. ops/nginx/ellsms-error/upstream.html is a static copy for the external nginx; keep the look
 * of the two in step.
 * Shown by:
 *  - error_page() below, for a refusal or a missing record inside the app (403, 404, ...);
 *  - app/Support/ErrorHandler.php, for uncaught exceptions and fatal errors (500);
 *  - app/maintenance.php, for maintenance mode (503);
 *  - public/error.php, for the errors Apache itself raises (ErrorDocument, unknown addresses above all).
 *
 * Deliberately dependency-free, like ErrorHandler: no db(), no current_user(), no e(), no view. It has
 * to render when the failure IS the database or a half-loaded bootstrap. The stylesheet it links holds
 * only the webfont; without it the page falls back to Tahoma. It names no company, because the same
 * page is served on a reseller's own host.
 */

declare(strict_types=1);

final class ErrorPage
{
    /** status => [title, default message, scene]. Scenes: empty, locked, failed, waiting. */
    private const PAGES = [
        400 => ['درخواست نامعتبر است', 'این درخواست کامل یا درست نبود. به صفحه‌ی قبل برگردید و دوباره تلاش کنید.', 'failed'],
        401 => ['اول باید وارد شوید', 'برای دیدن این صفحه باید وارد حساب کاربری خود شوید.', 'locked'],
        403 => ['این بخش برای شما باز نیست', 'حساب شما به این صفحه دسترسی ندارد.', 'locked'],
        404 => ['اینجا هیچی نیست', 'صفحه‌ای که دنبالش هستید پیدا نشد. شاید نشانی اشتباه وارد شده، یا صفحه جابه‌جا یا حذف شده باشد.', 'empty'],
        405 => ['این نشانی را نمی‌شود مستقیم باز کرد', 'این نشانی فقط از داخل فرم‌های پنل کار می‌کند.', 'failed'],
        410 => ['دیگر اینجا نیست', 'چیزی که دنبالش هستید حذف شده و دیگر در دسترس نیست.', 'empty'],
        413 => ['حجم ارسالی زیاد است', 'حجم فایل یا داده‌ی ارسالی بیشتر از حد مجاز است.', 'failed'],
        429 => ['کمی آهسته‌تر', 'تعداد درخواست‌ها زیاد بود. چند لحظه صبر کنید و دوباره تلاش کنید.', 'waiting'],
        500 => ['مشکلی پیش آمد', 'متأسفانه مشکلی در پردازش درخواست شما پیش آمد. لطفاً بعداً دوباره تلاش کنید.', 'failed'],
        502 => ['پاسخی نرسید', 'سرویس مقصد پاسخ درستی نداد. چند لحظه‌ی دیگر دوباره تلاش کنید.', 'failed'],
        503 => ['فعلاً در دسترس نیست', 'این سرویس موقتاً در دسترس نیست. چند دقیقه‌ی دیگر دوباره تلاش کنید.', 'waiting'],
        504 => ['پاسخ دیر کرد', 'سرویس مقصد به‌موقع پاسخ نداد. چند لحظه‌ی دیگر دوباره تلاش کنید.', 'waiting'],
    ];

    /** The line under the reply bubble, per scene. */
    private const NOTES = [
        'empty' => 'هیچ پاسخی نیست',
        'locked' => 'این گفت‌وگو قفل است',
        'failed' => 'پیام به جایی نرسید',
        'waiting' => 'منتظر پاسخ…',
    ];

    /** Statuses where trying the same address again can help. */
    private const RETRYABLE = [429, 500, 502, 503, 504];

    /** @return array{0:string, 1:string, 2:string} title, default message, scene */
    private static function page(int $status): array
    {
        return self::PAGES[$status] ?? self::PAGES[$status >= 500 ? 500 : 400];
    }

    public static function defaultMessage(int $status): string
    {
        return self::page($status)[1];
    }

    /**
     * Whether the client is a browser opening a page. Browsers send "text/html" in Accept for a
     * navigation, but not for an image, a download by script or fetch(); those, and API clients, get
     * the message as plain text.
     */
    public static function wantsHtml(): bool
    {
        return stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false;
    }

    /**
     * @param array{title?:string, request_id?:?string, detail?:?string, action?:array{0:string,1:string}} $options
     *        request_id: shown for the user to quote. detail: development-mode dump. action: [href,
     *        label] in place of the home / dashboard button.
     */
    public static function html(int $status, ?string $message = null, array $options = []): string
    {
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        [$title, $default, $scene] = self::page($status);
        $title = $esc($options['title'] ?? $title);
        $message = $esc($message ?? $default);
        $code = strtr((string)$status, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);

        [$href, $label] = $options['action']
            ?? (!empty($_SESSION['uid']) ? ['/dashboard', 'بازگشت به داشبورد'] : ['/', 'صفحه‌ی اصلی']);
        $home = '<a class="ep-btn%s" href="' . $esc($href) . '">' . $esc($label) . '</a>';
        // href="" is a plain GET of the current address: it never repeats a submitted form.
        $actions = in_array($status, self::RETRYABLE, true)
            ? '<a class="ep-btn is-main" href="">تلاش دوباره</a>' . sprintf($home, '')
            : sprintf($home, ' is-main') . '<button class="ep-btn" type="button" id="epBack" hidden>صفحه‌ی قبل</button>';

        $reply = match ($scene) {
            'locked' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8 10.5V7.8a4 4 0 0 1 8 0v2.7M12 14.6v2"/></svg>',
            'waiting' => '<i></i><i></i><i></i>',
            default => '',
        };
        $failed = $scene === 'failed' ? '<b class="ep-fail">!</b>' : '';

        $requestId = !empty($options['request_id'])
            ? '<p class="ep-id">کد پیگیری: <bdi dir="ltr">' . $esc((string)$options['request_id']) . '</bdi></p>'
            : '';
        $detail = isset($options['detail']) ? '<pre class="ep-detail" dir="ltr">' . $esc($options['detail']) . '</pre>' : '';

        return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $title . ' — ' . $code . '</title>'
            . '<link rel="stylesheet" href="/assets/css/fonts.css">'
            . '<style>' . self::CSS . '</style></head>'
            . '<body class="ep"><main class="ep-main"><div class="ep-text">'
            . '<h1>' . $title . '</h1><p class="ep-msg">' . $message . '</p>'
            . '<div class="ep-actions">' . $actions . '</div>'
            . $requestId . '</div>'
            . '<div class="ep-phone is-' . $scene . '" aria-hidden="true">'
            . '<div class="ep-top"><em></em><u></u></div><div class="ep-chat">'
            . '<div class="ep-sent">' . $failed . '<span>' . $code . '</span></div>'
            . '<div class="ep-reply">' . $reply . '</div><small>' . self::NOTES[$scene] . '</small>'
            . '</div><div class="ep-input"></div></div>'
            . $detail . '</main>'
            . '<script>(function(b){if(b&&history.length>1){b.hidden=false;b.onclick=function(){history.back()}}})(document.getElementById("epBack"))</script>'
            . '</body></html>';
    }

    /** Colours are those of the public pages (.lp-body in style.css, docs/landing.md). */
    private const CSS = <<<'CSS'
.ep{margin:0;background:#f8fafa;color:#25292b;font-family:Estedad,Vazirmatn,Tahoma,Arial,sans-serif;line-height:1.9}
.ep *{box-sizing:border-box}
.ep-main{min-height:100vh;min-height:100svh;max-width:1000px;margin:0 auto;padding:48px 32px;display:grid;grid-template-columns:minmax(0,1fr) 300px;align-content:center;align-items:center;gap:40px 88px}
.ep-text{min-width:0}
.ep-phone{height:560px;display:flex;flex-direction:column;overflow:hidden;border:9px solid #25292b;border-radius:44px;background:#fff;box-shadow:0 40px 70px -40px rgba(37,41,43,.55)}
.ep-top{flex:none;display:flex;align-items:center;gap:10px;padding:20px 18px 14px;border-bottom:1px solid #e4eaeb}
.ep-top em{width:34px;height:34px;border-radius:50%;background:#e7f8fa;border:1px solid #b8e8ec}
.ep-top u{width:92px;height:9px;border-radius:5px;background:#e4eaeb}
.ep-chat{flex:1;display:flex;flex-direction:column;gap:14px;padding:22px 16px;background:#f3f7f7}
.ep-chat small{align-self:flex-end;color:#5d696c;font-size:12.5px;animation:ep-in .6s .9s cubic-bezier(.2,.7,.2,1) both}
.ep-sent{align-self:flex-start;display:flex;align-items:center;gap:10px;flex-direction:row-reverse}
.ep-sent span{background:#11b8c5;border-radius:24px 6px 24px 24px;padding:.24em 24px 0;font-size:68px;font-weight:800;line-height:1.2}
.ep-fail{width:26px;height:26px;border-radius:50%;background:#c0392b;color:#fff;display:grid;place-items:center;font-size:16px;line-height:1}
.ep-reply{align-self:flex-end;width:74%;height:84px;border:2px dashed #a9bcbf;border-radius:6px 24px 24px 24px;display:flex;align-items:center;justify-content:center;gap:8px;color:#697477;animation:ep-in .6s .45s cubic-bezier(.2,.7,.2,1) both}
.ep-reply svg{width:32px;height:32px}
.ep-reply i{width:9px;height:9px;border-radius:50%;background:#8fa3a6;animation:ep-dot 1.4s infinite}
.ep-reply i:nth-child(2){animation-delay:.2s}.ep-reply i:nth-child(3){animation-delay:.4s}
.ep-input{flex:none;height:38px;margin:12px 14px 16px;border:1px solid #dbe3e4;border-radius:19px;background:#fff}
.ep h1{margin:0 0 14px;font-size:clamp(28px,5vw,52px);font-weight:800;line-height:1.4}
.ep-msg{margin:0;max-width:30em;color:#566164;font-size:17px;overflow-wrap:anywhere}
@media (max-width:760px){.ep-main{grid-template-columns:minmax(0,1fr);gap:28px;padding:32px 24px}.ep-phone{order:-1;width:270px;height:310px;margin:0 auto;border-bottom:0;border-radius:40px 40px 0 0;box-shadow:none;-webkit-mask-image:linear-gradient(#000 78%,transparent);mask-image:linear-gradient(#000 78%,transparent)}.ep-input{display:none}}
.ep-actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:28px}
.ep-btn{display:inline-flex;align-items:center;min-height:46px;padding:0 22px;border:1px solid #cdd8da;border-radius:14px;background:#fff;color:#25292b;font:inherit;font-weight:700;font-size:15px;text-decoration:none;cursor:pointer;transition:background-color .2s,color .2s,border-color .2s}
.ep-btn[hidden]{display:none}
.ep-btn:hover{border-color:#087f8c;color:#076f7a}
.ep-btn.is-main{background:#11b8c5;border-color:#11b8c5}
.ep-btn.is-main:hover{background:#087f8c;border-color:#087f8c;color:#fff}
.ep-btn:focus-visible{outline:2px solid #087f8c;outline-offset:3px}
.ep-id{margin:26px 0 0;color:#697477;font-size:13px}
.ep-id bdi{user-select:all;font-family:ui-monospace,Consolas,monospace}
.ep-detail{grid-column:1/-1;margin:0;min-width:0;padding:16px;border-radius:14px;background:#1d2123;color:#f2f5f5;font-size:13px;line-height:1.6;text-align:left;white-space:pre-wrap;overflow:auto;max-height:50vh}
@keyframes ep-in{from{opacity:0;transform:translateY(12px)}}
@keyframes ep-dot{0%,60%,100%{opacity:.35}30%{opacity:1}}
@media (prefers-reduced-motion:reduce){.ep-reply,.ep-reply i,.ep-chat small{animation:none}}
CSS;
}

/**
 * Ends the request with an error status: the designed page for a browser, the bare message for
 * everything else (see ErrorPage::wantsHtml()). $message is shown as is, so it must be safe to show.
 *
 * @param array{title?:string, action?:array{0:string,1:string}} $options see ErrorPage::html()
 */
function error_page(int $status, ?string $message = null, array $options = []): never
{
    $html = ErrorPage::wantsHtml();
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: ' . ($html ? 'text/html' : 'text/plain') . '; charset=utf-8');
        header('Cache-Control: no-store');
        header('Vary: Accept', false);
    }
    echo $html ? ErrorPage::html($status, $message, $options) : ($message ?? ErrorPage::defaultMessage($status));
    exit;
}
