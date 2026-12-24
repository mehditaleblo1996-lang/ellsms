-- Install the operator-requested 11/12 confirmation texts, and keep historical reports/ledger unchanged.
-- The literal line token is expanded at send/report time, not the recipient's number.
SET NAMES utf8mb4;
INSERT INTO ellsms_settings (skey, svalue) VALUES
 ('line_optout_stop_text', CONCAT('مشترک گرامی', CHAR(10), 'عضویت شما لغو گردید.', CHAR(10), 'فعالسازی مجدد ارسال عدد 12')),
 ('line_optout_start_text', CONCAT('مشترک گرامی', CHAR(10), 'شماره شما به لیست باشگاه مشتریان {line} اضافه شد'))
ON DUPLICATE KEY UPDATE svalue = VALUES(svalue);
