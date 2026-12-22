CREATE DATABASE IF NOT EXISTS api_monitor;
CREATE TABLE IF NOT EXISTS api_monitor.events (
 source LowCardinality(String), event_id FixedString(64), ts DateTime64(3,'UTC'),
 minute DateTime('UTC') MATERIALIZED toStartOfMinute(ts),
 route LowCardinality(String), method LowCardinality(String), status UInt16,
 total_ms Float64, upstream_ms Nullable(Float64),
 ip String, ip_mask String, ip_hash FixedString(20),
 organization_id UInt64, api_key_id UInt64, key_creator_user_id UInt64,
 authenticated_user_id UInt64 DEFAULT 0, auth_kind LowCardinality(String) DEFAULT if(api_key_id>0,'api_key','unknown')
) ENGINE=ReplacingMergeTree()
PARTITION BY toDate(minute) ORDER BY (minute,source,event_id)
TTL minute + INTERVAL 7 DAY DELETE
SETTINGS index_granularity=8192, ttl_only_drop_parts=1;

CREATE TABLE IF NOT EXISTS api_monitor.minutes (
 minute DateTime('UTC'), source LowCardinality(String), route LowCardinality(String),
 method LowCardinality(String), status UInt16, version UInt64,
 n UInt64, total_sum Float64, upstream_sum Float64, upstream_n UInt64,
 hist Array(UInt64)
) ENGINE=ReplacingMergeTree(version)
PARTITION BY toDate(minute) ORDER BY (minute,source,route,method,status)
TTL minute + INTERVAL 90 DAY DELETE
SETTINGS index_granularity=8192, ttl_only_drop_parts=1;
