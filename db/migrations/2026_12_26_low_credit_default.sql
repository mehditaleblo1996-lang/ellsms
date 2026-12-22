-- ---------------------------------------------------------------------------
-- Platform default for the low-credit alert (app/LowCreditAlerts.php, docs/low-credit-alerts.md).
--
-- low_credit_use_default = 1: the organization follows the platform default (threshold and channels in
-- ellsms_settings: low_credit_default_*), and low_credit_alert_enabled stays 0. An organization with no
-- row at all follows the default too.
-- low_credit_use_default = 0: its own choice — enabled with its own threshold, or switched off.
--
-- Existing rows keep what they chose. Only "enabled with a zero threshold", which could never alert,
-- moves to the default. Rerun-safe: the application no longer writes that combination.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_organization_notification_preferences'
    AND column_name = 'low_credit_use_default'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_organization_notification_preferences
     ADD COLUMN low_credit_use_default TINYINT(1) NOT NULL DEFAULT 0 AFTER organization_id',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE ellsms_organization_notification_preferences
SET low_credit_use_default = 1, low_credit_alert_enabled = 0
WHERE low_credit_alert_enabled = 1 AND low_credit_threshold = 0;
