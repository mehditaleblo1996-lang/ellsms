# راه‌اندازی مرکز پایش API | اصلی (Production)
قابلیت اختیاری است؛ دریافت کد به‌تنهایی آن را روشن نمی‌کند. مسیر پنل مدیر: `/admin/api-monitor`. از لاگ جدید اختصاصی شروع می‌کند، نه لاگ قدیمی. اصلی و استیج حساب SSH، تنظیمات، مسیر فایل، کلیدهای مستقل و Compose project/volume جدا دارند. [راهنمای استیج](api-monitor-fa.md) برای اصلی استفاده نشود.

## ۱. سرور اصلی ELLSMS: یک بار کلید بسازید
```bash
cd /opt/ellsms
git pull --ff-only origin main
sudo python3 ops/api-monitor/setup-secrets.py /etc/ellsms-api-monitor/production
```
فقط خط public key خروجی را به Nginx منتقل کنید. همه رمزها و private key خودکار در مسیر بالا ساخته می‌شوند. در چت نفرستید. ابزار در اجرای دوباره فایل‌های موجود را بازنویسی نمی‌کند.

سه مقدار واقعی لازم دارید: `NGINX_IP` آدرس خصوصی خود سرور Nginx (نه upstream 10.10.101.237:8080)، `SSH_PORT` معمولاً 22، و `COLLECTOR_IP` آدرس سرور ELLSMS که Nginx از آن SSH را می‌بیند (معمولاً IP خروجی میزبان Docker).

## ۲. سرور Nginx: حساب محدود، لاگ و SSH
فایل‌های `ops/api-monitor/edge-pull.py` و `ops/api-monitor/nginx-http.conf` را از مخزن اصلی با روش انتقال امن مدیریتی خود به Nginx منتقل کنید. در همان پوشه:

```bash
sudo apt-get install -y acl
id ellsmsmon-prod >/dev/null 2>&1 || sudo useradd --system --user-group --create-home --home-dir /var/lib/ellsmsmon-prod --shell /bin/sh ellsmsmon-prod
sudo chown root:root /var/lib/ellsmsmon-prod
sudo chmod 755 /var/lib/ellsmsmon-prod
sudo install -d -o root -g root -m 755 /usr/local/libexec /etc/ellsms-api-monitor
sudo install -o root -g root -m 755 edge-pull.py /usr/local/libexec/ellsms-edge-pull-prod
sudo install -d -o root -g ellsmsmon-prod -m 750 /var/log/nginx/ellsms-monitor-prod
sudo setfacl -m u:ellsmsmon-prod:--x /var/log/nginx
sudo touch /var/log/nginx/ellsms-monitor-prod/api-access.log
sudo chown root:ellsmsmon-prod /var/log/nginx/ellsms-monitor-prod/api-access.log
sudo chmod 640 /var/log/nginx/ellsms-monitor-prod/api-access.log
printf '%s\n' '{"log":"/var/log/nginx/ellsms-monitor-prod/api-access.log"}' | sudo tee /etc/ellsms-api-monitor/production-edge.json >/dev/null
sudo chown root:root /etc/ellsms-api-monitor/production-edge.json
sudo chmod 644 /etc/ellsms-api-monitor/production-edge.json
sudo install -d -o root -g root -m 755 /var/lib/ellsmsmon-prod/.ssh
sudoedit /var/lib/ellsmsmon-prod/.ssh/authorized_keys
sudo chown root:root /var/lib/ellsmsmon-prod/.ssh/authorized_keys
sudo chmod 644 /var/lib/ellsmsmon-prod/.ssh/authorized_keys
```

فایل authorized_keys فقط خط زیر است؛ IP و کلید عمومی مرحله ۱ را جایگزین کنید:
```text
restrict,from="COLLECTOR_IP",command="/usr/local/libexec/ellsms-edge-pull-prod --production" ssh-ed25519 AAAA... ellsms-monitor-production
```
فایل `/etc/ssh/sshd_config.d/90-ellsms-monitor-prod.conf` (اگر Include فعال نیست به انتهای sshd_config اضافه کنید، سایر تنظیمات حفظ شوند):
```text
Match User ellsmsmon-prod
    AuthenticationMethods publickey
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    PermitTTY no
    DisableForwarding yes
    ForceCommand /usr/local/libexec/ellsms-edge-pull-prod --production
Match all
```
```bash
sudo sshd -t && sudo systemctl reload ssh
sudo ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
sudo cat /etc/ssh/ssh_host_ed25519_key.pub
```
اثر انگشت و public host key را از این کنسول معتبر برای مرحله بعد نگه دارید. حساب محدود به خواندن لاگ اصلی است، نه root، shell، یا لاگ استیج. اگر حساب قفل‌شده مانع public-key auth شود، از کنسول یک رمز تصادفی ناشناخته تعیین کنید؛ PasswordAuthentication را فعال نکنید.

## ۳. سرور ELLSMS: تأیید کلید میزبان
```bash
sudoedit /etc/ellsms-api-monitor/production/collector/known_hosts
sudo chown 10001:10001 /etc/ellsms-api-monitor/production/collector/known_hosts
sudo chmod 400 /etc/ellsms-api-monitor/production/collector/known_hosts
```
محتوا: `NGINX_IP ssh-ed25519 AAAA...` برای پورت ۲۲، یا `[NGINX_IP]:SSH_PORT ssh-ed25519 AAAA...` برای پورت دیگر. از کلید میزبان تأییدشده مرحله ۲ استفاده کنید، نه ssh-keyscan تأییدنشده.

## ۴. Nginx: فقط vhost اصلی ELLSMS
در پوشه فایل انتقال داده شده:
```bash
sudo install -o root -g root -m 644 nginx-http.conf /etc/nginx/conf.d/ellsms-monitor-http.conf
```
این فایل global یک بار نصب شود (اگر استیج هم از همین فایل استفاده می‌کند، نسخه تکراری نسازید). دستور زیر را دقیقاً کنار access_log عادی و در همان context اضافه کنید؛ اگر داخل location گذاشته شود، access_log عادی موروثی را نیز همانجا صریحاً تکرار کنید تا قطع نشود.
```nginx
access_log /var/log/nginx/ellsms-monitor-prod/api-access.log ellsms_monitor if=$ellsms_monitor_api;
```
در location پروکسی اصلی، کنار هدرهای موجود، بدون تغییر proxy_pass یا دیگر هدرها:
```nginx
proxy_set_header X-ELLSMS-Monitor-Request-Id $request_id;
include /etc/nginx/snippets/ellsms-production-monitor-bridge.conf;
proxy_hide_header X-ELLSMS-Monitor-Principal;
```
روی **سرور ELLSMS اصلی** فایل root-only bridge را بدون چاپ توکن بسازید:
```bash
sudo python3 - <<'PY'
from pathlib import Path
import os
os.umask(0o077)
token=Path('/etc/ellsms-api-monitor/production/app/bridge-token').read_text().strip()
with Path('/root/ellsms-production-monitor-bridge.conf').open('x') as out:
    out.write('proxy_set_header X-ELLSMS-Monitor-Bridge "' + token + '";\n')
PY
```
این فایل را با کانال انتقال امن مدیریتی به Nginx منتقل کنید. روی Nginx:
```bash
sudo install -o root -g root -m 600 ellsms-production-monitor-bridge.conf /etc/nginx/snippets/ellsms-production-monitor-bridge.conf
sudo nginx -t && sudo systemctl reload nginx
```
فایل موقت انتقال را امن پاک کنید. توکن bridge برای نسبت دادن معتبر به سازمان/کلید است و کلید API مشتری نیست. متن پیامک، شماره مخاطب، query و secret در لاگ اختصاصی نیست.

فایل `/etc/logrotate.d/ellsms-monitor-prod`:
```text
/var/log/nginx/ellsms-monitor-prod/api-access.log {
    daily
    maxsize 500M
    rotate 14
    maxage 7
    missingok
    notifempty
    nocompress
    create 0640 root ellsmsmon-prod
    sharedscripts
    postrotate
        /usr/sbin/nginx -s reopen >/dev/null 2>&1 || true
    endscript
}
```
قبل از فعال کردن `sudo logrotate -d /etc/logrotate.d/ellsms-monitor-prod` اجرا کنید. در ترافیک زیاد فاصله اجرای logrotate را کوتاه کنید؛ copytruncate یا فشرده‌سازی فایل هنوز خوانده‌نشده توصیه نمی‌شود. ساعت Nginx و ELLSMS را با NTP هماهنگ کنید.

## ۵. تنظیم .env و فعال‌سازی روی سرور ELLSMS
`/opt/ellsms/.env` را با ادیتور باز کنید، ابتدا نسخه پشتیبان محافظت‌شده بگیرید. IP و پورت واقعی را جایگزین کنید:
```dotenv
API_MONITOR_ENVIRONMENT=production
API_MONITOR_SECRETS_ROOT=/etc/ellsms-api-monitor/production
API_MONITOR_SOURCE=production-edge
API_MONITOR_EDGE_IP=NGINX_IP
API_MONITOR_EDGE_PORT=22
API_MONITOR_READ_FROM=end
API_MONITOR_ALERTS_ENABLED=0
```
**نام Compose project اصلی را تغییر ندهید.** اگر COMPOSE_FILE از قبل هست، فقط `:docker-compose.api-monitor.yml` را به انتهای همان لیست اضافه کنید؛ اگر COMPOSE_PROFILES از قبل هست، فقط `,api-monitor` اضافه کنید. اگر هیچ کدام تنظیم نشده و از دو فایل پیش‌فرض استفاده می‌کنید:
```dotenv
COMPOSE_FILE=docker-compose.yml:docker-compose.override.yml:docker-compose.api-monitor.yml
COMPOSE_PROFILES=api-monitor
```
فایل docker-compose.stage.yml هرگز در اصلی فعال نشود.

اول بررسی بدون تغییر:
```bash
cd /opt/ellsms
docker compose config --quiet
```
هنگامی که آماده فعال‌سازی هستید (app نیز recreate می‌شود؛ در زمان مناسب اجرا کنید):
```bash
docker compose up -d --build app health-watchdog api-monitor-db api-monitor-reader api-monitor-collector
docker compose ps api-monitor-db api-monitor-reader api-monitor-collector app
docker compose logs --tail=30 api-monitor-collector
```
به پنل مدیر `/admin/api-monitor` بروید. از همین لحظه می‌خواند، لاگ قبلی بارگیری نمی‌شود. هر رکورد تکمیل HTTP است، نه تعداد پیامک یا تحویل. صفر تنها در ثانیه پوشش معتبر معنی دارد؛ قطع اتصال مقدار نامعلوم است. هشدارهای 429 و 5xx پیش‌فرض خاموش‌اند؛ هشدار تلگرامِ کندی API برای هر مشتری با روشن‌شدن همین overlay فعال می‌شود ([customer-latency-alerts](customer-latency-alerts.md)).

توقف جمع‌آوری بدون پاک کردن تاریخچه: `docker compose stop api-monitor-collector`. برای غیرفعال‌کردن پنل، overlay اختیاری و پروفایل مرتبط را از env بردارید و app را طبق رویه جاری recreate کنید. هرگز `down -v` نزنید.

## پوشش مسیرهای API و پیامک
از این نسخه، /api/v1، /api/mobile/v1 و /sms/url_send.html (و مسیرهای ناشناخته با نام ثابت /api/other یا /sms/other) در لاگ اختصاصی هستند. هیچ query یا credential ثبت نمی‌شود. /sms/url_send.html ممکن است حتی برای خطای ارسال، HTTP 200 برگرداند؛ شمارش HTTP موفق به معنی ارسال یا تحویل موفق پیامک نیست. شناسه معتبر حساب legacy و موبایل فقط بعد از ارتقای اختیاری زیر ثبت می‌شود و با شناسه سازنده کلید API اشتباه گرفته نمی‌شود.

## کال‌بک‌ها و بقیه مسیرهای سامانه
علاوه بر API، این مسیرها هم با نام ثابت ثبت می‌شوند: `/mo` (پیامک دریافتی)، `/delivery` (وضعیت تحویل؛ `/dlr` هم همین است)، `/payments/zarinpal/callback`، `/payments/sep/callback` و `/telegram/webhook` (فایل `telegram-webhook.php`). query و بدنه (شماره، متن، توکن) ثبت نمی‌شود.

همه صفحات پنل هم با یک نام مشترک `/web/other` ثبت می‌شوند (بدون فایل‌های ثابت، `/health` و `/metrics`). این درخواست‌ها در همان جمع کل، درصد خطا و هشدارهای API شمرده می‌شوند؛ برای دیدن یک API تنها، فیلتر مسیر را بزنید و برای خاموش‌کردن، خط مربوط را در map اول `nginx-http.conf` کامنت کنید. `/health` (بررسی سلامت) پیش‌فرض خاموش است؛ برای روشن‌کردن، `#` ابتدای خط آن را بردارید.

ارتقا: **اول** collector و reader روی سرور ELLSMS، **بعد** فایل Nginx؛ collector قدیمی این مسیرها را `/api/other` ثبت می‌کند و رکورد ثبت‌شده بعداً اصلاح نمی‌شود.
```bash
docker compose up -d --no-deps --build api-monitor-collector api-monitor-reader
```
سپس `nginx-http.conf` جدید را روی Nginx جایگزین کنید و `sudo nginx -t && sudo systemctl reload nginx` بزنید.

## ارتقای اختیاری: کاربر احرازشده legacy و موبایل
پس از نصب نسخه جدید، می‌توانید علاوه بر IP و route، شناسه داخلی **کاربر واقعاً احرازشده** را در جدول «کاربران احرازشده» و فیلتر خصوصی آن ببینید. این شناسه از username ادعایی یا IP حدس زده نمی‌شود؛ فقط بعد از بررسی واقعی رمز و اجازه پنل در /sms/url_send.html یا اعتبارسنجی توکن و حساب فعال در API موبایل ثبت می‌شود. در API کلیددار، شناسه سازنده کلید همچنان جداست و هویت درخواست‌دهنده انسانی فرض نمی‌شود. 429 قبل از احراز، درخواست بدون توکن، و خطای احراز هویت، بدون شناسه می‌مانند.

برای فعال‌کردن این فیلد در پایگاه **موجود** مرکز پایش، روی سرور ELLSMS اصلی، پس از دریافت نسخه‌ای که فایل زیر را دارد و وقتی آماده ارتقا هستید:

```bash
cd /opt/ellsms
git pull --ff-only origin main
docker compose exec -T api-monitor-db clickhouse-client --multiquery < ops/api-monitor/identity-migration.sql
docker compose build app api-monitor-collector api-monitor-reader
docker compose up -d --no-deps --force-recreate app api-monitor-collector api-monitor-reader
```

این ALTER فقط دو ستون به جدول raw موجود اضافه می‌کند؛ دوباره اجراشدن آن مجاز است، تاریخچه پاک نمی‌شود، MySQL برنامه و جدول تجمیعی ۹۰روزه تغییر نمی‌کنند. app دوباره ساخته می‌شود؛ در زمان مناسب اجرا کنید. قبل/بعد، اگر migration اجرا نشده باشد جمع‌آوری HTTP همچنان کار می‌کند اما فیلتر کاربر احرازشده «نیاز به ارتقا» نشان می‌دهد و هویت‌هایی که بدون ستون لازم دریافت شده‌اند قابل بازیابی نیستند. داده‌های پیش از ارتقا را با IP به کاربر نسبت نمی‌دهیم.

در Nginx هیچ فرمت یا مسیر جدیدی برای این مرحله لازم نیست. هدرهای bridge/request-id در بخش ۴ باید همچنان overwrite شوند و هدر principal با proxy_hide_header از پاسخ عمومی حذف شود. assertion کاربر جدید AES-256-GCM رمزشده با nonce تصادفی و request-id به‌عنوان داده همراه است؛ حتی اگر پنهان‌سازی در پراکسی اشتباه شده باشد، متن شناسه کاربر در هدر نیست. رمزگشایی فقط روی collector، با کلید مشتق از bridge-token اختصاصی همین محیط انجام می‌شود. اگر رمزگشایی، نوع مسیر، شناسه درخواست یا زمان صدور نامعتبر شد (حداکثر ۳۰۰ ثانیه تا تکمیل HTTP، حداکثر ۵ ثانیه اختلاف آینده)، هویت نامشخص می‌ماند و پردازش API قطع نمی‌شود.

در صورت چرخش bridge-token، توکن جدید را به‌صورت هماهنگ و امن در app، collector و snippet Nginx جایگزین کنید و collector را restart کنید؛ شناسه‌های رمز‌شده با کلید قبلی دیگر پذیرفته نمی‌شوند، اما شمارش HTTP باقی می‌ماند. این توکن نباید در چت، Git یا لاگ چاپ شود. ستون‌های هویت فقط در raw هفت‌روزه و پنل مدیر با ممیزی انتخاب فیلتر موجود هستند؛ ۹۰ روز تجمیعی هیچ شناسه کاربر ندارد.
