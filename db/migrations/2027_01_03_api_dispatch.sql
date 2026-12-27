-- Append enum values without renumbering existing entries. Do not downgrade while jobs exist.
ALTER TABLE ellsms_api_messages
  MODIFY status ENUM('sent','partially_sent','failed','queued','unknown') NOT NULL;
ALTER TABLE ellsms_message_attempts
  MODIFY status ENUM('failed','accepted','queued','rejected','unknown') NOT NULL DEFAULT 'failed';

CREATE TABLE IF NOT EXISTS ellsms_api_dispatch (
  message_id BIGINT UNSIGNED PRIMARY KEY,
  organization_id INT UNSIGNED NOT NULL,
  phase ENUM('ready','claimed','sending','received','review','done') NOT NULL DEFAULT 'ready',
  available_at DATETIME NOT NULL,
  token CHAR(32) NULL,
  tries INT UNSIGNED NOT NULL DEFAULT 0,
  plan_json MEDIUMTEXT NOT NULL,
  result_json MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  KEY dispatch_ready (phase, available_at, message_id),
  KEY dispatch_org (organization_id, phase),
  FOREIGN KEY (message_id) REFERENCES ellsms_api_messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ellsms_api_dispatch_turn (
  organization_id INT UNSIGNED PRIMARY KEY,
  next_at DATETIME(6) NOT NULL,
  KEY next_turn (next_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
