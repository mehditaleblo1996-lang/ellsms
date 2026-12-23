-- «هزینه‌ی تأیید لغو / دریافت مجدد» (docs/line-optouts.md, app/LineOptoutCharges.php): some gateways send
-- the confirmation of an "11" / "12" themselves and bill it. For those the line's customer pays for it.
--
-- 1. Two columns on ellsms_sms_gateways: whether the gateway sends the confirmation itself (default 0,
--    so nothing changes for any existing gateway) and how many parts it is billed as (1, 2 or 3).
-- 2. ellsms_line_optout_charges: one row per charged "11"/"12" message — also the debt (status
--    'pending') of an account that had no credit when the message arrived.
-- 3. ellsms_line_last_senders: who last messaged a recipient from a line that several customers use.
--
-- Additive and rerun-safe.
SET NAMES utf8mb4;

SET @c = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_gateways' AND column_name = 'optout_confirm_by_gateway');
SET @sql = IF(@c = 0, 'ALTER TABLE ellsms_sms_gateways ADD COLUMN optout_confirm_by_gateway TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c = (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ellsms_sms_gateways' AND column_name = 'optout_confirm_parts');
SET @sql = IF(@c = 0, 'ALTER TABLE ellsms_sms_gateways ADD COLUMN optout_confirm_parts TINYINT UNSIGNED NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS ellsms_line_optout_charges (
  inbound_message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,  -- charged once per "11"/"12" message
  user_id            BIGINT NULL,                           -- who pays; NULL = nobody could be named
  originator         VARCHAR(20) NOT NULL,                  -- the line
  mobile             VARCHAR(20) NOT NULL,
  action             ENUM('stop','start') NOT NULL,
  gateway_id         INT UNSIGNED NOT NULL,
  parts              TINYINT UNSIGNED NOT NULL,
  amount             BIGINT NOT NULL DEFAULT 0,             -- priced once, when the message arrived
  -- charged | pending = a debt, taken from the next credit | free = an admin's line |
  -- no_payer = no customer to charge | unpriced = the account has no price for it
  status             ENUM('charged','pending','free','no_payer','unpriced') NOT NULL,
  attempt_id         BIGINT UNSIGNED NULL,                  -- its ellsms_message_attempts row
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  charged_at         DATETIME NULL,
  KEY idx_status (status, inbound_message_id),
  KEY idx_user (user_id, created_at),
  KEY idx_line_mobile (originator, mobile, action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_line_last_senders (
  originator  VARCHAR(20) NOT NULL,
  mobile      VARCHAR(20) NOT NULL,
  user_id     BIGINT NOT NULL,
  price_row   INT NULL,                                     -- the shared-service price row it was sent under
  sent_at     DATETIME NOT NULL,
  PRIMARY KEY (originator, mobile),
  KEY idx_sent_at (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
