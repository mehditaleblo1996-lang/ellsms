<?php
declare(strict_types=1);

const API_DISPATCH_REF = 'api_dispatch';

/** Freeze only routing identifiers. Never persist the compiled connector or its credentials. */
function api_dispatch_routes(string $line, array $numbers, string $channel): array {
    if ($channel === 'bale') {
        return bale_configured() ? array_fill_keys($numbers, ['channel'=>'bale']) : [];
    }
    if (!gateway_transport_enabled()) return [];
    $type = sms_pricing_normalize_message_type(null);
    $groups = operator_gateway_split_groups(sms_pricing_route_groups_for_destinations($line, $type, $numbers), $line);
    $routes = [];
    foreach ($groups as $group) {
        $route = $group['route'];
        $id = (int)($group['gateway_id'] ?? 0);
        $connector = $id ? gateway_compiled($id) : (gateway_for_sender($line, $route)['connector'] ?? null);
        if (empty($connector['send_enabled']) || (!empty($connector['is_mock']) && !gateway_mock_enabled())
            || !in_array($connector['protocol'] ?? 'http', ['http','smpp'], true)) continue;
        foreach ($group['destinations'] as $number) {
            $operator = gateway_resolve_recipient_operator((string)$number)['operator_id'];
            if (!gateway_supports_operator($connector, $operator)) continue;
            $routes[$number] = [
                'gateway' => (int)$connector['gateway_id'], 'version' => (int)$connector['config_version'],
                'route' => $route['route_id'] ?? null, 'code' => $route['route_code'] ?? '', 'operator' => $operator,
            ];
        }
    }
    return $routes;
}

function api_dispatch_allowed(array $user, string $line, string $text): bool {
    return impersonation_action_allowed('send.direct')
        && ($user['role'] === 'admin' || customer_account_block_reason($user['id']) === null)
        && organization_status($user['organization_id']) === 'active'
        && !user_has_no_send_line($user) && number_unsendable_reason($line) === null
        && can_use_originator($user, $line) && content_policy_violation($text) === null;
}

/** Called inside the same transaction that owns the idempotency row. */
function api_dispatch_admit(array $principal, array $user, string $line, array $numbers, string $text,
                            string $channel, ?string $key, ?int $lock, int $invalid, ?callable $whatsappCopy = null): void {
    $db = db();
    $org = (int)$principal['organization_id'];
    $uid = $user['id'];
    $line = (string)normalize_originator($line);
    // A number listed twice in ONE request is sent once (the gateway maps its answers by number). The
    // same number in another request is another message: only a repeated Idempotency-Key is a repeat.
    $numbers = array_values(array_unique($numbers));
    $parts = sms_parts_for_sender($text, $line);
    [$id, $public] = api_messages_insert([$org, $principal['api_key_id'], $uid, $line,
        json_encode($numbers, JSON_THROW_ON_ERROR), $text, 'queued', 0, count($numbers), $parts, null, $key]);
    if (!api_message_is_public_id($public) || message_id_key() === null) throw new RuntimeException('Missing message IDs');
    $optouts = line_optout_filter($line, $numbers);
    $eligible = array_values(array_diff($numbers, array_keys($optouts)));
    $useBale = $channel !== 'sms' && bale_configured();
    $balePrice = $useBale && $user['role'] !== 'admin' ? bale_price_credits() : 0;
    $routes = $eligible && api_dispatch_allowed($user, $line, $text) ? api_dispatch_routes($line, $eligible, $channel) : [];
    $accepted = array_values(array_intersect($eligible, array_keys($routes)));
    $count = count($accepted);
    $error = $eligible ? 'ارسال از مسیر مجاز ممکن نیست.' : LINE_OPTOUT_ERROR;
    $quotaError = false;
    if ($count) {
        $priced = $channel === 'bale'
            ? ['ok'=>true,'total_cost'=>0,'per_mobile'=>[],'groups'=>[]]
            : sms_pricing_price_single_content_for_reference($accepted, $text, $line, null,
            $user['role'] === 'admin', API_DISPATCH_REF, $public, $uid);
        $cost = (int)($priced['total_cost'] ?? 0);
        if ($useBale && $priced['ok']) {
            // At most one channel can win for a number. Reserve the larger of the two tariffs.
            foreach ($accepted as $n) {
                $cost += max(0, $balePrice - (int)($priced['per_mobile'][$n]['cost'] ?? 0));
            }
        }
        if (!$priced['ok']) {
            $error = cost_preview_reason_message('pricing_unavailable');
        } elseif (!usage_reserve_messages($org, $count, API_DISPATCH_REF, $public)['ok']) {
            $quotaError = true;
            $error = 'سهمیه ارسال کافی نیست.';
        } elseif ($cost && !wallet_reserve($uid, $cost, API_DISPATCH_REF, $public, 'reserve:api_dispatch:' . $public)['ok']) {
            usage_release_messages(API_DISPATCH_REF, $public);
            $error = 'اعتبار کافی نیست.';
        } else {
            // The generic lifecycle sweep must never release a live queue or review hold.
            if (billing_enabled()) {
                $db->prepare("UPDATE ellsms_usage_reservations SET expires_at=NULL
                    WHERE reference_type=? AND reference_id=? AND status='active'")->execute([API_DISPATCH_REF,$public]);
            }
            sms_price_snapshot_record($priced, $org, $uid, API_DISPATCH_REF, $public);
            $error = null;
        }
    }
    $insert = $db->prepare("INSERT INTO ellsms_message_attempts
        (organization_id,user_id,reference_type,reference_id,status,error_code,destination,originator,content,parts,send_channel)
        VALUES (?,?,?,?,?,?,?,?,?,?,'api')");
    $link = $db->prepare('INSERT INTO ellsms_api_message_attempts (attempt_id,api_message_id) VALUES (?,?)');
    // Same bookkeeping as a synchronous send: skipped opt-outs are «لیست سیاه» in the status report.
    send_drops_record($uid, $org, $line, 'optout', array_map('strval', array_keys($optouts)), $text, ['channel' => 'api']);
    $recipients = $keys = [];
    foreach ($numbers as $number) {
        $reason = isset($optouts[$number]) ? 'optout' : (!isset($routes[$number]) ? 'route_unavailable' : ($error ? 'admission_failed' : ''));
        // 'rejected' = never a send (opted out, or the whole request was refused), so no report counts it.
        // A number without a route in a request that does go out is a failed message like any other.
        $status = $reason === '' ? 'queued' : ($reason === 'route_unavailable' && $error === null ? 'failed' : 'rejected');
        $insert->execute([$org, $uid, 'direct_send', $public, $status, $reason, $number, $line, $text, $parts]);
        $attempt = (int)$db->lastInsertId();
        $link->execute([$attempt, $id]);
        if ($status === 'queued') $keys[$number] = 'api_dispatch:' . $attempt;
        $recipientId = message_public_id('attempt', $attempt);
        if (!$recipientId) throw new RuntimeException('Missing recipient ID');
        $recipients[] = ['destination' => $number, 'id' => $recipientId];
    }
    if ($error !== null) {
        $db->prepare("UPDATE ellsms_api_messages SET status='failed',error_code='send_failed' WHERE id=?")->execute([$id]);
        $body = api_messages_error_body($quotaError ? ApiResponse::CODE_QUOTA_EXCEEDED : ApiResponse::CODE_INVALID_REQUEST, $error);
        $body['error']['resource_id'] = $public;
        api_messages_finish($lock, $quotaError ? 429 : 402, $body, $public);
        return;
    }
    $db->prepare("INSERT INTO ellsms_api_dispatch_turn VALUES (?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE organization_id=organization_id")->execute([$org]);
    $plan = ['channel'=>$channel, 'reserve'=>$cost, 'bale_price'=>$balePrice,
        'bale_route'=>$useBale ? api_dispatch_bale_route() : null, 'keys' => $keys, 'routes' => $routes, 'priced' => $priced, 'billing' => billing_enabled()];
    $db->prepare('INSERT INTO ellsms_api_dispatch(message_id,organization_id,available_at,created_at,plan_json)
                  VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)')->execute([$id,$org,json_encode($plan, JSON_THROW_ON_ERROR)]);
    api_messages_finish($lock, 201, ['data' => [
        'id' => $public, 'status' => 'sent', 'sent_count' => $count,
        'total_count' => count($numbers),
        'channel' => $channel, 'sent_by_channel' => ['bale' => 0, 'sms' => 0],
        'message' => 'ارسال شد', 'recipients' => $recipients,
    ] + ($whatsappCopy !== null ? $whatsappCopy($numbers) : [])], $public);
    Metrics::increment('api.dispatch.admitted', 1);
}

function api_dispatch_bale_route(): string {
    return hash('sha256', bale_setting('bale_base_url','') . '|' . bale_setting('bale_bot_id',''));
}
