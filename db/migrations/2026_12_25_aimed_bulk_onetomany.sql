-- ---------------------------------------------------------------------------
-- «ارسال با کد پستی» (aimed bulk) is one text for many numbers, so its bulk job is «پیامک انبوه»
-- (type 'onetomany'), not «نظیر به نظیر» ('p2p'). New requests are staged as 'onetomany'
-- (app/AimedBulk.php); this moves the past ones out of the P2P list into the «پیامک انبوه» tab of
-- «گزارش ارسال». Type only: status, rows, prices and masking are untouched.
-- See docs/aimed-bulk.md and docs/onetomany-sends.md.
--
-- Needs 2026_10_17_aimed_bulk.sql and 2026_12_12_onetomany_send_type.sql.
-- Rerun-safe: only touches aimed jobs still 'p2p'.
-- ---------------------------------------------------------------------------

SET NAMES utf8mb4;

UPDATE ellsms_bulk_jobs bj
JOIN ellsms_aimed_bulk_requests ar ON ar.bulk_job_id = bj.id
SET bj.type = 'onetomany'
WHERE bj.type = 'p2p';
