-- Two SMPP gateways to the SMSC at 192.168.111.80 for Irancell and Rightel recipients —
-- docs/smpp-gateway.md §The Irancell and Rightel gateways (192.168.111.80).
--
-- Requires 2026_10_06_smpp_gateway.sql and 2026_12_21_smpp_rx_port_operator_gateways.sql.
--
--   smpp_armaghan_mtn      «SMPP ایرانسل 192.168.111.80»  TX + RX: TX 6663, RX 15019, system_id ArmaghanCo
--   smpp_armaghan_rightel  «SMPP رایتل 192.168.111.80»    TRX 5048,               system_id armaghan
--
-- ADDITIVE: creates the two gateways (each carrying only its own operator) and makes each the dedicated gateway
-- of its operator. It touches no existing gateway (smpp_192_168_111_80 and every other one stay exactly as they
-- are), route, number, price or setting. Hamrah-e Avval recipients are not affected at all.
--
-- INERT UNTIL THE PASSWORDS ARE STORED: a secret cannot be encrypted from SQL, so no password is written here.
-- A dedicated gateway is only used once it can send (active, sending on, SMPP password stored); until then
-- Irancell/Rightel recipients keep going exactly where they go today. Store them with
--   php cron/smpp-set-password.php smpp_armaghan_mtn       (password read from stdin)
--   php cron/smpp-set-password.php smpp_armaghan_rightel
-- or on Admin → درگاه‌های پیامک → the gateway → «تنظیمات SMPP».
--
-- 2026_12_23_operator_gateways_per_line.sql then narrows the dedicated choice to the line 98500040957831.
--
-- Idempotent: an existing gateway, connector, operator assignment or dedicated-gateway choice is never
-- overwritten, so what is changed in the panel survives a re-run. Archiving a gateway in the panel is final for
-- this migration (it checks the code, whatever the status).
SET NAMES utf8mb4;

-- ==== Irancell (MTN): separate transmitter and receiver ports ====
INSERT INTO ellsms_sms_gateways (code, protocol, name, description, status, is_default, send_mode, send_enabled, status_enabled, config_version)
SELECT 'smpp_armaghan_mtn', 'smpp', 'SMPP ایرانسل 192.168.111.80', 'Irancell SMSC 192.168.111.80 — TX 6663, RX 15019 (SMPP 3.4)', 'active', 0, 'batch', 1, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM ellsms_sms_gateways WHERE code = 'smpp_armaghan_mtn');

SET @mtn_gw = (SELECT id FROM ellsms_sms_gateways WHERE code = 'smpp_armaghan_mtn' LIMIT 1);

INSERT IGNORE INTO ellsms_sms_gateway_smpp_connectors
  (gateway_id, host, port, rx_port, use_tls, system_id, system_type, interface_version, bind_mode, session_count, tps, window_size,
   enquire_link_s, reconnect_delay_s, submit_timeout_ms, source_ton, source_npi, dest_ton, dest_npi, data_coding,
   long_message, registered_delivery, validity_minutes, destination_format, dlr_id_format, receive_enabled)
VALUES
  (@mtn_gw, '192.168.111.80', 6663, 15019, 0, 'ArmaghanCo', '', '3.4', 'tx_rx', 1, 50, 10,
   30, 5, 10000, 5, 0, 1, 1, 'auto',
   'udh', 1, 0, 'international', 'auto', 1);

INSERT IGNORE INTO ellsms_sms_gateway_send_connectors (gateway_id, endpoint_url, success_rule_json)
VALUES (@mtn_gw, '', '{"http":{"min":200,"max":299},"require_json":true,"rules":[]}');

INSERT IGNORE INTO ellsms_sms_gateway_operators (gateway_id, operator_id, status)
SELECT @mtn_gw, o.id, 'active' FROM ellsms_sms_operators o WHERE o.code = 'mtn' AND @mtn_gw IS NOT NULL;

INSERT IGNORE INTO ellsms_sms_operator_gateways (operator_id, gateway_id)
SELECT o.id, @mtn_gw FROM ellsms_sms_operators o WHERE o.code = 'mtn' AND @mtn_gw IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ellsms_sms_operator_gateways x WHERE x.gateway_id = @mtn_gw);

-- ==== Rightel: one transceiver session ====
INSERT INTO ellsms_sms_gateways (code, protocol, name, description, status, is_default, send_mode, send_enabled, status_enabled, config_version)
SELECT 'smpp_armaghan_rightel', 'smpp', 'SMPP رایتل 192.168.111.80', 'Rightel SMSC 192.168.111.80:5048 — TRX (SMPP 3.4)', 'active', 0, 'batch', 1, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM ellsms_sms_gateways WHERE code = 'smpp_armaghan_rightel');

SET @rtl_gw = (SELECT id FROM ellsms_sms_gateways WHERE code = 'smpp_armaghan_rightel' LIMIT 1);

INSERT IGNORE INTO ellsms_sms_gateway_smpp_connectors
  (gateway_id, host, port, rx_port, use_tls, system_id, system_type, interface_version, bind_mode, session_count, tps, window_size,
   enquire_link_s, reconnect_delay_s, submit_timeout_ms, source_ton, source_npi, dest_ton, dest_npi, data_coding,
   long_message, registered_delivery, validity_minutes, destination_format, dlr_id_format, receive_enabled)
VALUES
  (@rtl_gw, '192.168.111.80', 5048, 0, 0, 'armaghan', '', '3.4', 'trx', 1, 50, 10,
   30, 5, 10000, 5, 0, 1, 1, 'auto',
   'udh', 1, 0, 'international', 'auto', 1);

INSERT IGNORE INTO ellsms_sms_gateway_send_connectors (gateway_id, endpoint_url, success_rule_json)
VALUES (@rtl_gw, '', '{"http":{"min":200,"max":299},"require_json":true,"rules":[]}');

INSERT IGNORE INTO ellsms_sms_gateway_operators (gateway_id, operator_id, status)
SELECT @rtl_gw, o.id, 'active' FROM ellsms_sms_operators o WHERE o.code = 'rightel' AND @rtl_gw IS NOT NULL;

INSERT IGNORE INTO ellsms_sms_operator_gateways (operator_id, gateway_id)
SELECT o.id, @rtl_gw FROM ellsms_sms_operators o WHERE o.code = 'rightel' AND @rtl_gw IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ellsms_sms_operator_gateways x WHERE x.gateway_id = @rtl_gw);
