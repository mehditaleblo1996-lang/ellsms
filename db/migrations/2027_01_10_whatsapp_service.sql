-- WhatsApp service (app/WhatsApp.php, wa-worker/, docs/whatsapp-service.md).
--
-- A customer links their OWN WhatsApp number by scanning a QR code («دستگاه‌های متصل»); the wa-worker
-- container keeps every linked number connected and sends from it. The panel (PHP) owns money, limits
-- and webhooks; the worker (Node.js + Baileys) owns everything that talks to WhatsApp. They meet only
-- in these tables.
--
-- ellsms_wa_user_settings  per-customer switch, limits and prices, set by a platform admin (NULL = default)
-- ellsms_wa_link_requests  one linking attempt: requested -> qr -> pairing -> done | failed | expired
-- ellsms_wa_accounts       a linked number; creds_enc is the session, encrypted by the worker
-- ellsms_wa_auth_keys      the session's Signal keys, encrypted by the worker, one row per key
-- ellsms_wa_campaigns      one send: from the page, the API, or the WhatsApp copy of an SMS / OTP
-- ellsms_wa_messages       one recipient of a campaign, with its status and charge
-- ellsms_wa_schedules      scheduled SMS sends that also go to WhatsApp when they run
-- ellsms_wa_worker_status  the worker's heartbeat (single row, id = 1)
--
-- Settings (ellsms_settings): wa_enabled, wa_price_otp, wa_price_text, wa_price_media,
--   wa_default_max_accounts, wa_default_daily_send, wa_default_interval, wa_promo_warn_threshold.
--
-- Times are DATETIME in the app's local time (Asia/Tehran), written by PHP or by the worker (which
-- uses the same zone), never NOW().
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_user_settings (
  user_id               BIGINT NOT NULL PRIMARY KEY,
  enabled               TINYINT(1) NOT NULL DEFAULT 0,
  max_accounts          INT UNSIGNED NULL,
  daily_send_limit      INT UNSIGNED NULL,
  min_interval_seconds  INT UNSIGNED NULL,
  price_otp             INT UNSIGNED NULL,
  price_text            INT UNSIGNED NULL,
  price_media           INT UNSIGNED NULL,
  note                  VARCHAR(255) NULL,
  updated_by            BIGINT NULL,
  updated_at            DATETIME NULL,
  KEY idx_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_accounts (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id          BIGINT NOT NULL,
  phone            VARCHAR(20) NOT NULL,
  display_name     VARCHAR(190) NULL,
  status           ENUM('active','limited','disconnected','error') NOT NULL DEFAULT 'active',
  connected        TINYINT(1) NOT NULL DEFAULT 0,
  connected_at     DATETIME NULL,
  creds_enc        MEDIUMTEXT NULL,
  limited_until    DATETIME NULL,
  last_error       VARCHAR(500) NULL,
  counter_date     DATE NULL,
  sent_today       INT UNSIGNED NOT NULL DEFAULT 0,
  last_action_at   DATETIME NULL,
  logout_requested TINYINT(1) NOT NULL DEFAULT 0,
  loss_notified    TINYINT(1) NOT NULL DEFAULT 0,
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NULL,
  disconnected_at  DATETIME NULL,
  UNIQUE KEY uq_user_phone (user_id, phone),
  KEY idx_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_auth_keys (
  account_id  BIGINT UNSIGNED NOT NULL,
  key_type    VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  key_id      VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  value_enc   MEDIUMTEXT NOT NULL,
  PRIMARY KEY (account_id, key_type, key_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_link_requests (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id      BIGINT NOT NULL,
  state        ENUM('requested','qr','pairing','done','failed','expired') NOT NULL DEFAULT 'requested',
  qr           VARCHAR(1000) NULL,
  error_code   VARCHAR(60) NULL,
  error        VARCHAR(500) NULL,
  account_id   BIGINT UNSIGNED NULL,
  created_at   DATETIME NOT NULL,
  updated_at   DATETIME NULL,
  expires_at   DATETIME NOT NULL,
  KEY idx_state (state, id),
  KEY idx_user (user_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_campaigns (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id           BIGINT NOT NULL,
  organization_id   INT UNSIGNED NULL,
  title             VARCHAR(190) NULL,
  kind              ENUM('otp','notify','promo') NOT NULL DEFAULT 'notify',
  source            ENUM('panel','api','sms') NOT NULL DEFAULT 'panel',
  account_id        BIGINT UNSIGNED NULL,
  content           TEXT NULL,
  media_path        VARCHAR(255) NULL,
  media_name        VARCHAR(190) NULL,
  media_kind        ENUM('photo','document') NULL,
  price_each        INT UNSIGNED NOT NULL DEFAULT 0,
  total             INT UNSIGNED NOT NULL DEFAULT 0,
  status            ENUM('queued','running','paused','completed','cancelled') NOT NULL DEFAULT 'queued',
  risk_acknowledged TINYINT(1) NOT NULL DEFAULT 0,
  api_key_id        BIGINT UNSIGNED NULL,
  client_message_id VARCHAR(200) NULL,
  dedup_key         VARCHAR(190) NULL,
  settled_at        DATETIME NULL,
  created_at        DATETIME NOT NULL,
  finished_at       DATETIME NULL,
  UNIQUE KEY uq_dedup (dedup_key),
  KEY idx_user (user_id, id),
  KEY idx_status (status, id),
  KEY idx_unsettled (settled_at, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_messages (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  campaign_id      BIGINT UNSIGNED NOT NULL,
  user_id          BIGINT NOT NULL,
  organization_id  INT UNSIGNED NULL,
  account_id       BIGINT UNSIGNED NULL,
  phone            VARCHAR(20) NOT NULL,
  status           ENUM('queued','sending','sent','delivered','read','failed','cancelled') NOT NULL DEFAULT 'queued',
  error_code       VARCHAR(60) NULL,
  error            VARCHAR(500) NULL,
  wa_jid           VARCHAR(100) NULL,
  wa_message_id    VARCHAR(80) NULL,
  payload_enc      MEDIUMTEXT NULL,
  cost             INT UNSIGNED NOT NULL DEFAULT 0,
  charged          TINYINT(1) NOT NULL DEFAULT 0,
  notified_status  VARCHAR(20) NULL,
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  claimed_at       DATETIME NULL,
  sent_at          DATETIME NULL,
  delivered_at     DATETIME NULL,
  read_at          DATETIME NULL,
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NULL,
  KEY idx_campaign_status (campaign_id, status, id),
  KEY idx_status (status, id),
  KEY idx_user_created (user_id, id),
  KEY idx_user_status (user_id, status, id),
  KEY idx_account_wa (account_id, wa_message_id),
  KEY idx_account_phone (account_id, phone),
  KEY idx_sent_at (sent_at),
  KEY idx_settle (charged, status, id),
  KEY idx_notify (notified_status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_schedules (
  schedule_id   BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  content       TEXT NOT NULL,
  acknowledged  TINYINT(1) NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_wa_worker_status (
  id                  TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  last_seen_at        DATETIME NOT NULL,
  crypto_ready        TINYINT(1) NOT NULL DEFAULT 0,
  version             VARCHAR(60) NULL,
  connected_accounts  INT UNSIGNED NOT NULL DEFAULT 0,
  note                VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
