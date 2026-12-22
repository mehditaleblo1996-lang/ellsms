<?php
/** Explicit scheduled opt-in. No alerts from dashboard or collector; no web entry. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('API_MONITOR_ALERTS_ENABLED') !== '1') exit;
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/Observability/ApiMonitor.php';
require_once __DIR__ . '/../app/Alerting/AlertManager.php';
$data = api_monitor_fetch([]);
$collector = $data['collector'] ?? [];
$state = $collector['state'] ?? 'unavailable';
if (in_array($state, ['disconnected', 'collector_stale', 'unavailable', 'backpressure'], true)) {
    if (!empty($collector['last_success']) && time() - (int)$collector['last_success'] >= 60) {
        AlertManager::fire('api_monitor.collector_unavailable', AlertManager::SEVERITY_WARNING, 'اختلال جمع‌آوری API', 'گردآورنده API بیش از یک دقیقه از لبه داده معتبر نگرفته است.');
    }
} elseif ($state === 'healthy') {
    AlertManager::recover('api_monitor.collector_unavailable', 'ارتباط گردآورنده API برقرار شد.');
}
$live = $data['live'] ?? [];
$last = array_values(array_filter($live, static fn($r) => !empty($r['complete'])));
if (count($last) >= 55 && $state === 'healthy') {
    $count = array_sum(array_column($last, 'n'));
    $limited = array_sum(array_column($last, 's429'));
    $errors = array_sum(array_column($last, 's5'));
    $threshold = max(10, (int)(getenv('API_MONITOR_ALERT_MIN_REQUESTS') ?: 100));
    foreach (['rate_limited' => [$limited, 'افزایش 429'], 'server_error' => [$errors, 'افزایش 5xx']] as $type => [$bad, $title]) {
        $percent = max(1,min(100,(int)(getenv('API_MONITOR_ALERT_ERROR_PERCENT') ?: 10)));
        if ($count >= $threshold && $bad * 100 >= $count * $percent) {
            AlertManager::fire('api_monitor.' . $type, AlertManager::SEVERITY_WARNING, $title, 'درصد خطا در ۶۰ ثانیه گذشته از آستانه پایش عبور کرده است.', ['requests'=>$count,'errors'=>$bad]);
        } else {
            AlertManager::recover('api_monitor.' . $type, 'شاخص خطا به محدوده عادی بازگشت.');
        }
    }
}
