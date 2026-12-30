<?php
/**
 * ELLSMS — the gateway transport: builds a provider request from a compiled connector, executes it,
 * and normalizes the answer (docs/sms-gateway-connectors.md §Transport).
 */
declare(strict_types=1);

/** The compiled section for a connector kind: 'send', 'status' or (#37) 'receive'. */
function gateway_connector_section(array $connector, string $connectorKind): array {
    return in_array($connectorKind, ['status', 'receive'], true) ? (array)$connector[$connectorKind] : $connector['send'];
}

function gateway_build_request(array $connector, string $connectorKind, array $context, ?int $routeId, ?int $operatorId): array {
    $section = gateway_connector_section($connector, $connectorKind);
    $merged = gateway_applicable_parameters($connector, $connectorKind, $routeId, $operatorId);
    $headers = [];
    $query = [];
    $body = [];
    $preview = ['headers' => [], 'query' => [], 'body' => []];
    foreach ($merged as $parameter) {
        $value = gateway_parameter_resolve($parameter, $context);
        $shown = $parameter['is_secret'] ? gateway_mask_secret((string)$value) : gateway_preview_value($value);
        switch ($parameter['location']) {
            case 'header':
                $headers[$parameter['key']] = (string)$value;
                $preview['headers'][$parameter['key']] = $shown;
                break;
            case 'query':
                $query[$parameter['key']] = $value;
                $preview['query'][$parameter['key']] = $shown;
                break;
            default:
                $body[$parameter['key']] = $value;
                $preview['body'][$parameter['key']] = $shown;
                break;
        }
    }
    $encodedBody = null;
    $method = $section['method'];
    if ($method !== 'GET' && $body !== []) {
        // A root-body parameter (GATEWAY_ROOT_BODY_KEY) is the whole body, e.g. a bare `[id,...]`
        // array. Compile time guarantees it is the only body parameter on a JSON connector.
        $rootBody = array_key_exists(GATEWAY_ROOT_BODY_KEY, $body) && is_array($body[GATEWAY_ROOT_BODY_KEY]);
        $encodedBody = $section['content_type'] === 'application/json'
            ? gateway_json_encode_body($rootBody ? $body[GATEWAY_ROOT_BODY_KEY] : $body)
            : http_build_query(gateway_form_values($body));
    }
    $path = (string)(parse_url($section['endpoint'], PHP_URL_PATH) ?: '/');
    $auth = gateway_auth_apply($section['auth'] ?? ['type' => 'none'], $method, $path, (string)$encodedBody, (string)($context['request_id'] ?? ''));
    $secretHeaders = gateway_auth_secret_headers($section['auth'] ?? ['type' => 'none']);
    foreach ($auth['headers'] as $name => $value) {
        $headers[$name] = $value;
        $preview['headers'][$name] = in_array($name, $secretHeaders, true) ? gateway_mask_secret($value) : $value;
    }
    foreach ($auth['query'] as $name => $value) {
        $query[$name] = $value;
        $preview['query'][$name] = gateway_mask_secret((string)$value);
    }
    $url = $section['endpoint'];
    if ($query !== []) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    $headerLines = ['Content-Type: ' . $section['content_type']];
    foreach ($headers as $name => $value) $headerLines[] = $name . ': ' . $value;
    return [
        'url'=>$url,'method'=>$method,'headers'=>$headerLines,'body'=>$encodedBody,'content_type'=>$section['content_type'],
        'preview'=>['endpoint'=>$section['endpoint'],'method'=>$method,'headers'=>$preview['headers'] + ['Content-Type'=>$section['content_type']],'query'=>$preview['query'],'body'=>$preview['body']],
    ];
}

function gateway_preview_value(mixed $value): mixed {
    if ($value instanceof GatewayJsonNumber) return $value->decimal;
    if (is_array($value)) return array_map('gateway_preview_value', $value);
    return $value;
}

function gateway_form_values(array $body): array {
    $out=[];
    foreach ($body as $key=>$value) {
        $out[$key] = $value instanceof GatewayJsonNumber ? $value->decimal : (is_array($value) ? array_map(static fn($v)=>$v instanceof GatewayJsonNumber ? $v->decimal : $v, $value) : $value);
    }
    return $out;
}

function gateway_applicable_parameters(array $connector, string $connectorKind, ?int $routeId, ?int $operatorId): array {
    $cacheKey=$connector['gateway_id'].':'.$connector['config_version'].':'.$connectorKind.':'.($routeId??'-').':'.($operatorId??'-');
    if (isset($GLOBALS['__gateway_param_sets'][$cacheKey])) return $GLOBALS['__gateway_param_sets'][$cacheKey]['parameters'];
    $section=gateway_connector_section($connector,$connectorKind);
    $parameters=$section['parameters'];
    $merged=gateway_parameters_merge($parameters['gateway']??[], $routeId!==null?($parameters['route'][$routeId]??[]):[], $operatorId!==null?($parameters['operator'][$operatorId]??[]):[]);
    $GLOBALS['__gateway_param_sets'][$cacheKey]=['parameters'=>$merged,'signature'=>gateway_parameter_set_signature($merged)];
    return $merged;
}

function gateway_parameter_signature(array $connector, string $connectorKind, ?int $routeId, ?int $operatorId): array {
    $cacheKey=$connector['gateway_id'].':'.$connector['config_version'].':'.$connectorKind.':'.($routeId??'-').':'.($operatorId??'-');
    if (!isset($GLOBALS['__gateway_param_sets'][$cacheKey])) gateway_applicable_parameters($connector,$connectorKind,$routeId,$operatorId);
    return $GLOBALS['__gateway_param_sets'][$cacheKey]['signature'];
}

function gateway_send_context(array $input): array {
    $recipients=is_array($input['recipients']??null)?array_values(array_map('strval',$input['recipients'])):[];
    $sender=(string)($input['sender']??''); $message=(string)($input['message']??''); $count=count($recipients);
    $perRecipientMessages=is_array($input['messages']??null)?$input['messages']:null;
    $messagesArray=$perRecipientMessages!==null?array_map(static fn(string $d):string=>(string)($perRecipientMessages[$d]??$message),$recipients):($count>0?array_fill(0,$count,$message):[]);
    $perRecipientIdempotencyKeys=is_array($input['idempotency_keys']??null)?$input['idempotency_keys']:null;
    $idempotencyKeysArray=$perRecipientIdempotencyKeys!==null?array_map(static fn(string $d):string=>(string)($perRecipientIdempotencyKeys[$d]??''),$recipients):[];
    $idempotencyIdsArray=gateway_idempotency_ids($idempotencyKeysArray);
    return [
        'sender'=>$sender,'recipient'=>(string)($input['recipient']??($recipients[0]??'')),'recipients'=>implode(',',$recipients),'recipients_array'=>$recipients,
        'senders_array'=>$count>0?array_fill(0,$count,$sender):[],'messages_array'=>$messagesArray,'idempotency_keys_array'=>$idempotencyKeysArray,'idempotency_ids_array'=>$idempotencyIdsArray,'request_tag'=>gateway_request_tag($idempotencyKeysArray),
        'message'=>$message,'message_type'=>(string)($input['message_type']??''),'request_id'=>(string)($input['request_id']??Logger::currentRequestId()),
        'organization_id'=>(string)($input['organization_id']??''),'operator_code'=>(string)($input['operator_code']??''),'route_code'=>(string)($input['route_code']??''),
        'gateway_code'=>(string)($input['gateway_code']??''),'sender_user_id'=>(string)($input['sender_user_id']??''),'timestamp'=>(string)time(),
    ];
}

/**
 * #36 — numeric form of the per-recipient idempotency keys ('ellsms:bulk_item:123' -> '123'),
 * positionally aligned. Returns [] unless EVERY key yields a positive integer: a provider such as
 * Vesal rejects the whole request when its id list is non-empty but shorter than the recipients.
 *
 * @param list<string> $keys
 * @return list<string>
 */
function gateway_idempotency_ids(array $keys): array {
    if ($keys === []) return [];
    $ids = [];
    foreach ($keys as $key) {
        if (preg_match('/:(\d{1,18})$/D', (string)$key, $m) !== 1 || (int)$m[1] <= 0) return [];
        $ids[] = ltrim($m[1], '0');
    }
    return $ids;
}

/**
 * The `request_tag` variable: 'ellsms:<lowest>-<highest>' bulk item id of this request, 'ellsms:<id>'
 * for one row, 'ellsms' when the request carries no bulk item (direct/API sends). With ids below
 * 10^15 it stays under PishgamRayan's 40-character userTag limit.
 *
 * @param list<string> $keys the request's idempotency keys ('ellsms:bulk_item:<id>')
 */
function gateway_request_tag(array $keys): string {
    $ids = [];
    foreach ($keys as $key) {
        if (preg_match('/:(\d{1,18})$/D', (string)$key, $m) === 1 && (int)$m[1] > 0) $ids[] = (int)$m[1];
    }
    if ($ids === []) return 'ellsms';
    $min = min($ids); $max = max($ids);
    return $min === $max ? 'ellsms:' . $min : 'ellsms:' . $min . '-' . $max;
}

function gateway_status_context(array $input): array {
    $ids=$input['provider_message_ids']??[]; if(!is_array($ids))$ids=[]; if($ids===[]&&($input['provider_message_id']??'')!=='')$ids=[(string)$input['provider_message_id']];
    return ['provider_message_id'=>(string)($input['provider_message_id']??($ids[0]??'')),'provider_message_ids'=>implode(',',array_map('strval',$ids)),'request_id'=>(string)($input['request_id']??Logger::currentRequestId()),'sender'=>(string)($input['sender']??''),'recipient'=>(string)($input['recipient']??''),'operator_code'=>(string)($input['operator_code']??''),'route_code'=>(string)($input['route_code']??''),'gateway_code'=>(string)($input['gateway_code']??''),'timestamp'=>(string)time()];
}

/* Issue #18: provider response normalization is a transport invariant, not admin configuration. */
const PROVIDER_RESPONSE_SUCCESS = 'SUCCESS';
const PROVIDER_RESPONSE_FAILED = 'FAILED';
const PROVIDER_RESPONSE_UNKNOWN = 'UNKNOWN';

/** A provider id may be numeric or opaque text, but never empty, boolean, float, negative sentinel or failure word. */
function gateway_provider_message_id_normalize(mixed $value): ?string {
    if ($value === null || is_bool($value) || is_float($value) || (!is_string($value) && !is_int($value))) return null;
    $id = trim((string)$value);
    if ($id === '' || mb_strlen($id) > 190 || preg_match('/[\x00-\x1F\x7F]/u', $id) === 1) return null;
    if (preg_match('/^-\d+$/D', $id) === 1) return null;
    if (in_array(strtolower($id), ['null','false','error','failed','failure','rejected','invalid'], true)) return null;
    return $id;
}

function gateway_provider_value_at(mixed $decoded, array $segments): mixed {
    return $segments === [] ? null : gateway_path_extract($segments, $decoded);
}

/** @param list<list<string>> $paths */
function gateway_provider_first_value(mixed $decoded, array $paths): mixed {
    foreach ($paths as $segments) {
        $value = gateway_provider_value_at($decoded, $segments);
        if ($value !== null) return $value;
    }
    return null;
}

function gateway_provider_message_id_candidate(array $section, mixed $decoded): mixed {
    $configured = $section['response']['provider_message_id'] ?? [];
    if ($configured !== []) {
        $value = gateway_provider_value_at($decoded, $configured);
        if ($value !== null) return $value;
    }
    return gateway_provider_first_value($decoded, [
        ['provider_message_id'], ['providerMessageId'], ['message_id'], ['messageId'], ['reference_id'], ['referenceId'],
        ['data','provider_message_id'], ['data','providerMessageId'], ['data','message_id'], ['data','messageId'], ['data','reference_id'], ['data','referenceId'], ['data','id'],
        ['result','provider_message_id'], ['result','providerMessageId'], ['result','message_id'], ['result','messageId'], ['result','reference_id'], ['result','referenceId'], ['result','id'],
        ['id'],
    ]);
}

function gateway_provider_error_code_candidate(array $section, mixed $decoded): ?string {
    $configured = $section['response']['error_code'] ?? [];
    $value = $configured !== [] ? gateway_provider_value_at($decoded, $configured) : null;
    if ($value === null) {
        $value = gateway_provider_first_value($decoded, [
            ['error_code'], ['errorCode'], ['data','error_code'], ['data','errorCode'], ['error','code'], ['result','error_code'], ['result','errorCode'],
        ]);
    }
    if (!is_scalar($value) || is_bool($value)) return null;
    $code = trim((string)$value);
    return $code === '' ? null : mb_strimwidth($code, 0, 190, '');
}

function gateway_provider_error_detail_candidate(mixed $decoded): ?string {
    $value = gateway_provider_first_value($decoded, [
        ['error_message'], ['errorMessage'], ['error','message'], ['data','error_message'], ['data','errorMessage'], ['result','error_message'], ['result','errorMessage'], ['message'],
    ]);
    if (!is_scalar($value) || is_bool($value)) return null;
    $detail = trim((string)$value);
    return $detail === '' ? null : mb_strimwidth($detail, 0, 500, '…');
}

/** Built-in failure recognition. Admin mappings can reclassify a code, but cannot suppress these signals. */
function gateway_provider_explicit_failure(mixed $decoded, ?string $providerErrorCode, mixed $messageIdCandidate): bool {
    if (is_string($providerErrorCode) && preg_match('/^-\d+$/D', $providerErrorCode) === 1) return true;
    if ((is_string($messageIdCandidate) || is_int($messageIdCandidate)) && preg_match('/^-\d+$/D', trim((string)$messageIdCandidate)) === 1) return true;
    if (!is_array($decoded)) return false;
    foreach ([['success'], ['ok'], ['data','success'], ['data','ok'], ['result','success'], ['result','ok']] as $path) {
        $value = gateway_provider_value_at($decoded, $path);
        if ($value === false || $value === 0 || $value === '0' || (is_string($value) && strtolower(trim($value)) === 'false')) return true;
    }
    foreach ([['status'], ['data','status'], ['result','status']] as $path) {
        $value = gateway_provider_value_at($decoded, $path);
        if (is_scalar($value) && in_array(strtolower(trim((string)$value)), ['error','failed','failure','rejected','invalid','denied'], true)) return true;
    }
    foreach ([['error'], ['errors']] as $path) {
        $value = gateway_provider_value_at($decoded, $path);
        if (is_array($value) && $value !== []) return true;
        if (is_string($value) && trim($value) !== '' && !in_array(strtolower(trim($value)), ['0','false','none','null'], true)) return true;
    }
    return false;
}

/**
 * Normalizes a send response into SUCCESS|FAILED|UNKNOWN.
 *
 * Built-in parsing is always evaluated. Admin success/response/error mappings are positive overrides:
 * they may identify a custom provider field or reclassify a known provider code, but an absent or
 * incomplete override never disables the built-in fallbacks and can never make an invalid message id
 * successful. UNKNOWN is reserved for a transport ambiguity (timeout/network failure with no provider
 * response); a malformed HTTP 2xx is FAILED/INVALID_RESPONSE.
 */
function gateway_normalize_provider_response(
    array $section,
    int $http,
    string $raw,
    mixed $decoded,
    bool $bodyIsJson,
    bool $requireMessageId = true,
    ?string $transportErrorClass = null,
    ?string $transportError = null
): array {
    if ($transportErrorClass !== null) {
        $unknown = in_array($transportErrorClass, [BackendError::TIMEOUT, BackendError::UNAVAILABLE], true);
        return [
            'outcome' => $unknown ? PROVIDER_RESPONSE_UNKNOWN : PROVIDER_RESPONSE_FAILED,
            'provider_message_id' => null,
            'provider_error_code' => null,
            'provider_error_detail' => $transportError !== null ? mb_strimwidth($transportError, 0, 500, '…') : null,
            'error_class' => $transportErrorClass,
            'reason' => $unknown ? 'transport_ambiguous' : 'transport_failed',
            'raw_response' => '',
        ];
    }

    $providerErrorCode = gateway_provider_error_code_candidate($section, $decoded);
    $messageIdCandidate = gateway_provider_message_id_candidate($section, $decoded);
    if ($providerErrorCode === null && (is_string($messageIdCandidate) || is_int($messageIdCandidate))) {
        $candidate = trim((string)$messageIdCandidate);
        if (preg_match('/^-\d+$/D', $candidate) === 1) $providerErrorCode = $candidate;
    }
    $providerErrorDetail = gateway_provider_error_detail_candidate($decoded);
    $explicitFailure = gateway_provider_explicit_failure($decoded, $providerErrorCode, $messageIdCandidate);
    $messageId = gateway_provider_message_id_normalize($messageIdCandidate);

    if ($http < 200 || $http >= 300) {
        return [
            'outcome'=>PROVIDER_RESPONSE_FAILED,'provider_message_id'=>null,'provider_error_code'=>$providerErrorCode,
            'provider_error_detail'=>$providerErrorDetail,'error_class'=>gateway_classify_failure($section,$http,$decoded,$bodyIsJson),
            'reason'=>'http_error','raw_response'=>$raw,
        ];
    }
    if (!$bodyIsJson) {
        return [
            'outcome'=>PROVIDER_RESPONSE_FAILED,'provider_message_id'=>null,'provider_error_code'=>$providerErrorCode,
            'provider_error_detail'=>$providerErrorDetail,'error_class'=>BackendError::INVALID_RESPONSE,
            'reason'=>'malformed_2xx','raw_response'=>$raw,
        ];
    }
    if ($explicitFailure) {
        return [
            'outcome'=>PROVIDER_RESPONSE_FAILED,'provider_message_id'=>null,'provider_error_code'=>$providerErrorCode,
            'provider_error_detail'=>$providerErrorDetail,'error_class'=>gateway_classify_failure($section,$http,$decoded,$bodyIsJson),
            'reason'=>'provider_error','raw_response'=>$raw,
        ];
    }

    $adminSuccess = gateway_success_rule_evaluate($section['success'] ?? gateway_success_rule_compile(null), $http, $decoded, $bodyIsJson);
    if ($requireMessageId && $messageId === null) {
        return [
            'outcome'=>PROVIDER_RESPONSE_FAILED,'provider_message_id'=>null,'provider_error_code'=>$providerErrorCode,
            'provider_error_detail'=>$providerErrorDetail,'error_class'=>BackendError::INVALID_RESPONSE,
            'reason'=>'missing_or_invalid_provider_message_id','raw_response'=>$raw,
        ];
    }

    return [
        'outcome'=>PROVIDER_RESPONSE_SUCCESS,'provider_message_id'=>$messageId,'provider_error_code'=>null,
        'provider_error_detail'=>null,'error_class'=>null,
        'reason'=>$adminSuccess?'admin_or_default_success':'builtin_success','raw_response'=>$raw,
    ];
}

function gateway_provider_response_raw_for_storage(string $raw): string {
    return mb_strimwidth($raw, 0, 65535, '…');
}

/** Best-effort evidence persistence: an audit failure must never turn a provider send into a send failure. */
function gateway_provider_response_audit(int $gatewayId, string $connectorKind, string $requestId, int $http, array $normalized): ?int {
    if ($gatewayId <= 0 || !in_array($connectorKind, ['send','status'], true)) return null;
    try {
        db()->prepare(
            'INSERT INTO ellsms_provider_response_audit
               (gateway_id, connector, request_id, http_status, normalized_outcome, provider_message_id,
                provider_error_code, provider_error_detail, raw_response)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $gatewayId,
            $connectorKind,
            mb_strimwidth($requestId, 0, 80, ''),
            max(0, min(65535, $http)),
            (string)($normalized['outcome'] ?? PROVIDER_RESPONSE_FAILED),
            isset($normalized['provider_message_id']) ? mb_strimwidth((string)$normalized['provider_message_id'], 0, 190, '') : null,
            isset($normalized['provider_error_code']) ? mb_strimwidth((string)$normalized['provider_error_code'], 0, 190, '') : null,
            isset($normalized['provider_error_detail']) ? mb_strimwidth((string)$normalized['provider_error_detail'], 0, 500, '…') : null,
            gateway_provider_response_raw_for_storage((string)($normalized['raw_response'] ?? '')),
        ]);
        return (int)db()->lastInsertId() ?: null;
    } catch (Throwable $t) {
        Logger::warning('gateway.response_audit_failed', ['gateway_id'=>$gatewayId,'connector'=>$connectorKind,'exception_class'=>get_class($t)]);
        Metrics::increment('gateway.response_audit_failure', 1, ['connector'=>$connectorKind]);
        return null;
    }
}

function gateway_execute(array $connector, string $connectorKind, array $request): array {
    $section=gateway_connector_section($connector,$connectorKind); $requestId=Logger::currentRequestId();
    $endpointCheck=gateway_endpoint_allowed($request['url']);
    if(!$endpointCheck['ok']){
        Logger::error('gateway.endpoint_rejected',['gateway_id'=>$connector['gateway_id'],'reason'=>$endpointCheck['reason']]);
        return ['ok'=>false,'http'=>0,'data'=>null,'error'=>$endpointCheck['reason'],'error_class'=>BackendError::PERMANENT,'request_id'=>$requestId,'raw'=>'','normalized_outcome'=>PROVIDER_RESPONSE_FAILED,'provider_message_id'=>null,'provider_error_code'=>null,'provider_error_detail'=>$endpointCheck['reason']];
    }
    $startedAt=microtime(true); $ch=curl_init($request['url']);
    $options=[CURLOPT_CUSTOMREQUEST=>$request['method'],CURLOPT_HTTPHEADER=>$request['headers'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>false,CURLOPT_CONNECTTIMEOUT_MS=>$section['connect_timeout_ms'],CURLOPT_TIMEOUT_MS=>$section['request_timeout_ms'],CURLOPT_SSL_VERIFYPEER=>$section['tls_verify'],CURLOPT_SSL_VERIFYHOST=>$section['tls_verify']?2:0,CURLOPT_FOLLOWLOCATION=>false];
    if($endpointCheck['resolve']!==[])$options[CURLOPT_RESOLVE]=$endpointCheck['resolve']; if($request['body']!==null)$options[CURLOPT_POSTFIELDS]=$request['body']; curl_setopt_array($ch,$options);
    $raw=curl_exec($ch); $curlErrno=curl_errno($ch); $curlError=curl_error($ch); $http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $elapsedMs=(int)round((microtime(true)-$startedAt)*1000);
    $metricTags=['gateway'=>$connector['gateway_code'],'connector'=>$connectorKind];
    if($raw===false){
        $errorClass=$curlErrno===CURLE_OPERATION_TIMEDOUT?BackendError::TIMEOUT:BackendError::UNAVAILABLE;
        // Never reached the provider (no connection at all): nothing can have been sent, so a resend
        // cannot duplicate a message (gateway_request_never_reached_provider()).
        $notSent=gateway_curl_error_never_reached_provider($curlErrno);
        $normalized=gateway_normalize_provider_response($section,0,'',null,false,$connectorKind==='send'&&$connector['send_mode']!=='batch',$errorClass,$curlError?:'connection failed');
        $auditId=gateway_provider_response_audit((int)$connector['gateway_id'],$connectorKind,$requestId,0,$normalized);
        Logger::error('gateway.request_failed',['gateway_id'=>$connector['gateway_id'],'config_version'=>$connector['config_version'],'connector'=>$connectorKind,'curl_errno'=>$curlErrno,'error_class'=>$errorClass,'normalized_outcome'=>$normalized['outcome'],'elapsed_ms'=>$elapsedMs,'request_id'=>$requestId]);
        Metrics::increment('gateway_send_failure',1,$metricTags+['error_class'=>$errorClass]);
        return ['ok'=>false,'not_sent'=>$notSent,'http'=>0,'data'=>null,'error'=>$curlError?:'connection failed','error_class'=>$errorClass,'request_id'=>$requestId,'audit_id'=>$auditId,'raw'=>'','normalized_outcome'=>$normalized['outcome'],'provider_message_id'=>null,'provider_error_code'=>null,'provider_error_detail'=>$normalized['provider_error_detail']];
    }
    $raw=(string)$raw;
    $decoded=json_decode($raw,true,512,JSON_BIGINT_AS_STRING); $bodyIsJson=json_last_error()===JSON_ERROR_NONE;
    if($connectorKind==='send'){
        $normalized=gateway_normalize_provider_response($section,$http,$raw,$decoded,$bodyIsJson,$connector['send_mode']!=='batch');
        $success=$normalized['outcome']===PROVIDER_RESPONSE_SUCCESS;
    }else{
        $success=gateway_success_rule_evaluate($section['success'],$http,$decoded,$bodyIsJson);
        $normalized=[
            'outcome'=>$success?PROVIDER_RESPONSE_SUCCESS:PROVIDER_RESPONSE_FAILED,
            'provider_message_id'=>null,
            'provider_error_code'=>gateway_provider_error_code_candidate($section,$decoded),
            'provider_error_detail'=>$success?null:gateway_provider_error_detail_candidate($decoded),
            'error_class'=>$success?null:gateway_classify_failure($section,$http,$decoded,$bodyIsJson),
            'reason'=>$success?'status_success':'status_failure',
            'raw_response'=>$raw,
        ];
    }
    $auditId=gateway_provider_response_audit((int)$connector['gateway_id'],$connectorKind,$requestId,$http,$normalized);
    Logger::info('gateway.request_completed',['gateway_id'=>$connector['gateway_id'],'config_version'=>$connector['config_version'],'connector'=>$connectorKind,'http'=>$http,'success'=>$success,'normalized_outcome'=>$normalized['outcome'],'elapsed_ms'=>$elapsedMs,'request_id'=>$requestId]);
    Metrics::timing('gateway_request',$elapsedMs,$metricTags+['result'=>strtolower((string)$normalized['outcome'])]); Metrics::increment(match($connectorKind){'status'=>'gateway_status_poll_total','receive'=>'gateway_receive_poll_total',default=>'gateway_send_total'},1,$metricTags);
    if($success)return ['ok'=>true,'http'=>$http,'data'=>$decoded,'error'=>null,'error_class'=>null,'request_id'=>$requestId,'audit_id'=>$auditId,'raw'=>$raw,'normalized_outcome'=>$normalized['outcome'],'provider_message_id'=>$normalized['provider_message_id'],'provider_error_code'=>null,'provider_error_detail'=>null];
    $errorClass=(string)($normalized['error_class']??gateway_classify_failure($section,$http,$decoded,$bodyIsJson)); Metrics::increment(match($connectorKind){'status'=>'gateway_status_poll_failure','receive'=>'gateway_receive_poll_failure',default=>'gateway_send_failure'},1,$metricTags+['error_class'=>$errorClass]);
    $error=$normalized['provider_error_detail']??mb_strimwidth($raw,0,1000,'…');
    // 429: the provider refused the request for its per-second limit — it was not processed.
    return ['ok'=>false,'not_sent'=>$http===429,'http'=>$http,'data'=>$decoded,'error'=>$error,'error_class'=>$errorClass,'request_id'=>$requestId,'audit_id'=>$auditId,'raw'=>$raw,'normalized_outcome'=>$normalized['outcome'],'provider_message_id'=>null,'provider_error_code'=>$normalized['provider_error_code'],'provider_error_detail'=>$normalized['provider_error_detail']];
}

/**
 * Whether a curl failure happened before the request reached the provider (name resolution or the
 * TCP connection failed), so the provider cannot have accepted anything. A timeout, a reset or a TLS
 * failure after connecting is NOT in this list: the provider may have received the request.
 */
function gateway_curl_error_never_reached_provider(int $curlErrno):bool{
    return in_array($curlErrno,[CURLE_COULDNT_RESOLVE_PROXY,CURLE_COULDNT_RESOLVE_HOST,CURLE_COULDNT_CONNECT],true);
}

function gateway_classify_failure(array $section,int $http,mixed $decoded,bool $bodyIsJson):string{
    $errorMap=$section['errors']??[]; if($errorMap!==[]){$codePath=$section['response']['error_code']??[];$providerCode=$codePath===[]?null:gateway_path_extract($codePath,$decoded);if($providerCode!==null&&isset($errorMap[(string)$providerCode]))return $errorMap[(string)$providerCode];}
    if($http>=200&&$http<300)return $bodyIsJson?BackendError::REJECTED:BackendError::INVALID_RESPONSE;
    return match(true){$http===401,$http===403=>BackendError::UNAUTHORIZED,$http===409=>BackendError::CONFLICT,$http===429=>BackendError::UNAVAILABLE,$http===400,$http===404,$http===422=>BackendError::REJECTED,$http>=500=>BackendError::UNAVAILABLE,default=>BackendError::PERMANENT};
}

function gateway_extract_message_id(array $section,mixed $decoded):?string{
    return gateway_provider_message_id_normalize(gateway_provider_message_id_candidate($section,$decoded));
}

function gateway_extract_batch_result(array $section,mixed $decoded):array{
    $batch=$section['batch']??null;if($batch===null)return ['sent'=>[],'message_ids'=>[]];
    $rows=$batch['rows_path']===[]?$decoded:gateway_path_extract($batch['rows_path'],$decoded);if(!is_array($rows))return ['sent'=>[],'message_ids'=>[]];
    $sent=[];$messageIds=[];
    foreach($rows as $row){
        if(!is_array($row))continue;
        $status=(string)($row[$batch['status_key']]??'');$destination=(string)($row[$batch['destination_key']]??'');
        if($destination!==''&&gateway_is_duplicate_answer($status,$batch['duplicate_values']??[])){$sent[]=$destination;Metrics::increment('gateway.provider_duplicate_accepted',1);continue;}
        if($destination===''||!in_array($status,$batch['success_values'],true))continue;
        $id=$batch['message_id_key']!==''?gateway_provider_message_id_normalize($row[$batch['message_id_key']]??null):null;
        if($id===null){Logger::warning('gateway.correlation.invalid_provider_id',['mode'=>'keyed']);Metrics::increment('gateway.correlation_failure',1,['reason'=>'invalid_provider_id']);continue;}
        $sent[]=$destination;$messageIds[$destination]=$id;
    }
    return ['sent'=>$sent,'message_ids'=>$messageIds];
}

function gateway_send(array $connector,array $input,?int $routeId,?int $operatorId=null):array{
    // «افزودن / حذف 98» of the sender line, for this gateway's wire format only (gateway_source_number()).
    if(isset($input['sender']))$input['sender']=gateway_source_number((string)$input['sender'],(string)($connector['source_98']??'as_is'));
    if(($connector['protocol']??'http')==='smpp')return smpp_gateway_send($connector,$input,$routeId,$operatorId); // #46
    $destinations=array_values(array_map('strval',$input['recipients']??[])); if($destinations===[])return gateway_send_failure('no destinations',BackendError::REJECTED);
    $input['gateway_code']=$connector['gateway_code']; $perMessage=$connector['send_mode']!=='batch'; $groups=[];$unsupported=[];$resolvedOperators=[];
    foreach($destinations as $destination){$operator=$operatorId!==null?['operator_id'=>$operatorId,'operator_code'=>(string)($connector['operators'][$operatorId]??'')]:gateway_resolve_recipient_operator($destination);if(!gateway_supports_operator($connector,$operator['operator_id'])){$unsupported[]=$destination;continue;}$signature=gateway_parameter_signature($connector,'send',$routeId,$operator['operator_id']);$groupKey=implode('|',[$connector['gateway_id'],$connector['config_version'],$routeId??'-',$signature['signature'],(string)($input['sender']??''),(string)($input['message_type']??''),($perMessage||$signature['per_recipient'])?$destination:'']);$groups[$groupKey]??=['operator'=>$operator,'destinations'=>[]];$groups[$groupKey]['destinations'][]=$destination;$resolvedOperators[$destination]=$operator['operator_id'];}
    if($groups===[])return gateway_send_failure('gateway does not carry this operator',BackendError::REJECTED);
    // A provider that caps recipients per request (PishgamRayan: 100) is served by batch mapping `max_recipients`:
    // each compatible group is split into requests of at most that many destinations. 0/absent = no cap.
    $cap=(int)($connector['send']['batch']['max_recipients']??0);
    if($cap>0){$chunked=[];foreach($groups as $groupKey=>$group){foreach(array_chunk($group['destinations'],$cap) as $chunkIndex=>$chunk)$chunked[$groupKey.'#'.$chunkIndex]=['operator'=>$group['operator'],'destinations'=>$chunk];}$groups=$chunked;}
    $sent=[];$messageIds=[];$rejected=[];$auditIds=[];$lastError=null;$lastClass=null;$lastHttp=0;$retryable=false;$lastOutcome=PROVIDER_RESPONSE_FAILED;$lastProviderErrorCode=null;$lastProviderErrorDetail=null;$failedRequests=0;$notSentRequests=0;$ambiguous=[];
    foreach($groups as $group){
        $groupDestinations=$group['destinations'];$operator=$group['operator'];
        $context=gateway_send_context(array_merge($input,['recipients'=>$groupDestinations,'recipient'=>$groupDestinations[0],'operator_code'=>$operator['operator_code']]));
        $request=gateway_build_request($connector,'send',$context,$routeId,$operator['operator_id']);$response=gateway_execute($connector,'send',$request);
        $lastOutcome=(string)($response['normalized_outcome']??PROVIDER_RESPONSE_FAILED);$lastProviderErrorCode=$response['provider_error_code']??null;$lastProviderErrorDetail=$response['provider_error_detail']??null;
        // Keep ambiguity per wire request even when a later group succeeds.
        if (!$response['ok'] && empty($response['not_sent']) &&
            ($lastOutcome === PROVIDER_RESPONSE_UNKNOWN || (int)$response['http'] >= 500
             || in_array($response['error_class'], [BackendError::INVALID_RESPONSE, BackendError::TIMEOUT], true))) {
            foreach ($groupDestinations as $destination) $ambiguous[$destination] = true;
        }
        if(!$response['ok']){send_meter_record((int)$connector['gateway_id'],0,count($groupDestinations));$failedRequests++;if(!empty($response['not_sent']))$notSentRequests++;$lastError=$response['error'];$lastClass=$response['error_class'];$lastHttp=$response['http'];$retryable=$retryable||BackendError::isRetryable((string)$response['error_class']);foreach($groupDestinations as $destination){$rejected[$destination]=(string)($response['provider_error_code']??$response['error_class']??'rejected');if(!empty($response['audit_id']))$auditIds[$destination]=(int)$response['audit_id'];}continue;}
        $lastHttp=$response['http'];[$groupSent,$groupIds,$groupRejected]=array_pad(gateway_read_send_response($connector,$response,$groupDestinations),3,[]);
        send_meter_record((int)$connector['gateway_id'],count($groupSent),count($groupDestinations)-count($groupSent));
        // Each recipient the provider did not accept keeps its own reason (a positional provider's
        // negative per-recipient code such as -11), so the send report can show why it failed.
        foreach(array_diff($groupDestinations,$groupSent) as $destination){$rejected[$destination]=(string)($groupRejected[$destination]??BackendError::INVALID_RESPONSE);if(!empty($response['audit_id']))$auditIds[$destination]=(int)$response['audit_id'];}
        if($groupSent===[]){$lastError='provider response did not contain valid per-recipient message ids';$lastClass=BackendError::INVALID_RESPONSE;$lastOutcome=PROVIDER_RESPONSE_FAILED;if($groupRejected!==[]){$lastProviderErrorCode=(string)reset($groupRejected);$lastError='provider rejected the recipient(s) with code '.$lastProviderErrorCode;$lastClass=BackendError::REJECTED;}continue;}
        foreach($groupSent as $destination)$sent[]=$destination;foreach($groupIds as $destination=>$messageId)$messageIds[$destination]=$messageId;
    }
    foreach($unsupported as $destination)$rejected[$destination]='operator_not_carried';
    if($unsupported!==[]){Logger::warning('gateway.send.operator_not_carried',['gateway_id'=>$connector['gateway_id'],'destination_count'=>count($unsupported)]);if($sent===[]&&$lastClass===null){$lastError='gateway does not carry this operator';$lastClass=BackendError::REJECTED;}}
    if($sent===[]&&$lastClass===null){$lastError='gateway rejected every destination';$lastClass=BackendError::REJECTED;}
    return ['ambiguous'=>$ambiguous,'ok'=>$sent!==[],'sent'=>$sent,'message_ids'=>$messageIds,'rejected'=>$rejected,'provider_audit_ids'=>$auditIds,'error'=>$sent===[]?$lastError:null,'error_class'=>$sent===[]?$lastClass:null,'http'=>$lastHttp,'retryable'=>$sent===[]?$retryable:false,'not_sent'=>$sent===[]&&$failedRequests>0&&$notSentRequests===$failedRequests&&$failedRequests===count($groups),'groups'=>count($groups),'operators'=>$resolvedOperators,'normalized_outcome'=>$sent!==[]?PROVIDER_RESPONSE_SUCCESS:$lastOutcome,'provider_error_code'=>$sent===[]?$lastProviderErrorCode:null,'provider_error_detail'=>$sent===[]?$lastProviderErrorDetail:null];
}

function gateway_send_failure(string $error,string $errorClass):array{return ['ok'=>false,'sent'=>[],'message_ids'=>[],'error'=>$error,'error_class'=>$errorClass,'http'=>0,'retryable'=>false,'groups'=>0,'operators'=>[],'normalized_outcome'=>PROVIDER_RESPONSE_FAILED,'provider_error_code'=>null,'provider_error_detail'=>$error];}
function gateway_resolve_recipient_operator(string $destination):array{$normalized=sms_pricing_normalize_prefix($destination)??'';$operator=sms_resolve_operator($normalized);return ['operator_id'=>$operator['operator_id']!==null?(int)$operator['operator_id']:null,'operator_code'=>(string)$operator['operator_code']];}

function gateway_read_send_response(array $connector,array $response,array $groupDestinations):array{
    if($connector['send_mode']==='batch'&&$connector['send']['batch']!==null){
        $batch=$connector['send']['batch'];
        if($batch['correlation_mode']==='position') return gateway_extract_positional_result($connector['send'],$response['data'],$groupDestinations);
        $batchResult=gateway_extract_batch_result($connector['send'],$response['data']);$accepted=array_values(array_intersect($batchResult['sent'],$groupDestinations));$ids=[];foreach($accepted as $destination)if(isset($batchResult['message_ids'][$destination]))$ids[$destination]=$batchResult['message_ids'][$destination];return [$accepted,$ids];
    }
    $messageId=gateway_provider_message_id_normalize($response['provider_message_id']??gateway_extract_message_id($connector['send'],$response['data']));
    if($messageId===null){Logger::warning('gateway.response.invalid_provider_message_id',['mode'=>'per_message']);Metrics::increment('gateway.provider_reference_rejected',1,['reason'=>'invalid_or_missing']);return [[],[]];}
    return [$groupDestinations,array_fill_keys($groupDestinations,$messageId)];
}

/** #36 — true when a per-recipient answer is one of the connector's configured "already accepted" values. */
function gateway_is_duplicate_answer(mixed $raw, array $duplicateValues): bool {
    if ($duplicateValues === [] || $raw === null || is_bool($raw) || is_array($raw)) return false;
    return in_array(trim((string)$raw), $duplicateValues, true);
}

function gateway_extract_positional_result(array $section,mixed $decoded,array $groupDestinations):array{
    $batch=$section['batch']??null;if($batch===null||$batch['provider_ids_path']===[])return [[],[]];
    $ids=gateway_path_extract($batch['provider_ids_path'],$decoded);
    if(!is_array($ids)){Logger::warning('gateway.correlation.positional_not_array',['destinations'=>count($groupDestinations)]);return [[],[]];}
    if(count($ids)!==count($groupDestinations)){Logger::warning('gateway.correlation.positional_count_mismatch',['expected'=>count($groupDestinations),'actual'=>count($ids)]);Metrics::increment('gateway.correlation_failure',1,['reason'=>'count_mismatch']);return [[],[]];}
    // The count matches, so position N still belongs to destination N. A non-id entry (typically a
    // provider's negative per-recipient error code, e.g. -5 for a blocked number) fails ONLY its own
    // destination. Rejecting the whole group here marked every neighbour failed although the provider
    // had accepted and delivered them (1 bad entry in a 1000-recipient batch = 999 false failures),
    // left them without a provider id so delivery was never polled, and never charged them.
    $accepted=[];$messageIds=[];$rejected=0;$rejectedCodes=[];$duplicates=0;$duplicateValues=$batch['duplicate_values']??[];
    foreach($groupDestinations as $index=>$destination){$id=gateway_provider_message_id_normalize($ids[$index]??null);if($id===null){if(gateway_is_duplicate_answer($ids[$index]??null,$duplicateValues)){$accepted[]=$destination;$duplicates++;continue;}$rejected++;$raw=$ids[$index]??null;$rejectedCodes[$destination]=is_scalar($raw)?mb_strimwidth((string)$raw,0,60,''):'invalid_provider_id';continue;}$accepted[]=$destination;$messageIds[$destination]=$id;}
    if($duplicates>0){Logger::info('gateway.correlation.already_accepted',['duplicates'=>$duplicates,'mode'=>'position']);Metrics::increment('gateway.provider_duplicate_accepted',$duplicates);}
    if($rejected>0){Logger::warning('gateway.correlation.positional_invalid_id',['rejected'=>$rejected,'accepted'=>count($accepted)]);Metrics::increment('gateway.correlation_failure',$rejected,['reason'=>'invalid_provider_id']);}
    return [$accepted,$messageIds,$rejectedCodes];
}

function gateway_transport_enabled():bool{return (string)env('SMS_GATEWAY_TRANSPORT','0')==='1';}
function gateway_connector_capability_for_sender(string $originator,?string $messageType):array{if(!gateway_transport_enabled())return ['ok'=>false,'per_recipient_content'=>false];$route=sms_pricing_route_for_sender($originator,sms_pricing_normalize_message_type($messageType));$resolved=gateway_for_sender($originator,$route);if(!$resolved['ok'])return ['ok'=>false,'per_recipient_content'=>false];return ['ok'=>true,'per_recipient_content'=>gateway_connector_supports_per_recipient_content($resolved['connector'])];}

function gateway_send_for_dispatch_group(array $user, string $originator, array $destinations, string $content, string $normalizedType, ?array $perDestinationContent, ?array $perDestinationIdempotencyKeys, ?array $route, int $dedicatedGatewayId = 0): ?array {
    // A group of recipients whose operator has a dedicated gateway (app/Sms/OperatorGateways.php) goes
    // through it; operator_gateway_split_groups() only tags a group with a gateway that can send.
    $dedicated = $dedicatedGatewayId > 0 ? gateway_compiled($dedicatedGatewayId) : null;
    $resolved = $dedicated !== null ? ['ok' => true, 'connector' => $dedicated, 'dedicated' => true] : gateway_for_sender($originator, $route);
    if (!$resolved['ok'] && !empty($resolved['pinned'])) {
        // The number is pinned to a gateway that cannot send right now: never fall back to another
        // gateway or the legacy path. A retryable failure lets bulk retry later and tells a direct send.
        Logger::warning('gateway.dispatch.pinned_gateway_unavailable', ['reason' => $resolved['reason'], 'gateway_id' => $resolved['gateway_id'] ?? null, 'originator' => $originator]);
        Metrics::increment('gateway_dispatch_pinned_unavailable', 1, ['reason' => $resolved['reason']]);
        $failure = gateway_send_failure('درگاه ارسال این شماره در دسترس نیست.', 'pinned_gateway_unavailable');
        $failure['retryable'] = true;
        $failure['not_sent'] = true; // no request was made
        $failure['gateway_id'] = $resolved['gateway_id'] ?? null;
        $failure['gateway_config_version'] = null;
        $failure['route_id'] = isset($route['route_id']) ? (int)$route['route_id'] : null;
        return $failure;
    }
    if (!$resolved['ok']) {
        Logger::warning('gateway.dispatch.falling_back_to_legacy', ['reason' => $resolved['reason'], 'route_id' => $route['route_id'] ?? null, 'user_id' => $user['id'] ?? null]);
        Metrics::increment('gateway_dispatch_fallback', 1, ['reason' => $resolved['reason']]);
        return null;
    }
    $connector = $resolved['connector'];
    $healthStartedAt = microtime(true);
    $result = gateway_send(
        $connector,
        [
            'sender' => $originator, 'recipients' => array_values(array_map('strval', $destinations)), 'message' => $content,
            'messages' => $perDestinationContent, 'idempotency_keys' => $perDestinationIdempotencyKeys,
            'message_type' => $normalizedType, 'sender_user_id' => (int)($user['provider_sender_id'] ?? $user['id'] ?? 0),
            'organization_id' => $user['organization_id'] ?? '', 'route_code' => (string)($route['route_code'] ?? ''),
        ],
        isset($route['route_id']) ? (int)$route['route_id'] : null
    );
    $healthElapsedMs = (microtime(true) - $healthStartedAt) * 1000;
    $result['gateway_id'] = $connector['gateway_id'];
    $result['gateway_config_version'] = $connector['config_version'];
    $result['route_id'] = isset($route['route_id']) ? (int)$route['route_id'] : null;

    if ($result['sent'] !== []) {
        provider_health_record_success(provider_health_key_for_gateway((int)$connector['gateway_id']), $healthElapsedMs);
    } elseif ($result['retryable'] ?? false) {
        $errorClass = (string)($result['error_class'] ?? $result['error'] ?? 'unknown');
        if ($errorClass === BackendError::TIMEOUT) provider_health_record_timeout(provider_health_key_for_gateway((int)$connector['gateway_id']), $errorClass);
        else provider_health_record_failure(provider_health_key_for_gateway((int)$connector['gateway_id']), $errorClass);
    }
    return $result;
}

function gateway_send_for_dispatch(array $user,string $originator,array $destinations,string $content,?string $messageType=null,?array $perDestinationContent=null,?array $perDestinationIdempotencyKeys=null):?array{
    if(!gateway_transport_enabled())return null;
    $normalizedType = sms_pricing_normalize_message_type($messageType);
    $destinations = array_values(array_map('strval', $destinations));

    $groups = sms_pricing_route_groups_for_destinations($originator, $normalizedType, $destinations);
    // Recipients whose operator has a dedicated gateway — for this line or every line — get groups of
    // their own (docs/operator-gateways.md).
    $groups = operator_gateway_split_groups($groups, $originator);
    if (count($groups) <= 1) {
        $route = $groups[0]['route'] ?? null;
        return gateway_send_for_dispatch_group($user, $originator, $destinations, $content, $normalizedType, $perDestinationContent, $perDestinationIdempotencyKeys, $route, (int)($groups[0]['gateway_id'] ?? 0));
    }

    $groupResults = [];
    foreach ($groups as $group) {
        $groupSet = array_flip($group['destinations']);
        $groupContent = $perDestinationContent !== null ? array_intersect_key($perDestinationContent, $groupSet) : null;
        $groupKeys = $perDestinationIdempotencyKeys !== null ? array_intersect_key($perDestinationIdempotencyKeys, $groupSet) : null;
        $result = gateway_send_for_dispatch_group($user, $originator, $group['destinations'], $content, $normalizedType, $groupContent, $groupKeys, $group['route'], (int)($group['gateway_id'] ?? 0));
        if ($result === null) return null;
        $groupResults[] = ['destinations' => $group['destinations'], 'result' => $result];
    }

    $sent = []; $messageIds = []; $operators = []; $routeIds = []; $gatewayIds = []; $rejected = []; $auditIds = []; $notSentDestinations = [];
    $anyOk = false; $lastError = null; $lastErrorClass = null; $lastHttp = 0; $retryable = false; $allNotSent = true;
    $lastGatewayId = null; $lastRouteId = null; $lastConfigVersion = null; $lastOutcome = PROVIDER_RESPONSE_FAILED; $lastProviderErrorCode = null; $lastProviderErrorDetail = null;
    foreach ($groupResults as $g) {
        $result = $g['result'];
        $anyOk = $anyOk || $result['ok'];
        foreach ($result['sent'] as $destination) { $sent[] = $destination; }
        foreach ($result['message_ids'] as $destination => $id) { $messageIds[$destination] = $id; }
        foreach ($result['operators'] as $destination => $operatorId) { $operators[$destination] = $operatorId; }
        foreach (($result['rejected'] ?? []) as $destination => $code) { $rejected[$destination] = $code; }
        foreach (($result['provider_audit_ids'] ?? []) as $destination => $auditId) { $auditIds[$destination] = $auditId; }
        foreach (($result['not_sent_destinations'] ?? []) as $destination => $flag) { if ($flag) $notSentDestinations[$destination] = true; }
        // A group whose request never reached its provider at all: each of its recipients is retry-safe.
        if (!$result['ok'] && !empty($result['not_sent']) && !empty($result['retryable'])) { foreach ($g['destinations'] as $destination) { $notSentDestinations[$destination] = true; } }
        foreach ($g['destinations'] as $destination) { $routeIds[$destination] = $result['route_id']; $gatewayIds[$destination] = $result['gateway_id']; }
        $lastGatewayId = $result['gateway_id']; $lastRouteId = $result['route_id']; $lastConfigVersion = $result['gateway_config_version'];
        $lastOutcome = (string)($result['normalized_outcome'] ?? $lastOutcome);
        $lastProviderErrorCode = $result['provider_error_code'] ?? $lastProviderErrorCode;
        $lastProviderErrorDetail = $result['provider_error_detail'] ?? $lastProviderErrorDetail;
        $allNotSent = $allNotSent && !$result['ok'] && !empty($result['not_sent']);
        if (!$result['ok']) { $lastError = $result['error']; $lastErrorClass = $result['error_class']; $lastHttp = $result['http']; $retryable = $retryable || ($result['retryable'] ?? false); }
    }

    return [
        'ok' => $anyOk, 'sent' => $sent, 'message_ids' => $messageIds, 'operators' => $operators, 'rejected' => $rejected, 'provider_audit_ids' => $auditIds,
        'route_ids' => $routeIds, 'gateway_ids' => $gatewayIds,
        'error' => $anyOk ? null : $lastError, 'error_class' => $anyOk ? null : $lastErrorClass,
        'http' => $lastHttp, 'retryable' => $anyOk ? false : $retryable, 'not_sent' => !$anyOk && $allNotSent, 'not_sent_destinations' => $notSentDestinations, 'groups' => count($groupResults),
        'gateway_id' => $lastGatewayId, 'gateway_config_version' => $lastConfigVersion, 'route_id' => $lastRouteId,
        'normalized_outcome' => $anyOk ? PROVIDER_RESPONSE_SUCCESS : $lastOutcome,
        'provider_error_code' => $anyOk ? null : $lastProviderErrorCode,
        'provider_error_detail' => $anyOk ? null : $lastProviderErrorDetail,
    ];
}

function gateway_endpoint_allowed(string $url):array{
    $refuse=static fn(string $reason):array=>['ok'=>false,'reason'=>$reason,'resolve'=>[],'addresses'=>[]];$parts=parse_url($url);if($parts===false||empty($parts['host']))return $refuse('endpoint_invalid');$scheme=strtolower((string)($parts['scheme']??''));if(!in_array($scheme,['http','https'],true))return $refuse('endpoint_scheme_not_allowed');$host=(string)$parts['host'];$port=isset($parts['port'])?(int)$parts['port']:($scheme==='https'?443:80);$production=app_env()==='production';if($production&&$scheme!=='https')return $refuse('endpoint_requires_https');foreach(gateway_internal_host_allowlist() as $allowed)if(strcasecmp($host,$allowed)===0)return ['ok'=>true,'reason'=>'','resolve'=>[],'addresses'=>[]];$addresses=gateway_resolve_host($host);if($addresses===[])return $refuse('endpoint_unresolvable');if($production||gateway_enforce_address_rules())foreach($addresses as $address)if(!gateway_address_is_public($address))return $refuse('endpoint_private_address_not_allowed');return ['ok'=>true,'reason'=>'','resolve'=>[$host.':'.$port.':'.$addresses[0]],'addresses'=>$addresses];
}
function gateway_enforce_address_rules():bool{return (string)env('SMS_GATEWAY_ENFORCE_ADDRESS_RULES','0')==='1';}
function gateway_address_is_public(string $address):bool{$binary=@inet_pton($address);if($binary===false)return false;if(strlen($binary)===16&&str_starts_with($binary,"\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")){$address=inet_ntop(substr($binary,12))?:$address;$binary=@inet_pton($address);if($binary===false)return false;}if(strlen($binary)===16){$first=ord($binary[0]);$second=ord($binary[1]);if($address==='::1'||$binary===str_repeat("\x00",15)."\x01")return false;if($binary===str_repeat("\x00",16))return false;if(($first&0xfe)===0xfc)return false;if($first===0xfe&&($second&0xc0)===0x80)return false;}return (bool)filter_var($address,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);}
function gateway_internal_host_allowlist():array{$raw=(string)env('SMS_GATEWAY_INTERNAL_HOSTS','');return $raw===''?[]:array_values(array_filter(array_map('trim',explode(',',$raw))));}
function gateway_dns_cache_seconds():int{return max(0,(int)(env('SMS_GATEWAY_DNS_CACHE_SECONDS','30')??'30'));}
function gateway_resolve_host(string $host):array{if(filter_var($host,FILTER_VALIDATE_IP))return [$host];$ttl=gateway_dns_cache_seconds();$cached=$GLOBALS['__gateway_dns'][$host]??null;if($ttl>0&&is_array($cached)&&(time()-$cached['at'])<$ttl)return $cached['addresses'];$addresses=[];$records=@dns_get_record($host,DNS_A|DNS_AAAA)?:[];foreach($records as $record){if(!empty($record['ip']))$addresses[]=(string)$record['ip'];if(!empty($record['ipv6']))$addresses[]=(string)$record['ipv6'];}if($addresses===[]){$resolved=gethostbyname($host);if($resolved!==$host&&filter_var($resolved,FILTER_VALIDATE_IP))$addresses[]=$resolved;}$addresses=array_values(array_unique($addresses));$GLOBALS['__gateway_dns'][$host]=['at'=>time(),'addresses'=>$addresses];return $addresses;}
function gateway_dns_cache_reset():void{$GLOBALS['__gateway_dns']=[];}
