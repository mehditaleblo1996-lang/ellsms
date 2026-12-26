-- ---------------------------------------------------------------------------
-- Stepped low-credit alerts (app/LowCreditAlerts.php, docs/low-credit-alerts.md).
--
-- low_credit_step_type / low_credit_step_value: one alert each time the credit falls another step below
--   the limit; the step is an amount in Rial, or a percentage of the limit. 'none' = the repeated alert
--   as before, which every existing row keeps. Used in the «custom» mode; the platform default's own step
--   is in ellsms_settings (low_credit_default_step_type / _value).
-- low_credit_alert_level: the lowest level (Rial) already alerted; NULL = none since the last top-up.
-- Rerun-safe.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_organization_notification_preferences'
    AND column_name = 'low_credit_step_type'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_organization_notification_preferences
     ADD COLUMN low_credit_step_type VARCHAR(10) NOT NULL DEFAULT ''none'' AFTER low_credit_threshold,
     ADD COLUMN low_credit_step_value BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER low_credit_step_type,
     ADD COLUMN low_credit_alert_level BIGINT UNSIGNED NULL DEFAULT NULL AFTER low_credit_alert_count',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
