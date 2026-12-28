-- docs/alerting.md: an alert key can be resolved any number of times. The old unique key
-- (alert_key, status) allowed one resolved row per key, so the second recovery of the same alert failed
-- and the incident stayed open. Only active incidents need to be unique.
SET @has_col := (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_alert_incidents' AND column_name = 'active_key');
SET @sql := IF(@has_col = 0,
  "ALTER TABLE ellsms_alert_incidents
     ADD COLUMN active_key VARCHAR(180) AS (CASE WHEN status = 'resolved' THEN NULL ELSE CONCAT(status, ':', alert_key) END) STORED,
     ADD UNIQUE KEY uniq_active_key (active_key), ADD KEY idx_alert_key (alert_key, status)", 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_idx := (SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_alert_incidents' AND index_name = 'uniq_active_alert_key');
SET @sql := IF(@has_idx > 0, 'ALTER TABLE ellsms_alert_incidents DROP INDEX uniq_active_alert_key', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
