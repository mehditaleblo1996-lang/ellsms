-- API traffic per customer and minute (app/Api/RateLimit.php, docs/api-traffic-and-pressure.md).
--
-- One row per API key and minute (user_id 0), or per user and minute for the legacy
-- /sms/url_send.html, which has no key (api_key_id 0), incremented once per authenticated request: it replaces the twelve
-- statements per request of the ellsms_rate_limits sliding windows when API_RATE_LIMIT_MODE=alert,
-- is what a plan's own request limit is counted against, and tells the watchdog's pressure alerts
-- which customers the traffic comes from. minute_at is PHP's local time. The watchdog deletes rows
-- older than 7 days; `make db-cleanup-apply` does too.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_api_traffic (
  minute_at       DATETIME NOT NULL,
  api_key_id      BIGINT UNSIGNED NOT NULL,
  user_id         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  organization_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  requests        INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (minute_at, api_key_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
