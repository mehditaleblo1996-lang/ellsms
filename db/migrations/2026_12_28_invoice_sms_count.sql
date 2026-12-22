-- ---------------------------------------------------------------------------
-- Credit is bought by number of SMS (app/CreditPurchase.php, docs/credit-purchase.md).
--
-- ellsms_invoices.public_revenue_amount: «درآمد عمومی دولت», 40 Rial per SMS bought. Added to the
--   total after VAT; not part of the VAT base and never credited to the wallet.
-- ellsms_invoice_items.unit_price_millicredits: the exact tariff (thousandths of a Rial) when a line
--   was priced from one, because a tariff may be a fraction of a Rial. NULL = unit_price is exact.
--
-- Existing invoices are immutable and keep their amounts (0 / NULL). Rerun-safe.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_invoice_items' AND column_name = 'unit_price_millicredits'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_invoice_items ADD COLUMN unit_price_millicredits BIGINT UNSIGNED NULL AFTER unit_price',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_invoices' AND column_name = 'public_revenue_amount'
);
SET @sql = IF(@col_exists = 0,
  'ALTER TABLE ellsms_invoices ADD COLUMN public_revenue_amount BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER tax_amount',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
