-- Separate, default-off toggle for the confirmation ELLSMS sends itself for 11/12.
-- No change to optout_confirm_by_gateway, optout_confirm_parts, billing, or subscriptions.
-- Additive and rerun-safe; existing gateways are deliberately off until individually enabled.
SET NAMES utf8mb4;
SET @c = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_gateways' AND column_name = 'optout_confirm_by_ellsms');
SET @sql = IF(@c = 0, 'ALTER TABLE ellsms_sms_gateways ADD COLUMN optout_confirm_by_ellsms TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
