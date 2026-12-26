-- ---------------------------------------------------------------------------
-- The invoice log («لاگ فاکتور», app/InvoiceLog.php, docs/financial-commerce.md).
--
-- One row per issue, view, payment, admin change and refund of an invoice. Existing invoices start with
-- what is already known: issue / payment / cancel times from the invoice, refunds from
-- ellsms_refund_events, admin actions (with their IP) from the audit log. Earlier views were never
-- recorded. Rerun-safe: each part is copied only for invoices that do not have that event yet.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_invoice_events (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id           BIGINT UNSIGNED NOT NULL,
  event                VARCHAR(20) NOT NULL,          -- app/InvoiceLog.php INVOICE_EVENTS
  user_id              BIGINT NULL,                   -- who; NULL = the system (a scheduled job)
  impersonator_user_id BIGINT NULL,                   -- the admin behind a support session
  ip                   VARCHAR(45) NOT NULL DEFAULT '',
  note                 VARCHAR(500) NULL,
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_invoice_created (invoice_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO ellsms_invoice_events (invoice_id, event, user_id, created_at)
SELECT i.id, 'issued', i.user_id, i.issued_at FROM ellsms_invoices i
WHERE NOT EXISTS (SELECT 1 FROM ellsms_invoice_events e WHERE e.invoice_id = i.id AND e.event = 'issued');

INSERT INTO ellsms_invoice_events (invoice_id, event, created_at)
SELECT i.id, 'paid', i.paid_at FROM ellsms_invoices i
WHERE i.paid_at IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ellsms_invoice_events e WHERE e.invoice_id = i.id AND e.event = 'paid');

INSERT INTO ellsms_invoice_events (invoice_id, event, created_at)
SELECT i.id, 'cancelled', i.cancelled_at FROM ellsms_invoices i
WHERE i.cancelled_at IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM ellsms_invoice_events e WHERE e.invoice_id = i.id AND e.event = 'cancelled');

INSERT INTO ellsms_invoice_events (invoice_id, event, user_id, note, created_at)
SELECT r.invoice_id, 'refunded', r.actor_user_id, LEFT(r.reason, 500), r.created_at FROM ellsms_refund_events r
WHERE NOT EXISTS (SELECT 1 FROM ellsms_invoice_events e WHERE e.invoice_id = r.invoice_id AND e.event = 'refunded');

INSERT INTO ellsms_invoice_events (invoice_id, event, user_id, ip, note, created_at)
SELECT i.id, a.event, a.user_id, a.ip, NULLIF(LEFT(a.note, 500), ''), a.created_at
FROM (
  SELECT id, user_id, ip, created_at,
         CASE action WHEN 'invoice.admin_marked_paid' THEN 'marked_paid' WHEN 'invoice.admin_disabled' THEN 'disabled'
                     WHEN 'invoice.admin_approved' THEN 'enabled' ELSE 'payment_retry' END AS event,
         SUBSTRING_INDEX(SUBSTRING(details, 9), ' ', 1) AS invoice_number,
         IF(LOCATE(' note=', details) > 0, SUBSTRING(details, LOCATE(' note=', details) + 6), '') AS note
  FROM ellsms_audit_log
  WHERE action IN ('invoice.admin_marked_paid', 'invoice.admin_disabled', 'invoice.admin_approved', 'invoice.payment_retry')
    AND details LIKE 'invoice=%'
) a
JOIN ellsms_invoices i ON i.invoice_number COLLATE utf8mb4_bin = a.invoice_number COLLATE utf8mb4_bin
WHERE NOT EXISTS (SELECT 1 FROM ellsms_invoice_events e WHERE e.invoice_id = i.id AND e.event = a.event COLLATE utf8mb4_bin);
