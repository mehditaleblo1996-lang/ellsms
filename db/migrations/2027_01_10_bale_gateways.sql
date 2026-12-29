-- Bale gateways (app/BaleGateways.php, app/Bale/PishgamBale.php, docs/bale-gateways.md): copies of a
-- message sent to the recipient's Bale account through a provider's API, first PishgamRayan's
-- (/SocialMedia/SendBaleOtp and /SocialMedia/SendSocialMedia). Separate from the older Bale channel
-- (ellsms_channel_messages, docs/bale-channel.md), which keeps working on its own.
-- Additive, guarded and rerun-safe.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_bale_gateways (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code              VARCHAR(40) NOT NULL,
  name              VARCHAR(120) NOT NULL,
  provider          VARCHAR(40) NOT NULL DEFAULT 'pishgamrayan',
  base_url          VARCHAR(255) NOT NULL,
  sender_otp        VARCHAR(60) NOT NULL DEFAULT '',
  sender_text       VARCHAR(60) NOT NULL DEFAULT '',
  text_file_id      BIGINT UNSIGNED NULL COMMENT 'approved provider file every text message carries',
  price_otp         INT UNSIGNED NULL COMMENT 'Rial per OTP message',
  price_text        INT UNSIGNED NULL COMMENT 'Rial per text message',
  tps               SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  enabled           TINYINT(1) NOT NULL DEFAULT 0,
  is_default        TINYINT(1) NOT NULL DEFAULT 0,
  status            ENUM('active','archived') NOT NULL DEFAULT 'active',
  last_test_at      TIMESTAMP NULL,
  last_test_ok      TINYINT(1) NULL,
  last_test_message VARCHAR(500) NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_bale_gateway_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- AES-256-GCM with a key derived from SMS_GATEWAY_MASTER_KEY under its own purpose label.
CREATE TABLE IF NOT EXISTS ellsms_bale_gateway_secrets (
  gateway_id      INT UNSIGNED NOT NULL PRIMARY KEY,
  ciphertext      VARBINARY(4096) NOT NULL,
  nonce           VARBINARY(32) NOT NULL,
  tag             VARBINARY(32) NOT NULL,
  key_fingerprint VARCHAR(32) NOT NULL DEFAULT '',
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One customer's own gateway and prices, NULL = the default gateway / that gateway's price.
CREATE TABLE IF NOT EXISTS ellsms_bale_user_settings (
  user_id    BIGINT NOT NULL PRIMARY KEY,
  gateway_id INT UNSIGNED NULL,
  price_otp  INT UNSIGNED NULL,
  price_text INT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One request to send: what a page, a schedule run or an API call asked for. It owns the wallet reservation.
CREATE TABLE IF NOT EXISTS ellsms_bale_sends (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  gateway_id        INT UNSIGNED NOT NULL,
  organization_id   INT UNSIGNED NULL,
  user_id           BIGINT NOT NULL,
  kind              ENUM('otp','text') NOT NULL,
  source            VARCHAR(20) NOT NULL DEFAULT 'panel',
  ref_key           VARCHAR(190) NULL COMMENT 'the send this is a copy of, one Bale send per ref_key',
  api_key_id        BIGINT UNSIGNED NULL,
  client_message_id VARCHAR(200) NULL,
  total             INT UNSIGNED NOT NULL,
  price_each        INT UNSIGNED NOT NULL,
  status            ENUM('queued','completed','cancelled') NOT NULL DEFAULT 'queued',
  created_at        DATETIME NOT NULL,
  finished_at       DATETIME NULL,
  UNIQUE KEY uniq_bale_send_ref (ref_key),
  KEY idx_bale_send_status (status, id),
  KEY idx_bale_send_owner (organization_id, created_at),
  KEY idx_bale_send_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_bale_messages (
  id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  send_id             BIGINT UNSIGNED NOT NULL,
  gateway_id          INT UNSIGNED NOT NULL,
  organization_id     INT UNSIGNED NULL,
  user_id             BIGINT NOT NULL,
  kind                ENUM('otp','text') NOT NULL,
  destination         VARCHAR(20) NOT NULL,
  content             TEXT NOT NULL COMMENT 'the text, or the code (masked once its message is final)',
  status              ENUM('queued','sending','accepted','failed','unknown','cancelled') NOT NULL DEFAULT 'queued',
  provider_message_id VARCHAR(40) NULL,
  status_code         SMALLINT NULL,
  error               VARCHAR(500) NULL,
  cost_credits        INT UNSIGNED NOT NULL DEFAULT 0,
  attempts            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  available_at        DATETIME NOT NULL,
  claimed_at          DATETIME NULL,
  claim_token         CHAR(16) NULL,
  created_at          DATETIME NOT NULL,
  finished_at         DATETIME NULL,
  KEY idx_bale_msg_due (status, available_at, id),
  KEY idx_bale_msg_claim (claim_token),
  KEY idx_bale_msg_send (send_id, status),
  KEY idx_bale_msg_created (created_at),
  KEY idx_bale_msg_org (organization_id, created_at),
  KEY idx_bale_msg_user (user_id, created_at),
  KEY idx_bale_msg_gateway (gateway_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- «به Bale هم ارسال شود» / «به تلگرام هم ارسال شود» of a send that leaves later: a comma-separated
-- list of 'bale', 'telegram' and 'telegram_ack' (app/ExtraChannels.php). '' = SMS only, as before.
SET @col_exists = (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_schedule' AND column_name = 'extra_channels');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE ellsms_schedule ADD COLUMN extra_channels VARCHAR(60) NOT NULL DEFAULT ''''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_import_jobs' AND column_name = 'extra_channels');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE ellsms_import_jobs ADD COLUMN extra_channels VARCHAR(60) NOT NULL DEFAULT ''''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
