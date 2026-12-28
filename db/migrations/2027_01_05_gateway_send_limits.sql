-- docs/api-async-send.fa.md: «سرعت ارسال صف API» of each gateway (Admin → درگاه‌های پیامک).
-- NULL = the default: API_DISPATCH_MAX_INFLIGHT connections, no limit on messages per second.
-- A separate table on purpose: changing a limit must not change the gateway's config_version, because
-- messages already queued were priced for that version and would fail.
CREATE TABLE IF NOT EXISTS ellsms_sms_gateway_send_limits (
  gateway_id          INT UNSIGNED NOT NULL PRIMARY KEY,
  max_connections     SMALLINT UNSIGNED NULL,
  messages_per_second INT UNSIGNED NULL,
  next_at             DATETIME(6) NOT NULL DEFAULT '2000-01-01 00:00:00.000000',  -- UTC; when the next message may leave
  updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_send_limits_gateway FOREIGN KEY (gateway_id) REFERENCES ellsms_sms_gateways(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
