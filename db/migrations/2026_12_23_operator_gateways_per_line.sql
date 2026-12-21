-- Dedicated gateway per operator, optionally for ONE sending line — docs/operator-gateways.md.
--
-- ellsms_sms_operator_gateways gains `sender`: '' (the default, every existing row) = every line, as before;
-- a line number = only messages sent from that line. Key becomes (sender, operator_id).
--
-- Then the Irancell / Rightel choice made by 2026_12_22_smpp_armaghan_mtn_rightel.sql is narrowed to the
-- line 98500040957831: only that line's Irancell and Rightel recipients go through smpp_armaghan_mtn /
-- smpp_armaghan_rightel; every other line sends them as it did before those gateways existed. A row the
-- admin pointed at another gateway in the panel is left alone. Idempotent.
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_operator_gateways' AND column_name = 'sender'
);
-- The operator foreign key keeps its own index once the primary key no longer starts with operator_id.
SET @idx_exists = (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_operator_gateways' AND index_name = 'idx_operator_gateways_operator'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE ellsms_sms_operator_gateways ADD KEY idx_operator_gateways_operator (operator_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql = IF(@col_exists = 0,
  "ALTER TABLE ellsms_sms_operator_gateways ADD COLUMN sender VARCHAR(32) NOT NULL DEFAULT '' FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (sender, operator_id)",
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE ellsms_sms_operator_gateways og
  JOIN ellsms_sms_gateways g ON g.id = og.gateway_id
   SET og.sender = '98500040957831'
 WHERE og.sender = ''
   AND g.code IN ('smpp_armaghan_mtn', 'smpp_armaghan_rightel')
   AND NOT EXISTS (SELECT 1 FROM (SELECT sender, operator_id FROM ellsms_sms_operator_gateways) x
                    WHERE x.sender = '98500040957831' AND x.operator_id = og.operator_id);
