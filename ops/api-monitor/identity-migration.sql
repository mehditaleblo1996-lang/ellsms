-- Idempotent metadata-only additions, no raw historical actor inference.
ALTER TABLE api_monitor.events
 ADD COLUMN IF NOT EXISTS authenticated_user_id UInt64 DEFAULT 0 AFTER key_creator_user_id,
 ADD COLUMN IF NOT EXISTS auth_kind LowCardinality(String) DEFAULT if(api_key_id>0,'api_key','unknown') AFTER authenticated_user_id;
