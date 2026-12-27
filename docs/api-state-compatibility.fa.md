# معیار پذیرش استعلام وضعیت

مرجع نسخهٔ 240e046b097b0a9ae9de24c50d1e5e7f95e2c0c3 است. فقط نمایش عمومی وضعیت در GET و POST مسیر /api/v1/messages/{id}/state برای شناسهٔ درخواست و گیرنده تغییر کند. ذخیره‌سازی، گزارش مدیر، هزینه، صف، ارسال و رسید اولیه ثابت بمانند.

- کلیدهای data دقیقاً id، send_status، state، final، summary، recipients، created_at و کلیدهای هر گیرنده id، destination، state، delivered_at، checked_at باشند. هشت شمارندهٔ ثابت به ترتیب delivered، undelivered، sent، failed، unknown، not_available، queued، cancelled باشند.
- send_status همان وضعیت رسید ارسال است. تا تعیین تکلیف، sent برای پذیرش صف همان معنای رسید اولیه را دارد و پذیرش اپراتور را تضمین نمی‌کند. وضعیت واقعی صف در گیرنده queued و در جمع sending است. ابهام ارسال با unknown مشخص می‌شود. در هر دو حالت final=false است.
- رد داخلی یا شکست پیش از پذیرش درگاه در گیرنده failed و در استعلام تکی با send_status=failed و state=undelivered نمایش داده شود. گزارش منفی پس از پذیرش در گیرنده undelivered است. علت رد، کد خام، reason و rejected به خروجی اضافه نشوند. نمونهٔ ۱۰۰ مقصد با ۹۸ پذیرش و دو رد باید summary.sent=98 و summary.failed=2 داشته باشد.
- آزمون HTTP با شناسه‌های ثابت، کنترل مالکیت و مجوز، بررسی همهٔ کلیدها و مقادیر، گزارش تحویل، ارسال مبهم و نمونه‌های قدیمی همزمان و انبوه اجرا شود.
