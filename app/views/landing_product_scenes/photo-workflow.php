<?php
// The photograph and conceptual labels are separate layers. Nothing here suggests a real
// service outage, phone call, facility or live metric belonging to Datis.
$photoKey = $photoScene['key'];
$photoPath = '/assets/img/home/services/' . $photoKey;
$photoNumber = substr($photoKey, -1);
$photoIcons = [
    'it-1' => ['M3 4h18v7H3zM6 7.5h.01M10 7.5h8M3 14h18v6H3zM6 17h.01M10 17h8', 'M3 12h4l3-7 4 14 3-7h4', 'M5 12l4 4L19 6'],
    'it-2' => ['M3 4h18v7H3zM6 7.5h.01M10 7.5h8M3 14h18v6H3zM6 17h.01M10 17h8', 'M5 5h14v14H5zM9 9h6v6H9z', 'M5 12l4 4L19 6'],
    'it-3' => ['M4 5h16v13H4zM8 21h8M12 18v3', 'M12 3 4 6v6c0 4 3 7 8 9 5-2 8-5 8-9V6zM9 12l2 2 4-4', 'M5 12l4 4L19 6'],
    'voip-1' => ['M5 3l4 1 1 5-3 2c1 3 3 5 6 6l2-3 5 1 1 4c-1 2-4 3-7 2C7 19 3 15 3 8c0-3 1-4 2-5z', 'M3 12h7l4-7m-4 7 4 7m0-14h7m-7 14h7', 'M4 12V8a8 8 0 0 1 16 0v4M4 12h4v7H5a1 1 0 0 1-1-1zM20 12h-4v7h3a1 1 0 0 0 1-1z'],
    'voip-2' => ['M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01', 'M12 4a8 8 0 1 0 0 16 8 8 0 1 0 0-16zM12 8v5l3 2', 'M4 12V8a8 8 0 0 1 16 0v4M4 12h4v7H5a1 1 0 0 1-1-1zM20 12h-4v7h3a1 1 0 0 0 1-1z'],
    'voip-3' => ['M3 21h18M5 21V8l7-5 7 5v13M9 21v-6h6v6', 'M8 3h8v18H8zM11 18h2', 'M4 19V9M9 19V5M14 19v-7M19 19V3']
];
?>
<div class="pc-photo-scene" data-photo-scene>
  <img class="pc-photo" src="<?= e(asset_url($photoPath . '-480.webp')) ?>"
    srcset="<?= e(asset_url($photoPath . '-480.webp')) ?> 480w, <?= e(asset_url($photoPath . '-960.webp')) ?> 960w"
    sizes="(max-width: 640px) 90vw, (max-width: 960px) 85vw, 520px" width="960" height="653"
    loading="lazy" decoding="async" alt="<?= e($photoScene['alt']) ?>">
  <div class="pc-photo-scrim" aria-hidden="true"></div>
  <div class="pc-demo-tag"><i aria-hidden="true"></i> نمایش مفهومی <bdi dir="ltr">0<?= e($photoNumber) ?></bdi></div>
  <svg class="pc-photo-traces" viewBox="0 0 440 250" preserveAspectRatio="none" aria-hidden="true" focusable="false">
    <path d="M22 179H92L129 142H245" class="pc-photo-path" pathLength="100"/>
    <path d="M22 179H92L129 142H245" class="pc-photo-packet" pathLength="100"/>
    <circle cx="92" cy="179" r="3" class="pc-photo-node"/>
    <path d="M24 70H105L129 94H245" class="pc-photo-path" pathLength="100"/>
    <path d="M24 70H105L129 94H245" class="pc-photo-packet pc-photo-packet-secondary" pathLength="100"/>
    <circle cx="105" cy="70" r="3" class="pc-photo-node"/>
  </svg>
  <div class="pc-workflow">
    <div class="pc-workflow-heading"><span><?= e($photoScene['caption']) ?></span><strong><?= e($photoScene['mode']) ?></strong></div>
    <ol class="pc-workflow-steps" aria-label="مراحل نمونه">
      <?php foreach ($photoScene['steps'] as $stepIndex => $step): ?>
        <li style="--step:<?= $stepIndex ?>"><span class="pc-workflow-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="<?= e($photoIcons[$photoKey][$stepIndex]) ?>"/></svg></span><span><?= e($step) ?></span><span class="pc-workflow-status" aria-hidden="true"></span></li>
      <?php endforeach; ?>
    </ol>
  </div>
</div>
