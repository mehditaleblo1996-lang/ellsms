<?php
// The scene is a conceptual service workflow over a licensed documentary photograph.
$photoScene = [
    'key' => 'voip-1',
    'caption' => 'مسیر تماس ورودی',
    'mode' => 'سانترال IP',
    'steps' => ['تماس مشتری', 'مسیریابی تماس', 'داخلی کارشناس'],
    'alt' => 'دو تلفن رومیزی تحت شبکه روی میز',
];
require __DIR__ . '/photo-workflow.php';
