-- SMPP receiver port + a dedicated gateway per operator — docs/smpp-gateway.md §TX + RX on separate ports,
-- docs/operator-gateways.md.
--
-- ADDITIVE AND INERT: one column with a default that changes nothing (rx_port 0 = receivers use the same
-- port as before) and one new, empty table. Nothing changes for any existing gateway, route, number or price
-- until a row is added to ellsms_sms_operator_gateways (panel: درگاه‌های پیامک → «درگاه اختصاصی هر اپراتور»).
-- Idempotent.
SET NAMES utf8mb4;

-- Some SMSCs take the transmitter and the receiver binds of one account on different ports (Irancell:
-- TX 6663, RX 15019). In «TX + RX» mode the receiver sessions connect to rx_port when it is set.
SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_gateway_smpp_connectors' AND column_name = 'rx_port'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_sms_gateway_smpp_connectors ADD COLUMN rx_port INT UNSIGNED NOT NULL DEFAULT 0 AFTER port',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- At most one dedicated gateway per operator (the primary key). A recipient of that operator is sent through
-- it whatever route or line pin the send would otherwise use, as long as the gateway can send
-- (app/Sms/OperatorGateways.php). Recipients of every other operator are not affected.
CREATE TABLE IF NOT EXISTS ellsms_sms_operator_gateways (
  operator_id  INT UNSIGNED NOT NULL PRIMARY KEY,
  gateway_id   INT UNSIGNED NOT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_operator_gateways_gateway (gateway_id),
  CONSTRAINT fk_operator_gateways_operator FOREIGN KEY (operator_id) REFERENCES ellsms_sms_operators(id) ON DELETE RESTRICT,
  CONSTRAINT fk_operator_gateways_gateway FOREIGN KEY (gateway_id) REFERENCES ellsms_sms_gateways(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
