<?php
/**
 * ELLSMS public API — the WhatsApp service (app/WhatsApp.php, docs/whatsapp-service.md).
 *
 *   GET  /api/v1/whatsapp/accounts        whatsapp:read  the caller's linked numbers and today's usage
 *   POST /api/v1/whatsapp/messages        whatsapp:send  queue one message (OTP / notification) to one number
 *   GET  /api/v1/whatsapp/messages/{id}   whatsapp:read  its state: queued, sending, sent, delivered, read, failed
 *
 * Sending is asynchronous, like the Telegram routes: POST answers 202 and the outcome arrives through GET
 * or the whatsapp.message.* webhooks. The key acts as its creating user (wallet, limits, numbers).
 */

declare(strict_types=1);

/** The acting user for $principal, or null (response already sent). */
function api_whatsapp_user(array $principal): ?array {
    if (!wa_service_enabled()) {
        ApiResponse::error(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'The WhatsApp service is not enabled on this deployment.');
        return null;
    }
    $owner = backend_find_user_by_id($principal['created_by_user_id']);
    if (!is_backend_account_active($owner) || !has_panel_access($owner)) {
        ApiResponse::error(403, ApiResponse::CODE_FORBIDDEN, 'The account this API key acts on behalf of is no longer active.');
        return null;
    }
    $user = ['id' => (int)$owner['id'], 'role' => $owner['is_admin'] ? 'admin' : 'user', 'organization_id' => $principal['organization_id']];
    if (!wa_user_config($user)['enabled']) {
        ApiResponse::error(403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE, 'The WhatsApp service is not enabled for this account.');
        return null;
    }
    return $user;
}

function api_handle_whatsapp_accounts(array $ctx): void {
    $user = api_whatsapp_user($ctx['principal']);
    if ($user === null) return;
    $config = wa_user_config($user);
    $out = [];
    foreach (wa_accounts_for_user((int)$user['id']) as $a) {
        if (in_array($a['status'], ['disconnected', 'error'], true)) continue;
        $out[] = [
            'id'               => (int)$a['id'],
            'phone'            => tg_mask_phone((string)$a['phone']),
            'name'             => $a['display_name'],
            'status'           => (int)$a['logout_requested'] === 1 ? 'disconnecting' : (string)$a['status'],
            'connected'        => (int)$a['connected'] === 1,
            'limited_until'    => $a['limited_until'] !== null ? date('c', strtotime((string)$a['limited_until'])) : null,
            'sent_today'       => (int)$a['sent_today'],
            'daily_send_limit' => $config['daily_send_limit'],
        ];
    }
    ApiResponse::success(200, $out, ['price_otp' => $config['price_otp'], 'price_text' => $config['price_text'], 'price_media' => $config['price_media'], 'unit' => SMS_PRICING_CURRENCY]);
}

function api_handle_whatsapp_send(array $ctx): void {
    $principal = $ctx['principal'];
    $body = $ctx['body'];
    $fields = api_reject_client_pricing_fields($body);
    $to = $body['to'] ?? null;
    $phone = is_string($to) || is_int($to) ? tg_normalize_phone((string)$to) : null;
    if ($phone === null) $fields['to'] = ['required — one mobile number, e.g. 09121234567 or +989121234567'];
    $text = $body['text'] ?? null;
    if (!is_string($text) || trim($text) === '') $fields['text'] = ['required'];
    $kind = $body['kind'] ?? 'otp';
    if (!is_string($kind) || !array_key_exists($kind, WA_KINDS)) $fields['kind'] = ['must_be_one_of: ' . implode(', ', array_keys(WA_KINDS))];
    $accountId = $body['account_id'] ?? 0;
    if (!is_int($accountId) && !(is_string($accountId) && ctype_digit($accountId))) $fields['account_id'] = ['must_be_integer'];
    if ($fields) {
        ApiResponse::validationFailed($fields);
        return;
    }
    $user = api_whatsapp_user($principal);
    if ($user === null) return;

    $clientMessageId = api_messages_resolve_client_message_id($body);
    $lockId = null;
    if ($clientMessageId !== null) {
        $lock = idempotency_begin($principal['organization_id'], $principal['api_key_id'], 'POST /api/v1/whatsapp/messages',
            $clientMessageId, idempotency_request_hash($ctx['raw']), IDEMPOTENCY_CLIENT_MESSAGE_ID_WINDOW_HOURS);
        if ($lock['action'] === 'replay') {
            ApiResponse::raw($lock['status'], $lock['body']);
            return;
        }
        if ($lock['action'] === 'conflict') {
            ApiResponse::error(409, ApiResponse::CODE_CONFLICT, 'This client_message_id was already used with a different request body within the last 24 hours.');
            return;
        }
        if ($lock['action'] === 'in_progress') {
            ApiResponse::error(409, ApiResponse::CODE_CONFLICT, 'A request with this client_message_id is still being processed. Retry shortly.');
            return;
        }
        $lockId = $lock['id'];
    }
    if ($principal['organization_status'] === 'suspended') {
        api_messages_finish($lockId, 403, api_messages_error_body(ApiResponse::CODE_FORBIDDEN, 'This organization is suspended — sending is blocked until it is reinstated.'));
        return;
    }

    $r = wa_campaign_create($user, [
        'kind' => $kind, 'title' => 'API', 'account_id' => (int)$accountId, 'content' => $text, 'recipients' => [$phone],
        'acknowledged' => !empty($body['acknowledge_block_risk']),
        'source' => 'api', 'api_key_id' => (int)$principal['api_key_id'], 'client_message_id' => $clientMessageId,
    ]);
    if (!$r['ok']) {
        [$status, $code] = match ($r['code']) {
            'insufficient_credit' => [402, ApiResponse::CODE_INVALID_REQUEST],
            'not_enabled' => [403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE],
            'impersonation_blocked' => [403, ApiResponse::CODE_FORBIDDEN],
            'no_account', 'invalid_account' => [409, ApiResponse::CODE_CONFLICT],
            default => [422, ApiResponse::CODE_VALIDATION_FAILED],
        };
        $error = api_messages_error_body($code, $r['error']);
        $error['error']['reason'] = $r['code'];
        api_messages_finish($lockId, $status, $error);
        return;
    }
    $row = api_whatsapp_message_row($user, $r['message_ids'][0]);
    api_messages_finish($lockId, 202, ['data' => wa_message_public($row)], (string)$row['id']);
}

function api_whatsapp_message_row(array $user, int $id): ?array {
    $st = db()->prepare('SELECT * FROM ellsms_wa_messages WHERE id = ? AND user_id = ?');
    $st->execute([$id, (int)$user['id']]);
    return $st->fetch() ?: null;
}

function api_handle_whatsapp_message_get(array $ctx): void {
    $user = api_whatsapp_user($ctx['principal']);
    if ($user === null) return;
    $id = (string)($ctx['params']['id'] ?? '');
    $row = ctype_digit($id) ? api_whatsapp_message_row($user, (int)$id) : null;
    if ($row === null) {
        ApiResponse::error(404, ApiResponse::CODE_NOT_FOUND, 'WhatsApp message not found.');
        return;
    }
    ApiResponse::success(200, wa_message_public($row));
}
