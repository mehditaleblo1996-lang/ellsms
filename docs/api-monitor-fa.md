# مرکز پایش API | راه‌اندازی مستقل استیجینگ

این ماژول اختیاری است؛ روی MySQL برنامه، هیچ INSERT اضافی در هر درخواست انجام نمی‌دهد. مسیر مدیر: `/admin/api-monitor`. داده‌ها صرفاً از لاگ جدید Nginx دریافت می‌شوند؛ لاگ قدیمی با داده حساس به آن معرفی نشود. تاریخچه خام حداکثر ۷ روز، تجمیع بدون IP و شناسه ۹۰ روز. وضعیت خالی یا قطع ارتباط به معنی صفر درخواست نیست. هر رکورد Nginx یک درخواست HTTP تکمیل‌شده است؛ معادل تعداد پیامک یا تحویل نیست. صفر فقط برای ثانیه‌های پوشش تأییدشده نشان داده می‌شود. در قطع اتصال شاخص RPS زنده نامعلوم است (خط فاصله). ساعت Nginx و collector باید NTP همگام داشته باشند؛ اختلاف بیش از ۶۰ ثانیه رد می‌شود. صدک‌ها کران بالای هیستوگرام هستند. شناسه سازنده کلید، هویت قطعی انسان درخواست‌دهنده نیست.

## ۱. سرور استیج ELLSMS (collector)

این دستورات فقط در checkout استیج اجرا شوند. از پوشه و فایل env واقعی همان محیط استفاده کنید. ابتدا:

```bash
git switch staging
git pull --ff-only origin staging
sudo python3 ops/api-monitor/setup-secrets.py /etc/ellsms-api-monitor/staging
```

ابزار فقط public key را نمایش می‌دهد؛ private key/رمزها را در چت نفرستید. روی کنسول سرور Nginx اثرانگشت و کلید عمومی میزبان را بخوانید:

```bash
sudo ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
sudo cat /etc/ssh/ssh_host_ed25519_key.pub
```

کلید عمومی میزبان را از کانال مورد اعتماد به سرور collector منتقل کنید. با IP خصوصی واقعی Nginx (نه IP مقصد upstream) و پورت واقعی، خط known_hosts را بسازید؛ اگر پورت ۲۲ نیست قالب `[IP]:PORT` لازم است.

```bash
sudoedit /etc/ellsms-api-monitor/staging/collector/known_hosts
sudo chown 10001:10001 /etc/ellsms-api-monitor/staging/collector/known_hosts
sudo chmod 400 /etc/ellsms-api-monitor/staging/collector/known_hosts
```

نمونه محتوای فایل (جایگزین با کلید تأییدشده): `10.x.x.x ssh-ed25519 AAAA...` . به خروجی ssh-keyscan بدون تأیید مستقل اعتماد نکنید.

## ۲. سرور مجزای Nginx

فایل‌های `ops/api-monitor/edge-pull.py` و `nginx-http.conf` را از checkout استیج با روش انتقال فایل موجودتان منتقل کنید؛ فایل‌های زیر صرفاً نمونه دستور روی همان سرور هستند.

```bash
sudo useradd --system --create-home --home-dir /var/lib/ellsmsmon --shell /bin/sh ellsmsmon
sudo install -d -o root -g root -m 755 /usr/local/libexec /etc/ellsms-api-monitor
sudo install -o root -g root -m 755 edge-pull.py /usr/local/libexec/ellsms-edge-pull
sudo install -d -o root -g ellsmsmon -m 750 /var/log/nginx/ellsms-monitor
# Only traverse the parent; do not grant directory listing or read of other logs.
sudo setfacl -m u:ellsmsmon:--x /var/log/nginx
sudo touch /var/log/nginx/ellsms-monitor/stage-access.log
sudo chown root:ellsmsmon /var/log/nginx/ellsms-monitor/stage-access.log
sudo chmod 640 /var/log/nginx/ellsms-monitor/stage-access.log
printf '%s\n' '{"log":"/var/log/nginx/ellsms-monitor/stage-access.log"}' | sudo tee /etc/ellsms-api-monitor/edge.json >/dev/null
sudo chown root:root /etc/ellsms-api-monitor/edge.json
sudo chmod 644 /etc/ellsms-api-monitor/edge.json
sudo install -d -o root -g root -m 755 /var/lib/ellsmsmon/.ssh
sudoedit /var/lib/ellsmsmon/.ssh/authorized_keys
sudo chown root:root /var/lib/ellsmsmon/.ssh/authorized_keys
sudo chmod 644 /var/lib/ellsmsmon/.ssh/authorized_keys
```

فایل authorized_keys فقط یک خط با کلید عمومی collector دارد:
`restrict,command="/usr/local/libexec/ellsms-edge-pull",from="COLLECTOR_PRIVATE_IP" ssh-ed25519 AAAA... ellsms-monitor-staging`

به انتهای sshd_config یا فایل drop-in معتبر سیستم اضافه کنید. اگر در توزیع شما حساب قفل‌شده مانع public-key auth می‌شود، از روی کنسول یک رمز تصادفی ناشناخته تعیین کنید (هرگز login پسورد را فعال نکنید). کاربر نباید عضو adm/sudo باشد.

```text
Match User ellsmsmon
    AuthenticationMethods publickey
    PasswordAuthentication no
    KbdInteractiveAuthentication no
    PermitTTY no
    DisableForwarding yes
    ForceCommand /usr/local/libexec/ellsms-edge-pull
Match all
```

```bash
sudo sshd -t && sudo systemctl reload ssh
sudo install -o root -g root -m 644 nginx-http.conf /etc/nginx/conf.d/ellsms-monitor-http.conf
```

در location پروکسی **فقط vhost استیج**، هدرها را کنار proxy_set_headerهای فعلی بگذارید. توجه: Nginx دستور access_log را تنها وقتی از سطح بالاتر به ارث می‌برد که در location هیچ access_log تعریف نشده باشد. access_log اختصاصی زیر را دقیقاً در همان سطح log موجود اضافه کنید (مثلاً server)، یا اگر مجبور به location هستید، دستور access_log عادیِ موروثی را هم عیناً در آن location تکرار کنید تا لاگ فعلی قطع نشود. تنظیمات فعلی حذف یا جایگزین نشوند:

```nginx
access_log /var/log/nginx/ellsms-monitor/stage-access.log ellsms_monitor if=$ellsms_monitor_api;
proxy_set_header X-ELLSMS-Monitor-Request-Id $request_id;
include /etc/nginx/snippets/ellsms-stage-monitor-bridge.conf;
proxy_hide_header X-ELLSMS-Monitor-Principal;
```

مقدار فایل bridge-token در سرور collector، از طریق کانال امن به snippet روت منتقل شود. محتوای snippet فقط `proxy_set_header X-ELLSMS-Monitor-Bridge "VALUE";` است. این فایل را با chmod 600 و مالک root نگه دارید؛ آن را در مخزن، لاگ یا چت قرار ندهید. اگر احراز هویت bridge تنظیم نشود، درخواست‌ها بدون شناسه سازمان/کلید ثبت می‌شوند، نه با حدس IP. Nginx هدرهای ارسالی کاربر را overwrite می‌کند و هدر نتیجه را از پاسخ عمومی حذف می‌کند. مسیرهای ناشناخته به /api/other تبدیل می‌شوند؛ query/body و توکن ورود لاگ نمی‌شوند. پروکسی قبلی 10.10.101.237:8080 را تغییر ندهید.

```bash
sudo nginx -t && sudo systemctl reload nginx
```

چرخش لاگ (مسیر زیرشاخه خارج از wildcard رایج /var/log/nginx/*.log است؛ قبل از افزودن، با logrotate -d بررسی کنید):

```text
/var/log/nginx/ellsms-monitor/stage-access.log {
  daily
  maxsize 500M
  rotate 14
  maxage 7
  missingok
  notifempty
  nocompress
  create 0640 root ellsmsmon
  sharedscripts
  postrotate
    /usr/sbin/nginx -s reopen >/dev/null 2>&1 || true
  endscript
}
```

عمداً از copytruncate استفاده نمی‌کنیم؛ در صورت اجبار، collector شکاف را گزارش می‌کند. helper فقط فایل فعال و rotation های ۱ تا ۳۲ بدون gzip را می‌خواند. سقف دیسک edge را مانیتور کنید؛ در ترافیک زیاد logrotate را با فاصله کوتاه‌تر اجرا کنید. SSH از IP collector محدود و ClickHouse بدون پورت عمومی است.

## ۳. فعال‌سازی همان استیج

env استیج (مقادیر نمونه):

```dotenv
API_MONITOR_SECRETS_ROOT=/etc/ellsms-api-monitor/staging
API_MONITOR_SOURCE=staging-edge
API_MONITOR_EDGE_IP=REPLACE_WITH_NGINX_PRIVATE_IP
API_MONITOR_EDGE_PORT=22
API_MONITOR_READ_FROM=end
```

overlay جداست و deploy عادی را تغییر نمی‌دهد. در فایل `.env` استیج که با stage.sh تولید شده، خط‌های موجود را اصلاح کنید (خط تکراری اضافه نکنید):
```dotenv
COMPOSE_FILE=docker-compose.yml:docker-compose.override.yml:docker-compose.stage.yml:docker-compose.api-monitor.yml
COMPOSE_PROJECT_NAME=ellsms-stage
COMPOSE_PROFILES=api-monitor
```
پیش از تغییر، از .env نسخه پشتیبان با مجوز 600 بگیرید. سپس در `/opt/ellsms-stage`:

```bash
docker compose config --quiet
docker compose up -d --build app api-monitor-db api-monitor-reader api-monitor-collector
docker compose ps
```

از این پس برای هر deploy استیج overlay و profile را به دستور Compose همان deploy اضافه کنید؛ حذف overlay از deploy باعث بازگشت برنامه به حالت غیرفعال می‌شود، تاریخچه پاک نمی‌شود. ابتدا با `read_from=end` از لحظه فعال‌سازی شروع کنید؛ `backfill` فقط بازخوانی اولیه حداکثر 16MiB فایل فعال است و روی cursor موجود اثر ندارد. برای توقف collector بدون حذف داده `stop api-monitor-collector` و برای غیرفعال کردن panel اجرای app بدون overlay; به هیچ عنوان down -v نزنید.

## کال‌بک‌ها و بقیه مسیرهای سامانه
علاوه بر API، این مسیرها هم با نام ثابت ثبت می‌شوند: `/mo` (پیامک دریافتی)، `/delivery` (وضعیت تحویل؛ `/dlr` هم همین است)، `/payments/zarinpal/callback`، `/payments/sep/callback` و `/telegram/webhook` (فایل `telegram-webhook.php`). query و بدنه (شماره، متن، توکن) ثبت نمی‌شود.

همه صفحات پنل هم با یک نام مشترک `/web/other` ثبت می‌شوند (بدون فایل‌های ثابت، `/health` و `/metrics`). این درخواست‌ها در همان جمع کل، درصد خطا و هشدارهای API شمرده می‌شوند؛ برای دیدن یک API تنها، فیلتر مسیر را بزنید و برای خاموش‌کردن، خط مربوط را در map اول `nginx-http.conf` کامنت کنید. `/health` (بررسی سلامت) پیش‌فرض خاموش است؛ برای روشن‌کردن، `#` ابتدای خط آن را بردارید.

ارتقا: **اول** collector و reader روی سرور ELLSMS، **بعد** فایل Nginx؛ collector قدیمی این مسیرها را `/api/other` ثبت می‌کند و رکورد ثبت‌شده بعداً اصلاح نمی‌شود.
```bash
docker compose up -d --no-deps --build api-monitor-collector api-monitor-reader
```
سپس `nginx-http.conf` جدید را روی Nginx جایگزین کنید و `sudo nginx -t && sudo systemctl reload nginx` بزنید.

## ۴. تست و حریم خصوصی

در محیط استیج به‌عنوان مدیر وارد شوید و صفحه مرکز پایش API را باز کنید. درخواست‌های آزمایشی شناخته‌شده در استیج ایجاد کنید؛ 429 لبه بدون شناسه و 429 پس از احراز هویت دارای شناسه داخلی است. نمودار زنده ۶۰ ثانیه و جدول پیش‌فرض IP+method+route مربوط به آخرین ثانیهٔ کامل با شمارش دقیق کل، 2xx/429/5xx و میانگین زمان است؛ با زبانه ۶۰ ثانیه، میانگین RPS در ۶۰ ثانیه نمایش داده می‌شود؛ جدول‌های برتر ۱ ساعت اخیر هستند. فیلتر خصوصی با دکمه اعمال و ممیزی صریح انجام می‌شود؛ CSV فقط ۴۰ ردیف همان جدول و به‌صورت پیش‌فرض IP ماسک شده دارد. از مقادیر API identity واقعی یا متن پیامک در تست استفاده نکنید. اگر پوشش ناقص یا collector disconnected است، صفر تفسیر نکنید.

## ۵. هشدار اختیاری

هشدار تلگرامِ «کند بودن API برای یک مشتری» جداست، با روشن‌بودن همین overlay خودکار کار می‌کند و به cron نیاز ندارد: [customer-latency-alerts](customer-latency-alerts.md).

پیش‌فرض خاموش است. پس از تأیید مدیر و تنظیم مقصد هشدار استیج، در env استیج `API_MONITOR_ALERTS_ENABLED=1` و آستانه‌های `API_MONITOR_ALERT_MIN_REQUESTS=100` و `API_MONITOR_ALERT_ERROR_PERCENT=10` را تنظیم کنید؛ app را recreate کنید. سپس فقط در همان سرور با cron هر دقیقه `cd /opt/ellsms-stage && docker compose exec -T app php cron/api-monitor-alerts.php` اجرا شود. هشدارهای قطع ارتباط پایدار، نسبت 429 و 5xx از سیستم incident داخلی استفاده می‌کنند؛ داده خام، IP و کلید ارسال نمی‌شود. فعال‌سازی ارسال واقعی نیاز به تصمیم جداگانه مدیر دارد. هیچ پیام واقعی در تست این ماژول ارسال نمی‌شود.

## نتایج تست ایزوله (داده کاملاً مصنوعی)
- ClickHouse نسخه 26.8.70.13: درج ۱۰۰۰ رکورد، replay همان batch، شمارش دقیق ۱۰۰۰ رکورد؛ 429/499/502/504 هر کدام دقیق ۲۰۰. میانگین کل 42ms، upstream 30ms، کران P50/95/99 برابر 50ms.
- تست یک دقیقه: ۶۰،۰۰۰ رویداد از ۶۰،۰۰۰ ورودی، 60.352 ثانیه، نرخ هدف ۱۰۰۰/ثانیه؛ ۱۰ dashboard هم‌زمان (۳۰۰/۳۰۰ snapshot موفق، بیشترین زمان پاسخ دسته 0.123s)، ۰ شکاف، خطای parse و backlog. این تست از helper فایل محلی، spool و ClickHouse واقعی استفاده کرد؛ تضمین throughput SSH/شبکه یا امکانات سرور واقعی نیست.
- SSH واقعی با OpenSSH client به SSH server آزمایشی محدود: public-key handshake، pin صحیح، رد host key نادرست و رد فرمان دلخواه پاس شد. OpenSSH daemon واقعی روی میزبان Nginx، ACL و nginx -t نیاز به اجرای مرحله ۲ دارد.
- ۷ آزمون Python، PHP lint، JS syntax و صفحه PHP/reader/ClickHouse مصنوعی در مرورگر: عرض ۱۴۴۰ و ۳۹۰ بدون سرریز صفحه، JS بدون خطا، گارد مهمان fixture 403. احراز هویت production یا stage واقعی و Docker runtime در محیط تست اجرا نشده‌اند.
