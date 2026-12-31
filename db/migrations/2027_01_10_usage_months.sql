-- «ریز مصرف» (public/usage.php, app/UsageReport.php, docs/usage.md): one closed Jalali month of an
-- account's usage per service, kept once computed so the archive of past months opens at once.
--
-- A copy, never a source: every figure comes from ellsms_wallet_transactions and a missing row is
-- computed again. The page works (slower) before this is applied. No foreign keys, as elsewhere.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_usage_months (
  user_id     BIGINT NOT NULL,             -- = user_.id
  jyear       SMALLINT UNSIGNED NOT NULL,  -- Jalali year
  jmonth      TINYINT UNSIGNED NOT NULL,   -- Jalali month, 1..12
  summary     TEXT NOT NULL,               -- JSON: usage_summary()
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, jyear, jmonth)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
