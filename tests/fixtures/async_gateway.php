<?php
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing') exit;
$body = json_decode(file_get_contents('php://input'), true);
if (isset($body['recipients'])) {
    file_put_contents(getenv('ASYNC_RECORD'), "bridge\n", FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    echo json_encode(['results'=>[
        ['recipient'=>$body['recipients'][0],'ok'=>true,'message_id'=>'test-bridge-1'],
        ['recipient'=>$body['recipients'][1],'ok'=>false,'command_status'=>11],
    ]]);
    exit;
}
if (isset($body['phone_number'])) {
    file_put_contents(getenv('ASYNC_RECORD'), "bale\n", FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    switch ($body['message_data']['message']['text']) {
        case 'fallback': http_response_code(400); echo '{}'; break;
        case 'ambiguous': http_response_code(503); echo '{}'; break;
        default: echo json_encode(['message_id'=>'700000777']);
    }
    exit;
}
if (($body['contents'][0] ?? '') === 'accept-before-loss') {
    file_put_contents(getenv('ASYNC_RECORD'), "accepted:8181818181\n", FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    echo json_encode(['references'=>[8181818181]]);
    exit;
}
file_put_contents(getenv('ASYNC_RECORD'), count($body['destinations'])."\n", FILE_APPEND | LOCK_EX);
$mode = $body['contents'][0];
if ($mode === 'slow') sleep(2);
if ($mode === 'unknown') { http_response_code(503); exit; }
$ids = [];
foreach ($body['destinations'] as $i => $n) {
    $ids[] = ($mode === 'reject' || $i >= 98) ? -20 : random_int(1000000000, 9000000000);
}
header('Content-Type: application/json');
echo json_encode(['references'=>$ids]);
