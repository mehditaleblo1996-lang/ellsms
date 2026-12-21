<?php
/**
 * A dedicated sending gateway per operator — docs/operator-gateways.md.
 *
 * ellsms_sms_operator_gateways (migration 2026_12_21_smpp_rx_port_operator_gateways.sql) names at most one
 * gateway per operator. A recipient of that operator is sent through it, whatever route or line pin the
 * send would otherwise use; recipients of every other operator are untouched. Example: Hamrah-e Avval keeps
 * going through its route's gateway while Irancell and Rightel recipients of the same send go through
 * smpp_armaghan_mtn / smpp_armaghan_rightel.
 *
 * A dedicated gateway is only used while it CAN send: active, sending on, not a disabled mock, it carries
 * the operator, and — for SMPP — its password is stored. Otherwise the recipient keeps the normal choice
 * (pin → route → default), so a half-configured dedicated gateway never holds up traffic.
 *
 * The map is loaded in ONE query and cached for gateway_version_check_seconds(), like the number pins; an
 * empty table costs nothing on the send path.
 */

/**
 * operator_id => gateway_id of every dedicated choice whose gateway is active, sending and (SMPP) has a
 * password. Cached; reset by gateway_cache_reset().
 *
 * @return array<int,int>
 */
function operator_gateway_map(): array {
    $cached = $GLOBALS['__operator_gateway_map'] ?? null;
    $loadedAt = (int)($GLOBALS['__operator_gateway_map_at'] ?? 0);
    $ttl = gateway_version_check_seconds();
    if (is_array($cached) && $ttl > 0 && (time() - $loadedAt) < $ttl) {
        return $cached;
    }
    $map = [];
    try {
        $rows = db()->query(
            "SELECT og.operator_id, og.gateway_id
               FROM ellsms_sms_operator_gateways og
               JOIN ellsms_sms_gateways g ON g.id = og.gateway_id AND g.status = 'active' AND g.send_enabled = 1
              WHERE g.protocol <> 'smpp'
                 OR EXISTS (SELECT 1 FROM ellsms_sms_gateway_secrets s WHERE s.gateway_id = g.id AND s.secret_key = 'smpp_password')"
        )->fetchAll();
        foreach ($rows as $row) {
            $map[(int)$row['operator_id']] = (int)$row['gateway_id'];
        }
    } catch (Throwable) {
        // Before the migration (no table) no operator has a dedicated gateway.
        $map = [];
    }
    $GLOBALS['__operator_gateway_map'] = $map;
    $GLOBALS['__operator_gateway_map_at'] = time();
    return $map;
}

function operator_gateway_cache_reset(): void {
    $GLOBALS['__operator_gateway_map'] = null;
    $GLOBALS['__operator_gateway_map_at'] = 0;
}

/**
 * The compiled dedicated gateway for a recipient, or null when its operator has none that can send now.
 * $msisdn may be in any accepted format.
 */
function operator_gateway_for_destination(string $msisdn): ?array {
    $map = operator_gateway_map();
    if ($map === []) {
        return null;
    }
    $normalized = normalize_msisdn($msisdn);
    if ($normalized === null) {
        return null;
    }
    $operatorId = sms_resolve_operator($normalized)['operator_id'];
    if ($operatorId === null || !isset($map[(int)$operatorId])) {
        return null;
    }
    $connector = gateway_compiled($map[(int)$operatorId]);
    if ($connector === null || !$connector['send_enabled']
        || ($connector['is_mock'] && !gateway_mock_enabled())
        || !gateway_supports_operator($connector, (int)$operatorId)) {
        return null;
    }
    return $connector;
}

/** The dedicated gateway id for a recipient (0 = none) — the pricing and preview side of the same rule. */
function operator_gateway_id_for_destination(string $msisdn): int {
    $connector = operator_gateway_for_destination($msisdn);
    return $connector === null ? 0 : (int)$connector['gateway_id'];
}

/**
 * Splits route groups (sms_pricing_route_groups_for_destinations()) so the recipients whose operator has a
 * usable dedicated gateway form groups of their own, tagged 'gateway_id'. Each keeps its route (price,
 * route_id); only the carrier changes. Groups with no such recipient are returned unchanged.
 *
 * @param list<array{route:?array,destinations:list<string>}> $groups
 * @return list<array{route:?array,destinations:list<string>,gateway_id?:int}>
 */
function operator_gateway_split_groups(array $groups): array {
    if (operator_gateway_map() === []) {
        return $groups;
    }
    $out = [];
    foreach ($groups as $group) {
        $rest = [];
        $dedicated = [];
        foreach ($group['destinations'] as $destination) {
            $gatewayId = operator_gateway_id_for_destination((string)$destination);
            if ($gatewayId > 0) {
                $dedicated[$gatewayId][] = $destination;
            } else {
                $rest[] = $destination;
            }
        }
        if ($rest !== []) {
            $out[] = ['route' => $group['route'], 'destinations' => $rest];
        }
        foreach ($dedicated as $gatewayId => $destinations) {
            $out[] = ['route' => $group['route'], 'destinations' => $destinations, 'gateway_id' => (int)$gatewayId];
        }
    }
    return $out;
}

/**
 * Every operator with its dedicated gateway (or none), for the panel.
 *
 * @return list<array{operator_id:int, code:string, name:string, gateway_id:?int}>
 */
function operator_gateway_rows(): array {
    try {
        return array_map(static fn(array $r): array => [
            'operator_id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'],
            'gateway_id' => $r['gateway_id'] !== null ? (int)$r['gateway_id'] : null,
        ], db()->query(
            "SELECT o.id, o.code, o.name, og.gateway_id
               FROM ellsms_sms_operators o
               LEFT JOIN ellsms_sms_operator_gateways og ON og.operator_id = o.id
              WHERE o.status = 'active'
              ORDER BY o.priority, o.id"
        )->fetchAll());
    } catch (Throwable) {
        return [];
    }
}

/** Whether the dedicated-gateway table exists (the migration is applied). */
function operator_gateways_available(): bool {
    try {
        db()->query('SELECT 1 FROM ellsms_sms_operator_gateways LIMIT 1');
        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Sets (gateway_id > 0) or clears (0) the dedicated gateway of one operator. The gateway must carry the
 * operator — or carry every operator (no assignment) — otherwise it would refuse the very recipients it is
 * meant for. Returns an error message, or null on success.
 */
function operator_gateway_set(int $operatorId, int $gatewayId): ?string {
    $db = db();
    if ($gatewayId <= 0) {
        $db->prepare('DELETE FROM ellsms_sms_operator_gateways WHERE operator_id = ?')->execute([$operatorId]);
        operator_gateway_cache_reset();
        return null;
    }
    $st = $db->prepare("SELECT status FROM ellsms_sms_gateways WHERE id = ?");
    $st->execute([$gatewayId]);
    $status = $st->fetchColumn();
    if ($status !== 'active') {
        return 'درگاه انتخاب‌شده فعال نیست.';
    }
    $st = $db->prepare("SELECT operator_id FROM ellsms_sms_gateway_operators WHERE gateway_id = ? AND status = 'active'");
    $st->execute([$gatewayId]);
    $carried = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($carried !== [] && !in_array($operatorId, $carried, true)) {
        return 'این درگاه این اپراتور را پشتیبانی نمی‌کند؛ ابتدا اپراتور را در زبانه‌ی «اپراتورها»ی درگاه اضافه کنید.';
    }
    $db->prepare(
        'INSERT INTO ellsms_sms_operator_gateways (operator_id, gateway_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE gateway_id = VALUES(gateway_id)'
    )->execute([$operatorId, $gatewayId]);
    operator_gateway_cache_reset();
    return null;
}
