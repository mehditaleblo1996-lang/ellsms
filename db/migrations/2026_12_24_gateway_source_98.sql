-- «شماره‌ی فرستنده: افزودن/حذف 98» per gateway — docs/sms-gateway-connectors.md §Sender number format.
--
-- ADDITIVE AND INERT: one column whose default ('as_is') sends the sender line exactly as today, on every
-- gateway. An admin turns it on per gateway (Admin → درگاه‌های پیامک → gateway → «شماره‌ی فرستنده (سورس)»):
--   add   — a numeric sender line not starting with 98 is sent as 98<line>
--   strip — a numeric sender line starting with 98 is sent without it
-- Only what goes to the provider changes; the line is stored, priced, routed and shown as before. Idempotent.
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_gateways' AND column_name = 'source_98'
);
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE ellsms_sms_gateways ADD COLUMN source_98 ENUM('as_is','add','strip') NOT NULL DEFAULT 'as_is'",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
