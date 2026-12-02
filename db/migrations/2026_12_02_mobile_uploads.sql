-- Android app: files a user picks on the phone for a bulk send (docs/mobile-app.md «Bulk sending»).
--
-- POST /api/mobile/v1/uploads stores the file with the import pipeline's own storage
-- (app/import_reader.php, storage/imports/…) and records it here under a random id the app uses in
-- POST /api/mobile/v1/bulk. A file not used within a day is deleted with its row (housekeeping runs
-- on every new upload). A used file is handed to the bulk send / import job and the row removed.
-- Rerun-safe.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_mobile_uploads (
  id            CHAR(32) NOT NULL PRIMARY KEY,
  user_id       BIGINT NOT NULL,
  storage_key   VARCHAR(255) NOT NULL,
  original_name VARCHAR(190) NOT NULL DEFAULT '',
  total_rows    INT UNSIGNED NOT NULL DEFAULT 0,
  headers_json  TEXT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mobile_uploads_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
