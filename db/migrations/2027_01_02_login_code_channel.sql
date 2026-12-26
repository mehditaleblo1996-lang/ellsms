-- ---------------------------------------------------------------------------
-- Sign-in code SMS are admin-only in reports (app/SendContext.php ADMIN_ONLY_SEND_CHANNELS,
-- docs/status-report.md «Messages only admins see»).
--
-- New codes are recorded with send_channel = 'login'. This marks the ones already sent, known by their
-- fixed text (LOGIN_CODE_TEXT_PREFIX, app/HiddenMessages.php). The ids are collected first, without row
-- locks, so sending is not held up while the table is read. Rerun-safe: marked rows are not read again.
-- ---------------------------------------------------------------------------
SET NAMES utf8mb4;
SET @previous_isolation = @@SESSION.transaction_isolation;
SET SESSION transaction_isolation = 'READ-COMMITTED';

CREATE TEMPORARY TABLE IF NOT EXISTS tmp_ellsms_login_codes (id BIGINT UNSIGNED NOT NULL PRIMARY KEY);

INSERT IGNORE INTO tmp_ellsms_login_codes (id)
SELECT id FROM ellsms_message_attempts
WHERE reference_type = 'direct_send' AND (send_channel IS NULL OR send_channel <> 'login')
  AND content LIKE 'کد ورود شما به داتیس رایان گستر ایرانیان: %';

UPDATE ellsms_message_attempts a JOIN tmp_ellsms_login_codes t ON t.id = a.id SET a.send_channel = 'login';

DROP TEMPORARY TABLE tmp_ellsms_login_codes;
SET SESSION transaction_isolation = @previous_isolation;
