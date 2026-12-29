-- GET /api/v1/bulk-jobs/{id}/state (app/Api/Handlers/DeliveryState.php): every page also returns the
-- whole job's counts by status and delivery_status. No index held both for one job, so each request read
-- every row of the job, message text included (100,000 rows: about 200 ms; over a second with 16
-- concurrent requests). With this index the counts come from the index alone.
-- Online (INPLACE, LOCK=NONE): sends keep running while it is built. On a large table run it off-peak.
SET @idx_exists = (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_bulk_items' AND index_name = 'idx_bulk_items_job_state'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE ellsms_bulk_items ADD KEY idx_bulk_items_job_state (job_id, status, delivery_status), ALGORITHM=INPLACE, LOCK=NONE',
  'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
