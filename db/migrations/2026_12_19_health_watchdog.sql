-- Infrastructure watchdog (cron/health-watchdog.php, app/HealthWatchdog.php, docs/health-watchdog.md).
--
-- One row per process that reports it is alive. The watchdog writes its own row every pass — that
-- write is also its probe for "the database can no longer write" (a full disk on the database
-- server, a read-only server) — and the scheduler job `health-watchdog-heartbeat` alerts when the
-- row goes stale, so a stopped watchdog does not go unnoticed. Times are PHP's local time.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_health_heartbeat (
  name     VARCHAR(64) NOT NULL PRIMARY KEY,
  beat_at  DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
