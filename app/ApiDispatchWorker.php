<?php
declare(strict_types=1);
require_once __DIR__ . '/ApiDispatch.php';

/** How long one worker process keeps its request-scoped policy and routing caches, at least. */
const API_DISPATCH_PROCESS_SECONDS = 5;
/** A large pool replaces no more than this many processes per second; starting one costs CPU. */
const API_DISPATCH_STARTS_PER_SECOND = 4;

/** Recovery is ordered by eligibility time. The org lock serializes rate allocation only. */
function api_dispatch_claim(): ?array {
    return usage_retry_snapshot_conflict(static fn(): ?array => db_transaction(static function (PDO $db): ?array {
        $org = $db->query("SELECT t.organization_id FROM ellsms_api_dispatch_turn t
            WHERE next_at<=UTC_TIMESTAMP(6) AND EXISTS
              (SELECT 1 FROM ellsms_api_dispatch d WHERE d.organization_id=t.organization_id
               AND d.phase IN ('ready','claimed','sending','received') AND d.available_at<=UTC_TIMESTAMP())
            ORDER BY next_at LIMIT 1 FOR UPDATE SKIP LOCKED")->fetchColumn();
        if (!$org) return null;
        // One phase at a time, so each read is a single entry of dispatch_claim however long the queue
        // is. Expired leases come first, because they settle money, but each worker looks for them only
        // once a second: they are rare, and all workers of this customer wait while this one looks.
        $st = $db->prepare("SELECT *,TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP()) AS lag_seconds
            FROM ellsms_api_dispatch WHERE organization_id=? AND phase=?
            AND available_at<=UTC_TIMESTAMP() ORDER BY available_at,message_id LIMIT 1 FOR UPDATE SKIP LOCKED");
        $job = false;
        $recover = microtime(true) >= ($GLOBALS['api_dispatch_recover_at'] ?? 0);
        foreach ($recover ? ['received','sending','claimed','ready'] : ['ready','received','sending','claimed'] as $phase) {
            $st->execute([$org, $phase]);
            if ($job = $st->fetch()) break;
        }
        if ($recover) $GLOBALS['api_dispatch_recover_at'] = microtime(true) + 1;
        if (!$job) return null;
        $interval = (int)ceil(1000000 / max(1, (int)env('API_DISPATCH_JOBS_PER_SECOND', '1000')));
        $db->prepare("UPDATE ellsms_api_dispatch_turn SET next_at=UTC_TIMESTAMP(6)+INTERVAL ? MICROSECOND
                      WHERE organization_id=?")->execute([$interval, $org]);
        $job['token'] = bin2hex(random_bytes(16));
        $phase = in_array($job['phase'], ['sending','received'], true) ? $job['phase'] : 'claimed';
        $db->prepare("UPDATE ellsms_api_dispatch SET phase=?,token=?,tries=tries+1,
            available_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE message_id=?")
            ->execute([$phase, $job['token'], $job['message_id']]);
        return $job;
    }));
}

/** Whether a job is due now but waits for its organization's turn (or for a claim in progress). */
function api_dispatch_due(): bool {
    return (bool)db()->query("SELECT EXISTS (SELECT 1 FROM ellsms_api_dispatch
        WHERE phase='ready' AND available_at<=UTC_TIMESTAMP())")->fetchColumn();
}

/**
 * Hands an unsent job back so a fresh process decides. This process's routing and policy caches may be
 * older than the job itself, and a stale mismatch must not become a permanent failure.
 */
function api_dispatch_requeue_for_fresh_process(array $job): void {
    db()->prepare("UPDATE ellsms_api_dispatch SET phase='ready',token=NULL,tries=GREATEST(tries,1)-1,available_at=UTC_TIMESTAMP()
        WHERE message_id=? AND token=? AND phase='claimed'")->execute([$job['message_id'],$job['token']]);
    $GLOBALS['api_dispatch_restart'] = true;
}

/** Hands an unsent job back until its gateway has room again (GatewayLimits.php). Not a failed try. */
function api_dispatch_requeue_for_gateway(array $job, int $seconds): void {
    db()->prepare("UPDATE ellsms_api_dispatch SET phase='ready',token=NULL,tries=GREATEST(tries,1)-1,
        available_at=UTC_TIMESTAMP()+INTERVAL ? SECOND WHERE message_id=? AND token=? AND phase='claimed'")
        ->execute([max(1, $seconds),$job['message_id'],$job['token']]);
}

function api_dispatch_transition(array $job, string $from, string $to, int $delay, ?array $result = null): void {
    $st = db()->prepare("UPDATE ellsms_api_dispatch SET phase=?,available_at=UTC_TIMESTAMP()+INTERVAL ? SECOND,
        result_json=?,finished_at=IF(?='done',UTC_TIMESTAMP(),NULL)
        WHERE message_id=? AND token=? AND phase=? AND available_at>UTC_TIMESTAMP()");
    // A deadlock victim changed nothing. Losing this write after a send would lose the gateway's answer.
    usage_retry_snapshot_conflict(static fn() => $st->execute([$to,$delay,
        $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR),$to,$job['message_id'],$job['token'],$from]));
    if ($st->rowCount() !== 1) throw new RuntimeException('Dispatch claim expired');
}

function api_dispatch_send(array $job, array $msg, array $plan, array &$alerts = []): ?array {
    $line = $msg['originator'];
    $owner = backend_find_user_by_id((int)$msg['user_id']);
    $user = ['id' => (int)$msg['user_id'], 'organization_id' => (int)$msg['organization_id'],
        'role' => !empty($owner['is_admin']) ? 'admin' : 'user', 'originator' => $owner['originator'] ?? ''];
    $allowed = is_backend_account_active($owner) && has_panel_access($owner)
        && api_dispatch_allowed($user, $line, $msg['content']) && billing_enabled() === $plan['billing'];
    $numbers = array_map('strval', array_keys($plan['routes']));
    $blocked = line_optout_filter($line, $numbers);
    $bale = $plan['bale_route'] !== null;
    if ($bale && (!bale_configured() || api_dispatch_bale_route() !== $plan['bale_route'])) $allowed = false;
    $current = $allowed ? api_dispatch_routes($line, $numbers, $plan['channel']) : [];
    if (($GLOBALS['api_dispatch_jobs'] ?? 1) > 1) {
        foreach ($plan['routes'] as $n => $route) {
            if (!isset($blocked[$n]) && ($current[$n] ?? null) !== $route) {
                api_dispatch_requeue_for_fresh_process($job);
                return null;
            }
        }
    }
    $groups = $result = [];
    foreach ($plan['routes'] as $n => $route) {
        if (isset($blocked[$n])) {
            $result[$n] = ['state'=>'rejected','error'=>'optout'];
        } elseif (($current[$n] ?? null) !== $route) {
            $result[$n] = ['state'=>'failed','error'=>'route_unavailable'];
        } else {
            $groups[json_encode($route, JSON_THROW_ON_ERROR)][] = (string)$n;
        }
    }
    // Every gateway of this request must have room before anything is sent.
    $limits = $GLOBALS['api_dispatch_gateway_limits'] ??= gateway_limits_all() ?? [];
    $perGateway = [];
    if ($limits && $plan['channel'] !== 'bale') {
        foreach ($groups as $key => $batch) {
            $id = (int)json_decode($key, true)['gateway'];
            $perGateway[$id] = ($perGateway[$id] ?? 0) + count($batch);
        }
        ksort($perGateway);
    }
    $locks = [];
    try {
        foreach ($perGateway as $id => $count) {
            $lock = gateway_limits_acquire($id, $count, $limits, (int)($GLOBALS['api_dispatch_slot'] ?? 0));
            if (is_int($lock)) {
                api_dispatch_requeue_for_gateway($job, $lock);
                return null;
            }
            $locks[] = $lock;
        }
        return api_dispatch_transmit($job, $msg, $plan, $user, (string)($owner['username'] ?? ''), $groups, $result, $alerts);
    } finally {
        foreach ($locks as $lock) gateway_limits_release($lock);
    }
}

/** The part of api_dispatch_send() that calls the gateways. $groups: route JSON => its recipients. */
function api_dispatch_transmit(array $job, array $msg, array $plan, array $user, string $username, array $groups, array $result, array &$alerts): ?array {
    $line = $msg['originator'];
    $bale = $plan['bale_route'] !== null;
    // This committed fence is the point of no automatic return after an uncertain outcome.
    api_dispatch_transition($job, 'claimed', 'sending', 3600);
    $safeRetry = !$bale && $groups !== [];
    foreach ($groups as $key => $batch) {
        $route = json_decode($key, true, flags: JSON_THROW_ON_ERROR);
        if ($bale) {
            $fallback = [];
            foreach ($batch as $n) {
                bale_rate_limit();
                $reply = bale_http_send($n,$msg['content']);
                if ($reply['ok']) {
                    $result[$n] = ['state'=>'accepted','channel'=>'bale','provider'=>$reply['message_id'],'error'=>''];
                } elseif (empty($reply['definitive_rejection'])) {
                    $result[$n] = ['state'=>'unknown','channel'=>'bale','error'=>'bale_uncertain'];
                } elseif ($plan['channel'] === 'bale_sms') {
                    $fallback[] = $n;
                } else {
                    $result[$n] = ['state'=>'rejected','channel'=>'bale','error'=>'bale_rejected'];
                }
            }
            $batch = $fallback;
            if (!$batch) continue;
        }
        $connector = gateway_compiled($route['gateway']);
        $answer = send_meter_from('api', static fn(): array => gateway_send($connector, [
            'sender'=>$line, 'recipients'=>$batch, 'message'=>$msg['content'],
            'idempotency_keys'=>$plan['keys'],
            'message_type'=>sms_pricing_normalize_message_type(null), 'route_code'=>$route['code'],
            'sender_user_id'=>$user['id'], 'organization_id'=>$user['organization_id'],
        ], $route['route'], $route['operator']));
        $alerts[] = [$user + ['username' => $username], $line, $batch, $answer, ['gateway_id' => $route['gateway']]];
        $safeRetry = $safeRetry && !empty($answer['not_sent']);
        foreach ($batch as $n) {
            $providerId = $answer['message_ids'][$n] ?? null;
            $error = $answer['rejected'][$n] ?? BackendError::INVALID_RESPONSE;
            $state = match (true) {
                $providerId !== null => 'accepted',
                !empty($answer['not_sent']), !empty($answer['not_sent_destinations'][$n]) => 'failed',
                // A missing bridge result or network error is not an SMSC rejection.
                ($connector['protocol'] ?? '') === 'smpp' && !preg_match('/^0x[0-9A-F]{8}/D',(string)$error) => 'unknown',
                !empty($answer['ambiguous'][$n]), $error === BackendError::INVALID_RESPONSE => 'unknown',
                default => 'rejected',
            };
            $result[$n] = ['state'=>$state,'channel'=>'sms', 'provider'=>$providerId, 'error'=>$providerId !== null ? '' : mb_substr((string)$error,0,60),
                           'audit'=>$answer['provider_audit_ids'][$n] ?? null];
        }
    }
    if ($safeRetry && $job['tries'] < 4) {
        api_dispatch_transition($job,'sending','ready',2 ** ((int)$job['tries'] + 1));
        return null;
    }
    api_dispatch_transition($job,'sending','received',300,$result);
    return $result;
}

/** Bale or SMS for one recipient's outcome. A send cut off before its answer counts as the first channel tried. */
function api_dispatch_is_bale(array $r, array $plan): bool {
    return ($r['channel'] ?? ($r['state'] === 'unknown' && $plan['bale_route'] !== null ? 'bale' : 'sms')) === 'bale';
}

/**
 * Settles a job from its stored receipt; it can be replayed for settlement, never for transport.
 * An accepted recipient is charged, and so is an unknown one (timeout, 5xx, a worker cut off
 * mid-send): the gateway may have sent it. A refused or never-sent one costs nothing. A job with an
 * unknown recipient ends in 'review' with its money settled; api_dispatch_reconcile() refunds what
 * turns out not to have been sent.
 */
function api_dispatch_settle(array $job, array $msg, array $plan, array $result): void {
    usage_retry_snapshot_conflict(static fn() => db_transaction(static function (PDO $db) use ($job,$msg,$plan,$result): void {
        $st = $db->prepare('SELECT token,phase,result_json FROM ellsms_api_dispatch WHERE message_id=? FOR UPDATE');
        $st->execute([$job['message_id']]);
        $row = $st->fetch();
        if (!$row || $row['token'] !== $job['token'] || !in_array($row['phase'], ['sending','received','review'], true)) {
            throw new RuntimeException('Stale settlement');
        }
        $reconciling = $row['phase'] === 'review';
        $public = (string)$msg['public_id'];
        $org = (int)$msg['organization_id'];
        $uid = (int)$msg['user_id'];
        $st = $db->prepare("SELECT a.id,a.destination,a.status FROM ellsms_api_message_attempts l
            JOIN ellsms_message_attempts a ON a.id=l.attempt_id WHERE l.api_message_id=? FOR UPDATE");
        $st->execute([$msg['id']]);
        $attempts = [];
        foreach ($st->fetchAll() as $attempt) {
            if (isset($plan['routes'][$attempt['destination']])) $attempts[] = $attempt;
        }
        if (count($attempts) !== count($plan['routes'])) throw new RuntimeException('Incomplete attempts');
        // Destination => attempt id: SMS and Bale recipients to charge, accepted SMS, outcomes settled only now.
        $chargeSms = $chargeBale = $acceptedSms = $decided = [];
        $count = 0;
        $review = false;
        $update = $db->prepare("UPDATE ellsms_message_attempts SET status=?,error_code=?,gateway_id=?,gateway_config_version=?,
            route_id=?,operator_id=?,provider_message_id=?,provider_slot=?,delivery_status=?,provider_audit_id=?,
            attempted_at=NOW(),completed_at=NOW() WHERE id=?");
        $optouts = [];
        foreach ($attempts as $attempt) {
            $id = (int)$attempt['id'];
            $number = $attempt['destination'];
            $route = $plan['routes'][$number];
            $r = $result[$number] ?? ['state'=>'unknown','error'=>'dispatch_interrupted'];
            $isBale = api_dispatch_is_bale($r, $plan);
            $provider = $isBale ? null : ($r['provider'] ?? null);
            if ($r['state'] === 'accepted') {
                $count++;
                if (!$isBale) $acceptedSms[$number] = $id;
            }
            if ($r['state'] === 'unknown') $review = true;
            if (in_array($r['state'], ['accepted','unknown'], true)) {
                if ($isBale) $chargeBale[$number] = $id;
                else $chargeSms[$number] = $id;
            }
            // Settling again must preserve any DLR already received for a known sibling.
            if (!in_array($attempt['status'], ['queued','unknown'], true)) continue;
            if ($attempt['status'] === 'unknown') $decided[$number] = $id;
            // A refusal is the same 'failed' row every other send path writes, so every report counts it.
            $optout = $r['error'] === 'optout';
            if ($optout) $optouts[] = (string)$number;
            $status = $r['state'] === 'rejected' && !$optout ? 'failed' : $r['state'];
            if ($isBale) $route = [];
            $update->execute([$status,$r['error'],$route['gateway'] ?? null,$route['version'] ?? null,$route['route'] ?? null,$route['operator'] ?? null,
                $provider,$provider !== null ? $route['gateway'].':'.$provider : null,$provider !== null ? 'sent' : null,
                $r['audit'] ?? null,$id]);
        }
        $status = $review ? 'unknown' : ($count === 0 ? 'failed' : ($count === (int)$msg['total_count'] ? 'sent' : 'partially_sent'));
        $db->prepare('UPDATE ellsms_api_messages SET status=?,sent_count=?,error_code=? WHERE id=?')
            ->execute([$status,$count,$status === 'failed' ? 'send_failed' : null,$msg['id']]);
        if ($reconciling) {
            api_dispatch_settle_review($db, $msg, $plan,
                json_decode((string)$row['result_json'], true) ?: [], $result, $decided);
        } else {
            send_drops_record($uid, $org, (string)$msg['originator'], 'optout', $optouts, (string)$msg['content'], ['channel' => 'api']);
            $priced = $plan['priced'];
            $charged = count($chargeSms) + count($chargeBale);
            $actual = sms_pricing_settlement($priced,array_map('strval', array_keys($chargeSms)),count($chargeSms));
            $cost = $actual['cost'] + count($chargeBale) * $plan['bale_price'];
            if ($plan['bale_route'] !== null) api_dispatch_record_bale($msg,$plan,$result);
            if ($cost > 0) delivery_billing_record_attempt_charges($priced,$chargeSms,$actual['cost']);
            if ($actual['by_group']) sms_price_snapshot_settle(API_DISPATCH_REF,$public,$actual['by_group']);
        }
        if ($acceptedSms) line_optout_remember_sender($uid,$msg['originator'],array_map('strval', array_keys($acceptedSms)));
        // An unknown outcome is announced when it is reconciled, not guessed here.
        if (!$review) {
            webhook_event_emit($org, $count ? WebhookEvents::MESSAGE_SENT : WebhookEvents::MESSAGE_FAILED,
                'api_message',$public,['message_id'=>$public,'status'=>$status,'sent_count'=>$count,'total_count'=>(int)$msg['total_count'],
                'recipients'=>api_message_recipient_ids(api_message_attempt_ids((int)$msg['id']))]);
        }
        $db->prepare("UPDATE ellsms_api_dispatch SET phase=?,token=NULL,result_json=?,finished_at=UTC_TIMESTAMP() WHERE message_id=?")
           ->execute([$review ? 'review' : 'done',json_encode($result,JSON_THROW_ON_ERROR),$msg['id']]);
        if ($reconciling) return;
        // The customer's wallet and usage rows come last: every worker settling for this customer waits
        // for them, so the time from here to the commit is what limits one customer's speed.
        if ($cost > 0) {
            $commit = wallet_commit_reservation(API_DISPATCH_REF,$public,$cost,'commit:api_dispatch:'.$public,null,['sent'=>$charged]);
            if (!$commit['ok']) throw new RuntimeException('Wallet settlement failed');
        }
        if ($plan['reserve'] > 0) wallet_release_reservation(API_DISPATCH_REF,$public);
        if ($plan['billing'] && !billing_enabled()) throw new RuntimeException('Billing configuration changed');
        if ($plan['billing']) {
            foreach ([Limits::MONTHLY_MESSAGES, Limits::DAILY_MESSAGES] as $metric) {
                $usage = usage_commit(API_DISPATCH_REF,$public,$metric,$charged);
                if ($usage['reason'] !== 'committed' || $usage['committed'] !== $charged) {
                    throw new RuntimeException('Quota reservation mismatch');
                }
            }
        }
    }));
}

/** What one recipient costs on the channel it went out on. */
function api_dispatch_price(string $number, array $r, array $plan): int {
    return api_dispatch_is_bale($r, $plan) ? (int)$plan['bale_price'] : (int)($plan['priced']['per_mobile'][$number]['cost'] ?? 0);
}

/**
 * The money side of an operator's decision. $decided (destination => attempt id) was charged as unknown
 * from $before; whatever that is above the real cost goes back, once: all of it when nothing was sent.
 */
function api_dispatch_settle_review(PDO $db, array $msg, array $plan, array $before, array $result, array $decided): void {
    $public = (string)$msg['public_id'];
    foreach ($decided as $number => $attemptId) {
        $number = (string)$number;
        $r = $result[$number];
        $sent = $r['state'] === 'accepted';
        $isBale = api_dispatch_is_bale($r, $plan);
        $due = $sent ? api_dispatch_price($number, $r, $plan) : 0;
        $refund = api_dispatch_price($number, $before[$number] ?? ['state' => 'unknown'], $plan) - $due;
        if ($refund > 0) {
            wallet_credit((int)$msg['user_id'], $refund, 'refund', API_DISPATCH_REF, $public,
                'refund:api_dispatch:' . $attemptId, null, ['attempt_id' => $attemptId, 'reason' => 'verified_outcome']);
        }
        if (delivery_billing_available()) {
            $db->prepare('UPDATE ellsms_message_attempts SET charged_credits=? WHERE id=?')
               ->execute([$sent && !$isBale && $due > 0 ? $due : null, $attemptId]);
        }
        if ($plan['bale_route'] !== null) {
            $won = $sent && $isBale;
            $db->prepare("UPDATE ellsms_channel_messages SET status=?,provider_message_id=?,error=?,cost_credits=?
                WHERE reference_type=? AND reference_id=? AND destination=?")
               ->execute([$won ? 'accepted' : 'failed', $won ? $r['provider'] : null, $won ? null : 'bale_rejected',
                          $won ? $due : 0, API_DISPATCH_REF, $public, $number]);
        }
    }
}

function api_dispatch_work(): bool {
    if (db()->inTransaction()) throw new LogicException('Worker must own its transactions');
    $job = api_dispatch_claim();
    if (!$job) return false;
    $GLOBALS['api_dispatch_jobs'] = ($GLOBALS['api_dispatch_jobs'] ?? 0) + 1;
    Metrics::increment('api.dispatch.claimed',1);
    Metrics::timing('api.dispatch.lag_ms',(int)$job['lag_seconds'] * 1000);
    $st = db()->prepare('SELECT * FROM ellsms_api_messages WHERE id=? AND organization_id=?');
    $st->execute([$job['message_id'],$job['organization_id']]);
    $msg = $st->fetch();
    $plan = json_decode($job['plan_json'],true,flags:JSON_THROW_ON_ERROR);
    $alerts = [];
    $result = match ($job['phase']) {
        'sending' => [],
        'received' => json_decode($job['result_json'],true,flags:JSON_THROW_ON_ERROR),
        default => api_dispatch_send($job,$msg,$plan,$alerts),
    };
    if ($result !== null) api_dispatch_settle($job,$msg,$plan,$result);
    // The same Telegram alert (and recovery) as every other send path. It never throws, and it comes last:
    // a slow Telegram must not delay storing the gateway's answer.
    foreach ($alerts as $alert) gateway_rejection_alert_observe(...$alert);
    return true;
}

/** Offline operator decision, keyed by public recipient ID. No gateway calls or job requeue. */
function api_dispatch_reconcile(string $public, array $decisions): void {
    db_transaction(static function (PDO $db) use ($public,$decisions): void {
        $st = $db->prepare("SELECT m.*,d.phase,d.token,d.plan_json,d.result_json
            FROM ellsms_api_dispatch d JOIN ellsms_api_messages m ON m.id=d.message_id
            WHERE m.public_id=? AND d.phase='review' FOR UPDATE");
        $st->execute([$public]);
        $msg = $st->fetch();
        if (!$msg) throw new RuntimeException('No outstanding review');
        $plan = json_decode($msg['plan_json'],true,flags:JSON_THROW_ON_ERROR);
        $result = json_decode($msg['result_json'],true,flags:JSON_THROW_ON_ERROR);
        $st = $db->prepare("SELECT a.id,a.destination FROM ellsms_api_message_attempts l
            JOIN ellsms_message_attempts a ON a.id=l.attempt_id WHERE l.api_message_id=? AND a.status='unknown' FOR UPDATE");
        $st->execute([$msg['id']]);
        $unknown = $st->fetchAll();
        if (!$unknown || count($unknown) !== count($decisions)) throw new InvalidArgumentException('Incomplete evidence');
        foreach ($unknown as $row) {
            $id = message_public_id('attempt',(int)$row['id']);
            $decision = $decisions[$id] ?? [];
            $provider = gateway_provider_message_id_normalize($decision['provider_id'] ?? null);
            $channel = $decision['channel'] ?? ($plan['bale_route'] === null ? 'sms' : $plan['channel']);
            if (!in_array($channel,['sms','bale'],true) || ($channel === 'sms' && $plan['channel'] === 'bale')
                || ($channel === 'bale' && $plan['bale_route'] === null)) throw new InvalidArgumentException('Missing channel evidence');
            $result[$row['destination']] = match (true) {
                ($decision['state'] ?? '') === 'accepted' && $provider !== null =>
                    ['state'=>'accepted','channel'=>$channel,'provider'=>$provider,'error'=>''],
                ($decision['state'] ?? '') === 'rejected' && $provider === null =>
                    ['state'=>'rejected','channel'=>$channel,'error'=>'verified_rejection'],
                default => throw new InvalidArgumentException('Invalid evidence'),
            };
        }
        api_dispatch_settle(['message_id'=>$msg['id'],'token'=>null],$msg,$plan,$result);
    });
}

/** Persist Bale history alongside the wallet settlement, including a definitive fallback. */
function api_dispatch_record_bale(array $msg, array $plan, array $result): void {
    $insert = db()->prepare("INSERT INTO ellsms_channel_messages
        (channel,organization_id,user_id,reference_type,reference_id,destination,content,status,provider_message_id,error,cost_credits)
        VALUES ('bale',?,?,?,?,?,?,?,?,?,?)");
    foreach ($result as $number=>$r) {
        if (!isset($r['channel'])) continue;
        $won = $r['channel'] === 'bale' && $r['state'] === 'accepted';
        $uncertain = $r['channel'] === 'bale' && $r['state'] === 'unknown';
        $insert->execute([$msg['organization_id'],$msg['user_id'],API_DISPATCH_REF,$msg['public_id'],$number,$msg['content'],
            $won ? 'accepted' : 'failed', $won ? $r['provider'] : null, $won ? null : ($uncertain ? 'bale_uncertain' : 'bale_rejected'),
            $won || $uncertain ? $plan['bale_price'] : 0]);
    }
}
