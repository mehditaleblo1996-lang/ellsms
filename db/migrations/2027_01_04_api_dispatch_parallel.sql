-- docs/api-async-send.fa.md: parallel workers, refusals as failed messages, unknown outcomes charged.
SET @has_idx := (SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'ellsms_api_dispatch' AND index_name = 'dispatch_claim');
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE ellsms_api_dispatch ADD KEY dispatch_claim (organization_id, phase, available_at, message_id)', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- A gateway refusal was stored as rejected, which no report counts. Opt-outs and refused requests stay.
UPDATE ellsms_message_attempts SET status = 'failed'
  WHERE status = 'rejected' AND error_code NOT IN ('optout', 'admission_failed', 'route_unavailable');

-- Jobs held for review with their money still reserved: settle them again, now charging the unknown ones.
UPDATE ellsms_api_dispatch d
  JOIN ellsms_api_messages m ON m.id = d.message_id
  JOIN ellsms_wallet_reservations r ON r.reference_type = 'api_dispatch'
    AND r.reference_id = CONVERT(CAST(m.public_id AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci AND r.status = 'active'
  SET d.phase = 'received', d.available_at = UTC_TIMESTAMP(), d.finished_at = NULL
  WHERE d.phase = 'review' AND d.result_json IS NOT NULL;
