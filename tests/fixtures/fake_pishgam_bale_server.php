<?php
/**
 * A PishgamRayan messenger-shaped server (tests/Integration/BaleGatewayTest.php), modelled on the
 * provider's guides: /SocialMedia/<Method>, header `Authorization: <token>`, JSON answers.
 *
 * Every request is appended to ELLSMS_RECORDER_FILE. The last digits of the recipient steer the answer:
 *   …001 statusCode 17 (refused)   …002 HTTP 502 (outcome unknown)   …003 blackListCount 1
 *   …004 statusCode 20 (passing: retried)   anything else is accepted
 *
 *   php -S 127.0.0.1:PORT tests/fixtures/fake_pishgam_bale_server.php
 */

declare(strict_types=1);

$path = parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
file_put_contents((string)getenv('ELLSMS_RECORDER_FILE'), json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'query' => $_GET,
    'authorization' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 'body' => $in, 'form' => $_POST, 'files' => array_column($_FILES, 'name')], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json; charset=utf-8');
$out = static function (array $data, int $http = 200): never { http_response_code($http); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; };

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'test-bale-token') $out(['statusCode' => 34], 401);
switch ($path) {
    case '/SocialMedia/GetSocialMediaPrivateNumbers':
        // Spelled as in the guide's own sample answer.
        $out(['privateaNumbers' => [['id' => 1, 'number' => '50003', 'smsCp' => 21], ['id' => 2, 'number' => '60004', 'smsCp' => 22]], 'statusCode' => 0]);
    case '/SocialMedia/GetSocialMediaFiles':
        $out(['files' => [['id' => 22, 'title' => 'logo', 'status' => 2], ['id' => 23, 'title' => 'waiting', 'status' => 1]], 'statusCode' => 0]);
    case '/SocialMedia/CreateFile':
        $out(isset($_FILES['file'], $_POST['title']) ? ['message' => 'ok', 'socialMediaFileId' => 1234, 'statusCode' => 0] : ['statusCode' => 61], 200);
    case '/SocialMedia/DeleteFile':
        $out(['statusCode' => 0]);
    case '/SocialMedia/SendBaleOtp':
    case '/SocialMedia/SendSocialMedia':
        $otp = $path === '/SocialMedia/SendBaleOtp';
        if ($otp ? !isset($in['senderNumber'], $in['codes'][0]) : !isset($in['senderNumber'], $in['messageBody'], $in['socialMediaFileId'])) $out(['statusCode' => 61], 400);
        switch (substr((string)($in['recipientNumbers'][0] ?? ''), -3)) {
            case '001': $out(['statusCode' => 17], 400);
            case '002': http_response_code(502); echo 'bad gateway'; exit;
            case '003': $out(['statusCode' => 0, 'scheduledMessageId' => 5, 'blackListCount' => 1]);
            case '004': $out(['statusCode' => 20]);
        }
        $out($otp ? ['MessageId' => 44515346, 'statusCode' => 32] : ['statusCode' => 0, 'scheduledMessageId' => 12847926, 'blackListCount' => 0]);
}
$out(['statusCode' => 25], 404);
