-- ---------------------------------------------------------------------------
-- «یک به چند» (oneToMany): a send type of its own for one text sent to many numbers.
--
-- A large send from «ارسال پیامک» (public/new-send.php, and the app's «simple» send) used to be
-- queued as type 'p2p', so it was listed under «ارسال‌های نظیر به نظیر» although P2P (manyToMany)
-- means a file of (number, text) rows. These sends are now 'onetomany': never on the P2P page,
-- reported as one request per send in «لیست پیام‌های ارسالی» → «ارسال‌های یک به چند».
-- See docs/onetomany-sends.md.
--
-- 1. Adds 'onetomany' to ellsms_bulk_jobs.type and ellsms_import_jobs.source_type.
-- 2. Backfills the past ones: imports written by new-send.php (or the app with typed numbers) keep
--    the random storage basename as their file name (import_fast_generated_simple_job()), which a
--    user's P2P upload never does.
--
-- Rerun-safe: each ALTER runs only while the value is missing; the UPDATEs only touch rows still 'p2p'.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

SET @has = (SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'ellsms_bulk_jobs' AND column_name = 'type'
              AND column_type LIKE '%onetomany%');
SET @sql = IF(@has = 0,
  "ALTER TABLE ellsms_bulk_jobs MODIFY COLUMN type ENUM('p2p','smart','gradual','onetomany') NOT NULL",
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has = (SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'ellsms_import_jobs' AND column_name = 'source_type'
              AND column_type LIKE '%onetomany%');
SET @sql = IF(@has = 0,
  "ALTER TABLE ellsms_import_jobs MODIFY COLUMN source_type ENUM('p2p','smart','gradual','onetomany') NOT NULL",
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE ellsms_bulk_jobs bj
JOIN ellsms_import_jobs ij ON ij.id = bj.source_import_job_id
SET bj.type = 'onetomany'
WHERE bj.type = 'p2p'
  AND ij.source_type = 'p2p'
  AND ij.original_filename REGEXP '^[a-f0-9]{32}\\.csv$'
  AND ij.original_filename = SUBSTRING_INDEX(ij.storage_key, '/', -1);

UPDATE ellsms_import_jobs
SET source_type = 'onetomany'
WHERE source_type = 'p2p'
  AND original_filename REGEXP '^[a-f0-9]{32}\\.csv$'
  AND original_filename = SUBSTRING_INDEX(storage_key, '/', -1);
