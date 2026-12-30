<?php
/**
 * ELLSMS — the gauge and the trend chart of the live cards on /admin/queue/monitor (docs/send-meter.md).
 * Plain SVG and HTML from numbers app/SendMeter.php already read; the hover and the gauge's movement are in the
 * page's script.
 */
declare(strict_types=1);

/** Seconds of the trend chart. */
const METER_CHART_SECONDS = 600;

/** The next round number (1, 2 or 5 × a power of ten) at or above $value, as the top of the scale. */
function meter_chart_top(float $value): float {
    if ($value <= 1) return 1.0;
    $power = 10 ** floor(log10($value));
    foreach ([1, 2, 5] as $step) {
        if ($value <= $step * $power) return (float)($step * $power);
    }
    return 10.0 * $power;
}

function meter_rate_text(float $rate): string {
    return to_persian_digits(number_format($rate, $rate > 0 && $rate < 10 && fmod($rate, 1.0) !== 0.0 ? 1 : 0));
}

/** The speed now on a half circle; the full scale is the highest speed of the last hour. */
function meter_gauge_html(string $id, array $total, string $unit): string {
    $peak = max($total['rate'], $total['buckets'] === [] ? 0.0 : max($total['buckets']) / SEND_METER_RATE_SECONDS);
    $share = $peak > 0 ? round($total['rate'] / $peak * 100, 1) : 0.0;
    $arc = 'M 12 100 A 88 88 0 0 1 188 100';
    return '<div class="meter-gauge">'
        . '<svg viewBox="0 0 200 110" aria-hidden="true"><path class="meter-gauge-track" d="' . $arc . '"/>'
        . '<path class="meter-gauge-fill" pathLength="100" data-meter-gauge="' . e($id) . '" data-value="' . $share . '" style="stroke-dasharray:' . $share . ' 200' . ($share > 0 ? '' : ';opacity:0') . '" d="' . $arc . '"/></svg>'
        . '<div class="meter-gauge-value">' . meter_rate_text($total['rate']) . '</div>'
        . '<div class="meter-gauge-unit">' . e($unit) . '</div>'
        . '<div class="hint">اوج یک ساعت گذشته: ' . meter_rate_text($peak) . '</div></div>';
}

/** The speed of the last ten minutes, one point per finished ten seconds of the clock; time runs left to right. */
function meter_chart_html(string $id, array $total, int $now, string $unit): string {
    $lastSlot = intdiv($now, SEND_METER_RATE_SECONDS) - 1;
    $count = intdiv(METER_CHART_SECONDS, SEND_METER_RATE_SECONDS);
    $points = [];
    for ($slot = $lastSlot - $count + 1; $slot <= $lastSlot; $slot++) {
        $points[] = [
            't' => to_persian_digits(date('H:i:s', $slot * SEND_METER_RATE_SECONDS)),
            'v' => ($total['buckets'][$slot] ?? 0) / SEND_METER_RATE_SECONDS,
        ];
    }
    $top = meter_chart_top(max(array_column($points, 'v')));
    $line = [];
    foreach ($points as $i => &$point) {
        $point['y'] = round(100 - $point['v'] / $top * 100, 2);
        $point['v'] = meter_rate_text($point['v']);
        $line[] = round($i / ($count - 1) * 100, 2) . ',' . $point['y'];
    }
    unset($point);
    return '<div class="meter-trend"><div class="meter-trend-title">روند ۱۰ دقیقه‌ی گذشته <span class="hint">(' . e($unit) . ')</span></div>'
        . '<div class="meter-plot" dir="ltr">'
        . '<div class="meter-axis" aria-hidden="true"><span>' . meter_rate_text($top) . '</span><span>' . meter_rate_text($top / 2) . '</span><span>۰</span></div>'
        . '<div class="meter-canvas" role="img" aria-label="روند سرعت در ۱۰ دقیقه‌ی گذشته" data-meter-chart="' . e($id) . '" data-unit="' . e($unit) . '" data-points="' . e((string)json_encode($points, JSON_UNESCAPED_UNICODE)) . '">'
        . '<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">'
        . '<path class="meter-grid" d="M0 0H100M0 50H100M0 100H100"/>'
        . '<polygon class="meter-area" points="0,100 ' . implode(' ', $line) . ' 100,100"/>'
        . '<polyline class="meter-line" points="' . implode(' ', $line) . '"/></svg>'
        . '<i class="meter-dot" style="left:100%;top:' . end($points)['y'] . '%"></i></div>'
        . '<div class="meter-times" aria-hidden="true"><span dir="rtl">۱۰ دقیقه پیش</span><span dir="rtl">۵ دقیقه پیش</span><span dir="rtl">الان</span></div>'
        . '</div></div>';
}
