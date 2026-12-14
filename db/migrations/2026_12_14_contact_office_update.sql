-- Office phone and address update (ellsms_settings: contact_phone, contact_address).
--
-- The company's phone is now ۰۲۱-۶۶۹۵۰۵۹۱, and the office address is shown without its plak and
-- unit («تهران، خیابان جمهوری، برج آهنگ»). Both appear on /contact (with its map), in the public
-- footer and in the provider block of /terms, /privacy and /refund.
--
-- Unlike 2026_10_27_contact_office_details.sql, this file overwrites the stored values: the
-- company asked for these exact values. Re-running it changes nothing more. Both stay editable
-- under «تنظیمات ← تماس با ما».
SET NAMES utf8mb4;

INSERT INTO ellsms_settings (skey, svalue)
VALUES ('contact_address', 'تهران، خیابان جمهوری، برج آهنگ'),
       ('contact_phone',   '۰۲۱-۶۶۹۵۰۵۹۱')
ON DUPLICATE KEY UPDATE svalue = VALUES(svalue);
