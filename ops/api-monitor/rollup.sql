INSERT INTO api_monitor.minutes
SELECT minute,source,route,method,status,{version:UInt64},count(),sum(total_ms),sum(ifNull(upstream_ms,0)),count(upstream_ms),
array(countIf(total_ms <= 1), countIf(total_ms <= 2), countIf(total_ms <= 5), countIf(total_ms <= 10), countIf(total_ms <= 20), countIf(total_ms <= 50), countIf(total_ms <= 100), countIf(total_ms <= 200), countIf(total_ms <= 300), countIf(total_ms <= 500), countIf(total_ms <= 750), countIf(total_ms <= 1000), countIf(total_ms <= 1500), countIf(total_ms <= 2000), countIf(total_ms <= 3000), countIf(total_ms <= 5000), countIf(total_ms <= 10000), countIf(total_ms <= 30000), countIf(total_ms <= 60000), countIf(total_ms <= 120000), countIf(total_ms <= 300000), countIf(total_ms <= 3600000), countIf(total_ms <= 86400000))
FROM api_monitor.events FINAL
WHERE source={source:String} AND minute >= {start:DateTime} AND minute <= {end:DateTime}
GROUP BY minute,source,route,method,status
