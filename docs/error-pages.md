# Error pages (صفحه‌های خطا: ۴۰۴، ۴۰۳، ۵۰۰، ۵۰۳ …)

Every HTTP error a visitor can meet shows one designed page: the text beside a phone (above it on
small screens) whose chat holds one sent message, the status code, and an **empty reply bubble** —
nothing came back. The 404 reads «اینجا هیچی نیست».

| Status | Title | Reply bubble |
|---|---|---|
| 404, 410 | «اینجا هیچی نیست», «دیگر اینجا نیست» | empty |
| 401, 403 | «اول باید وارد شوید», «این بخش برای شما باز نیست» | a lock |
| 400, 405, 413, 500, 502 | «درخواست نامعتبر است», «مشکلی پیش آمد», … | empty, with a failed-send «!» beside the message |
| 429, 503, 504 | «کمی آهسته‌تر», «فعلاً در دسترس نیست», «پاسخ دیر کرد» (maintenance: «در حال به‌روزرسانی») | typing dots |

Any other status uses the 400 or 500 text with its own number. Buttons: «بازگشت به داشبورد» (signed
in) or «صفحه‌ی اصلی», plus «صفحه‌ی قبل»; on 429 and 5xx «تلاش دوباره», which is a plain GET of the same
address and never repeats a submitted form.

## Where it is raised

| Source | Path |
|---|---|
| Apache itself: unknown address, denied file, directory listing | `ErrorDocument` lines in `docker/apache-clean-urls.conf` → `public/error.php` |
| The app: no access, record not found, invalid CSRF token | `error_page($status, $message)` |
| Uncaught exception or fatal error | `app/Support/ErrorHandler.php` (adds «کد پیگیری», the request id; with `APP_DEBUG=1` also the trace) |
| Maintenance mode | `app/maintenance.php` |

All of them render `ErrorPage::html()` in `app/Support/ErrorPage.php`.

## Rules

- **In a page, call `error_page(403, 'پیام')`** instead of `http_response_code()` + `exit('…')`;
  `tests/Unit/ErrorPageTest.php` fails on the old form. The message is shown to the user, so it must be
  safe to show.
- **Only browsers opening a page get the HTML** (`Accept` contains `text/html`). Scripts, images and API
  clients get the bare message as `text/plain`. An unknown address under `/api/` answers JSON:
  `{"error":{"code":"not_found","message":"…"}}`. The routes of `/api/v1` keep their own errors
  ([public-api.md](public-api.md)). `ErrorHandler` and maintenance mode always send HTML outside the API.
- **No dependencies.** `ErrorPage` uses no database, session lookup or view, so it renders during a
  database outage. Its CSS is inline; it links only `fonts.css` and falls back to Tahoma.
- **`public/error.php` skips the bootstrap**, and `app/Support/AuditPrepend.php` skips it too: address
  scanners cost no query, session file or audit record.
- **No company name or logo**, because a reseller's own host shows the same page.

## Deploying

No migration and no setting. The `ErrorDocument` lines are baked into the image, so the `app` image must
be rebuilt (`./deploy.sh` does this by itself when `docker/` changed).

## External nginx

nginx runs on another machine, outside the panel's server, so `deploy.sh` does not touch it. Two things
matter there:

1. **`proxy_intercept_errors` stays `off`** (nginx's default). When it is on together with `error_page`,
   nginx replaces the panel's pages and the API's JSON errors with its own.
2. **When the panel's server is down**, nginx answers 502 or 504 itself and the panel cannot show
   anything. `ops/nginx/` holds a static page for that (and JSON for `/api`, `/sms` and the provider
   callbacks). Install it by hand, once, on the nginx machine:
   - copy the folder `ops/nginx/ellsms-error/` to `/etc/nginx/ellsms-error/`;
   - copy `ops/nginx/error-pages-http.conf` to `/etc/nginx/conf.d/` (http context);
   - copy `ops/nginx/error-pages-server.conf` to `/etc/nginx/snippets/` and add
     `include snippets/error-pages-server.conf;` in the panel's `server { }` block;
   - run `nginx -t`, then reload nginx.

   A `location` with its own `error_page` does not inherit this one. `upstream.html` is a static copy of
   the page's look; change it together with `app/Support/ErrorPage.php`.

An upload over nginx's `client_max_body_size` (1 MB by default) is refused by nginx with its own 413
before the panel sees it; the panel accepts up to 30 MB (`post_max_size`), so set it to `30m`. A CDN in
front of nginx shows its own page when nginx itself is unreachable.
