-- Mobile app (Android) — docs/mobile-app.md.
--
-- 1. ellsms_mobile_tokens: one row per signed-in device. The app sends `Authorization: Bearer
--    ellm_<64 hex>`; only the SHA-256 of the token is stored. A token ends when the user signs out
--    on the device or from «دستگاه‌های متصل», when it stays unused for MOBILE_TOKEN_TTL_DAYS, or when
--    the account's password changes (password_version no longer matches ellsms_meta.password_version).
-- 2. ellsms_mobile_challenges: the second sign-in step (SMS code or Google Authenticator) between
--    the password and the token. Valid for 10 minutes, a handful of tries.
-- 3. ellsms_mobile_web_codes: one-time, 60-second codes that open a panel page inside the app's
--    web view as the signed-in user (/mobile/sso?code=…), without asking for the password again.
--
-- Rerun-safe.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_mobile_tokens (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id          BIGINT NOT NULL,
  token_hash       CHAR(64) NOT NULL,
  device_name      VARCHAR(120) NOT NULL DEFAULT '',
  platform         VARCHAR(20) NOT NULL DEFAULT 'android',
  app_version      VARCHAR(40) NOT NULL DEFAULT '',
  password_version INT NOT NULL DEFAULT 0,
  created_ip       VARCHAR(45) NOT NULL DEFAULT '',
  last_ip          VARCHAR(45) NOT NULL DEFAULT '',
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at       DATETIME NOT NULL,
  revoked_at       DATETIME NULL,
  UNIQUE KEY uniq_mobile_token_hash (token_hash),
  KEY idx_mobile_tokens_user (user_id, revoked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_mobile_challenges (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  challenge_hash CHAR(64) NOT NULL,
  user_id        BIGINT NOT NULL,
  method         ENUM('choose','sms','totp') NOT NULL DEFAULT 'choose',
  device_name    VARCHAR(120) NOT NULL DEFAULT '',
  platform       VARCHAR(20) NOT NULL DEFAULT 'android',
  app_version    VARCHAR(40) NOT NULL DEFAULT '',
  sms_sent_at    DATETIME NULL,
  attempts       INT UNSIGNED NOT NULL DEFAULT 0,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at     DATETIME NOT NULL,
  used_at        DATETIME NULL,
  UNIQUE KEY uniq_mobile_challenge_hash (challenge_hash),
  KEY idx_mobile_challenges_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_mobile_web_codes (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code_hash  CHAR(64) NOT NULL,
  token_id   BIGINT UNSIGNED NOT NULL,
  user_id    BIGINT NOT NULL,
  target     VARCHAR(500) NOT NULL DEFAULT '/dashboard',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at    DATETIME NULL,
  UNIQUE KEY uniq_mobile_web_code_hash (code_hash),
  KEY idx_mobile_web_codes_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
