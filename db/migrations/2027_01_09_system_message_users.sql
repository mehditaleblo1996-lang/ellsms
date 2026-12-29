-- Whose message each SMS of the system account («notification», id 0) was: a sign-in code, a mobile-change
-- code or a low-credit alert is recorded under id 0, so its own row does not say which user it was for
-- (app/SystemAccount.php, docs/system-account.md).
--
-- A small table of its own rather than a column: ellsms_message_attempts is the busiest ELLSMS table and is
-- not altered. The code works before this is applied (the user is then found by mobile number).
-- No foreign keys, as with ellsms_api_message_attempts.

CREATE TABLE IF NOT EXISTS ellsms_system_message_users (
  attempt_id  BIGINT UNSIGNED NOT NULL PRIMARY KEY,  -- = ellsms_message_attempts.id
  user_id     BIGINT NOT NULL,                       -- = user_.id of the user it was for
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
