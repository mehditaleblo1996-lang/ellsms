<?php
/**
 * ELLSMS public API — the Bale messenger through the Bale gateways (app/BaleGateways.php, docs/bale-gateways.md).
 *
 *   POST /api/v1/bale/messages       bale:send  one text to up to 100 numbers' Bale
 *   POST /api/v1/bale/otp            bale:send  one code to one number's Bale
 *   GET  /api/v1/bale/messages/{id}  bale:read  a send of either kind, with each recipient's state
 *
 * Bale only: no SMS goes out. To send an SMS and a copy to Bale, use "bale": true on POST /messages or
 * POST /otp. Sending is queued (201, status "queued"); the bale-worker sends within a second or two.
 * The key acts as its creating user (wallet, prices, menu access), like every other route.
 */

declare(strict_types=1);

/** The `bale` object of a message sent with "bale": true. Never throws: the SMS is already accepted. */
function api_bale_copy(array $principal, array $user, array $opts): array {
    try {
        return balegw_copy_public(balegw_send_create($user, $opts + ['source' => 'api_copy', 'api_key_id' => (int)$principal['api_key_id']]));
    } catch (Throwable $t) {
        // In a caller's transaction a database error may have ended it: let that caller retry or fail whole.
        if (db()->inTransaction()) throw $t;
        Logger::error('api.bale_copy_failed', ['ref' => $opts['ref_key'] ?? null, 'exception' => $t]);
        return ['status' => 'not_sent', 'reason' => 'internal_error', 'message' => 'The Bale copy could not be queued.'];
    }
}

function api_handle_bale_messages_send(array $ctx): void {
    $body = $ctx['body'];
    $fields = api_reject_client_pricing_fields($body);
    $raw = $body['destinations'] ?? null;
    if (!is_array($raw) || $raw === []) $fields['destinations'] = ['required'];
    elseif (!array_is_list($raw) || array_filter($raw, static fn($d): bool => !is_string($d))) $fields['destinations'] = ['must_be_array_of_strings'];
    elseif (count($raw) > API_MAX_MESSAGE_DESTINATIONS) $fields['destinations'] = ['too_many — max ' . API_MAX_MESSAGE_DESTINATIONS];
    elseif (($recipients = array_values(array_unique(array_filter(array_map('normalize_msisdn', $raw))))) === []) $fields['destinations'] = ['no_valid_destination'];
    $content = $body['content'] ?? null;
    if (!is_string($content) || trim($content) === '') $fields['content'] = ['required'];
    elseif (mb_strlen($content) > BALEGW_MAX_TEXT) $fields['content'] = ['too_long — max ' . BALEGW_MAX_TEXT . ' characters'];
    if ($fields) {
        ApiResponse::validationFailed($fields);
        return;
    }
    api_bale_send($ctx, 'POST /api/v1/bale/messages', ['kind' => 'text', 'content' => $content, 'recipients' => $recipients]);
}

function api_handle_bale_otp_send(array $ctx): void {
    $body = $ctx['body'];
    $fields = api_reject_client_pricing_fields($body);
    $number = is_string($body['destination'] ?? null) ? normalize_msisdn(from_persian_digits($body['destination'])) : null;
    if ($number === null) $fields['destination'] = ['required — one mobile number'];
    $code = is_string($body['code'] ?? null) ? balegw_code_normalize($body['code']) : null;
    if ($code === null) $fields['code'] = ['required — a string of 4 to 8 digits'];
    if ($fields) {
        ApiResponse::validationFailed($fields);
        return;
    }
    api_bale_send($ctx, 'POST /api/v1/bale/otp', ['kind' => 'otp', 'content' => $code, 'recipients' => [$number]]);
}

function api_bale_send(array $ctx, string $route, array $opts): void {
    $principal = $ctx['principal'];
    $user = api_shared_otp_user($principal);
    if ($user === null) return;
    $clientMessageId = api_messages_resolve_client_message_id($ctx['body']);
    $lockId = null;
    if ($clientMessageId !== null) {
        $lock = idempotency_begin($principal['organization_id'], $principal['api_key_id'], $route,
            $clientMessageId, idempotency_request_hash($ctx['raw']), IDEMPOTENCY_CLIENT_MESSAGE_ID_WINDOW_HOURS);
        if ($lock['action'] === 'replay') {
            ApiResponse::raw($lock['status'], $lock['body']);
            return;
        }
        if ($lock['action'] !== 'claimed') {
            ApiResponse::error(409, ApiResponse::CODE_CONFLICT, $lock['action'] === 'conflict'
                ? 'This client_message_id was already used with a different request body within the last 24 hours.'
                : 'A request with this client_message_id is still being processed. Retry shortly.');
            return;
        }
        $lockId = $lock['id'];
    }
    $r = balegw_send_create($user, $opts + ['source' => 'api', 'api_key_id' => (int)$principal['api_key_id'], 'client_message_id' => $clientMessageId]);
    if (!$r['ok']) {
        [$status, $code] = match ($r['code']) {
            'insufficient_credit' => [402, ApiResponse::CODE_INVALID_REQUEST],
            'not_configured', 'no_price' => [503, ApiResponse::CODE_SERVICE_UNAVAILABLE],
            'not_allowed' => [403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE],
            'impersonation_blocked', 'account_blocked', 'organization_suspended' => [403, ApiResponse::CODE_FORBIDDEN],
            default => [422, ApiResponse::CODE_VALIDATION_FAILED],
        };
        $error = api_messages_error_body($code, (string)$r['error']);
        $error['error']['reason'] = $r['code'];
        api_messages_finish($lockId, $status, $error);
        return;
    }
    api_messages_finish($lockId, 201, ['data' => balegw_send_public((array)balegw_send_find($user, (int)$r['id']))], (string)$r['id']);
}

function api_handle_bale_get(array $ctx): void {
    $user = api_shared_otp_user($ctx['principal']);
    if ($user === null) return;
    $id = (string)($ctx['params']['id'] ?? '');
    // Scoped to the key's organization even when an admin made the key.
    $send = ctype_digit($id) ? balegw_send_find(['role' => 'user'] + $user, (int)$id) : null;
    if ($send === null) {
        ApiResponse::error(404, ApiResponse::CODE_NOT_FOUND, 'Bale message not found.');
        return;
    }
    ApiResponse::success(200, balegw_send_public($send));
}
