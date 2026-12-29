-- Delivery status at volume (docs/delivery-runtime-reporting-closure.md «Large tables»).
--
-- 1. *_status_poll: the status-worker's «which messages are due?» query (app/Sms/GatewayStatus.php). It read
--    every accepted message ever sent: about 30 s per pass with 10 million rows, longer every day. With
--    these it reads only the recent messages of the polled gateways that have no final status yet, and every
--    column it filters and orders by is in the index, so no row is read until the batch is chosen.
-- 2. idx_attempt_provider_msg: GET|POST /delivery without ?gateway= (app/Sms/GatewayCallbacks.php). The only
--    index on the provider's message id began with gateway_id, so each report scanned millions of rows
--    (over 10 s). ellsms_bulk_items already has this one (idx_provider_msg).
--
-- Online (INPLACE, LOCK=NONE): sends keep running while the indexes are built. On a large table run it off-peak.

SET @idx_exists = (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_message_attempts' AND index_name = 'idx_attempt_status_poll'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE ellsms_message_attempts ADD KEY idx_attempt_status_poll (gateway_id, delivery_status, attempted_at, delivery_checked_at, status, delivery_attempts, provider_message_id), ALGORITHM=INPLACE, LOCK=NONE',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists = (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_bulk_items' AND index_name = 'idx_bulk_items_status_poll'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE ellsms_bulk_items ADD KEY idx_bulk_items_status_poll (gateway_id, delivery_status, created_at, delivery_checked_at, status, delivery_attempts, provider_message_id), ALGORITHM=INPLACE, LOCK=NONE',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists = (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_message_attempts' AND index_name = 'idx_attempt_provider_msg'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE ellsms_message_attempts ADD KEY idx_attempt_provider_msg (provider_message_id, gateway_id), ALGORITHM=INPLACE, LOCK=NONE',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
