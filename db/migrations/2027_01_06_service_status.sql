-- System status page and service alerts (app/ServiceStatus.php, docs/system-status.md).
--
-- ellsms_service_status: one row per running copy of a background service (container), written by the
-- service itself. Times are UTC, from the database's clock.
-- ellsms_health_checks: the last result of every health-watchdog check, for the page.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_service_status (
  service       VARCHAR(40)  NOT NULL,
  instance      VARCHAR(80)  NOT NULL,
  pid           INT UNSIGNED NOT NULL DEFAULT 0,
  conn_id       BIGINT UNSIGNED NULL,
  interval_s    INT UNSIGNED NOT NULL DEFAULT 60,
  started_at    DATETIME NOT NULL,
  seen_at       DATETIME NOT NULL,
  stopped_at    DATETIME NULL,
  crashes       INT UNSIGNED NOT NULL DEFAULT 0,
  crash_at      DATETIME NULL,
  memory_mb     INT UNSIGNED NOT NULL DEFAULT 0,
  code_rev      VARCHAR(12)  NOT NULL DEFAULT '',
  detail        VARCHAR(255) NOT NULL DEFAULT '',
  passes        MEDIUMTEXT NULL,
  errors        INT UNSIGNED NOT NULL DEFAULT 0,
  last_error    VARCHAR(500) NOT NULL DEFAULT '',
  last_error_at DATETIME NULL,
  PRIMARY KEY (service, instance)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ellsms_health_checks (
  check_key  VARCHAR(120) NOT NULL PRIMARY KEY,
  ok         TINYINT(1)   NOT NULL,
  severity   VARCHAR(16)  NOT NULL DEFAULT '',
  title      VARCHAR(255) NOT NULL DEFAULT '',
  detail     TEXT NULL,
  since      DATETIME NOT NULL,
  checked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
