-- ---------------------------------------------------------------------------
-- The fewest SMS one user may buy at a time (app/CreditPurchase.php, docs/credit-purchase.md), set by a
-- platform admin on the user's page. NULL = the general minimum (setting min_credit_purchase).
-- Rerun-safe.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_meta' AND column_name = 'min_purchase_count'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_meta ADD COLUMN min_purchase_count INT UNSIGNED NULL',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
