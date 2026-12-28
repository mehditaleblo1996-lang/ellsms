# قرارداد زمان در استعلام پیام

GET و POST مسیر /api/v1/messages/{id}/state هر دو باید created_at، delivered_at و checked_at را برای درخواست، گیرنده و شناسه‌های پنل D و B با ساعت Asia/Tehran و قالب Y-m-d H:i:s نمایش دهد. مقدار null، ترتیب، شناسه‌ها و وضعیت‌ها ثابت بمانند. پاسخ GET و POST این مسیر یکسان است. استعلام جداگانهٔ bulk و OTP، نشست‌های PHP و MySQL، ذخیره‌سازی، ارسال و محاسبات مالی تغییر نکنند. معیار پذیرش، آزمون ساعت معلوم، عبور از نیمه‌شب، نبود گزارش و یکسانی لحظه در نشست‌های مختلف است.

## منشأ داده

- در db/migrations/2026_08_05_public_api.sql زمان درخواست ellsms_api_messages.created_at از TIMESTAMP DEFAULT CURRENT_TIMESTAMP می‌آید. زمان صف در app/ApiDispatch.php با UTC_TIMESTAMP() نوشته می‌شود و منبع پاسخ نیست.
- در 2026_08_01_message_attempts.sql زمان ردیف مستقیم attempted_at از نوع TIMESTAMP با پیش‌فرض CURRENT_TIMESTAMP است. app/ApiDispatchWorker.php هنگام تسویه آن را با NOW() به‌روز می‌کند. استعلام تک‌گیرنده همین زمان را به عنوان created_at نشان می‌دهد. برای ردیف انبوه، db/ellsms_extra.sql ستون ellsms_bulk_items.created_at را TIMESTAMP DEFAULT CURRENT_TIMESTAMP تعریف می‌کند.
- مهاجرت‌های 2026_08_13_sms_gateway_connectors.sql و 2026_08_14_gateway_direct_send_results.sql ستون‌های nullable از نوع TIMESTAMP برای delivered_at و delivery_checked_at می‌سازند. app/Sms/GatewayStatus.php هنگام گرفتن کار نظرسنجی، delivery_checked_at را با NOW() ثبت می‌کند. دریافت DLR بدون نظرسنجی می‌تواند checked_at خالی داشته باشد. delivery_finalized_at با UTC_TIMESTAMP() فیلد دیگری است.
- قرارداد قدیمی مستندات UTC است، ولی db() در app/bootstrap.php منطقهٔ زمانی نشست را تحمیل نمی‌کند. MySQL ستون TIMESTAMP را در منطقهٔ نشست نمایش می‌دهد. برای جلوگیری از تبدیل دوباره، لحظهٔ ذخیره‌شده مستقیماً با UNIX_TIMESTAMP روی خود ستون خوانده و با قواعد تاریخی Asia/Tehran قالب‌بندی می‌شود. زمان خام برای تطبیق ردیف‌های قدیمی حفظ می‌شود.

## زمان تحویل

در GatewayCallbacks.php تابع sms_callback_delivered_at از gateway_receive_time در GatewayReceive.php استفاده می‌کند. زمان عددی ثانیه یا میلی‌ثانیه و زمان دارای منطقه، لحظهٔ مشخص دارند. متن بدون منطقه تهران فرض می‌شود. خروجی پیش از ثبت به UTC تبدیل می‌شود. نظرسنجی GatewayStatus.php مسیر delivered_at پیکربندی‌شده را با strtotime و gmdate می‌خواند. متن بدون منطقه از تنظیم PHP استفاده می‌کند که در docker/Dockerfile تهران است. این دو مسیر در نبود زمان معتبر می‌توانند زمان دریافت را ثبت کنند.

در SMPP، GatewayRuntime.java تاریخ ۱۰ یا ۱۲ رقمی را با منطقهٔ JVM می‌خواند. قالب ۱۰ رقمی دقت دقیقه دارد. Store.java با connectionTimeZone=SERVER و setTimestamp مقدار را در done_at از نوع DATETIME ثبت می‌کند. Smpp.php همان متن یا در نبود آن date را به gateway_status_record می‌دهد. تطابق منطقهٔ نویسنده و نشست برای صحت ثبت اهمیت دارد. استعلام از روی متن گزارش اپراتور منطقه‌ای حدس نمی‌زند و زمان ذخیره‌شده را بازنویسی نمی‌کند.

برای نمونهٔ UTC، 2026-12-27 17:45:37 و 17:45:00 به ترتیب 21:15:37 و 21:15:00 می‌شوند. دقت دقیقه یکی از توضیح‌های ممکن است. بدون گزارش خام و تنظیمات واقعی منبع، دلیل ۳۷ ثانیه اختلاف مشخص نیست. زمان تحویل به زمان ثبت گرد نمی‌شود.
