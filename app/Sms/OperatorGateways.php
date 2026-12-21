<?php
/**
 * A dedicated sending gateway per operator, for every line or for one line — docs/operator-gateways.md.
 *
 * ellsms_sms_operator_gateways (migrations 2026_12_21_smpp_rx_port_operator_gateways.sql and
 * 2026_12_23_operator_gateways_per_line.sql) holds rows (sender, operator_id) => gateway_id. sender '' means
 * every line; a line number means only messages sent from that line. For one recipient the order is:
 *
 *   the sending line's own row for the recipient's operator → the every-line row → (no dedicated gateway:
 *   the line pin, then the route, as before)
 *
 * Example: line 98500040957831 sends Irancell recipients through smpp_armaghan_mtn and Rightel recipients
 * through smpp_armaghan_rightel; its Hamrah-e Avval recipients, and every other line, are untouched.
 *
 * A dedicated gateway is only used while it CAN send: active, sending on, not a disabled mock, it carries
 * the operator, and — for SMPP — its password is stored. Otherwise the next step applies, so a half-
 * configured dedicated gateway never holds up traffic.
 *
 * The map is loaded in ONE query and cached for gateway_version_check_seconds(), like the number pins; an
 * empty table costs nothing on the send path.
 */

/** Line numbers longer than this are not lines (the column is VARCHAR(32)). */
const OPERATOR_GATEWAY_SENDER_MAX = 32;

/**
 * sender => (operator_id => gateway_id) of every dedicated choice whose gateway is active, sending and
 * (SMPP) has a password. sender '' = every line. Cached; reset by gateway_cache_reset().
 *
 * @return array<string, array<int,int>>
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
        $senderCol = operator_gateways_per_line() ? 'og.sender' : "''";
        $rows = db()->query(
            "SELECT {$senderCol} AS sender, og.operator_id, og.gateway_id
               FROM ellsms_sms_operator_gateways og
               JOIN ellsms_sms_gateways g ON g.id = og.gateway_id AND g.status = 'active' AND g.send_enabled = 1
              WHERE g.protocol <> 'smpp'
                 OR EXISTS (SELECT 1 FROM ellsms_sms_gateway_secrets s WHERE s.gateway_id = g.id AND s.secret_key = 'smpp_password')"
        )->fetchAll();
        foreach ($rows as $row) {
            $map[(string)$row['sender']][(int)$row['operator_id']] = (int)$row['gateway_id'];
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
    $GLOBALS['__operator_gateway_per_line'] = null;
}

/** Whether 2026_12_23_operator_gateways_per_line.sql is applied (the sender column exists). */
function operator_gateways_per_line(): bool {
    $cached = $GLOBALS['__operator_gateway_per_line'] ?? null;
    if (is_bool($cached)) {
        return $cached;
    }
    try {
        db()->query('SELECT sender FROM ellsms_sms_operator_gateways LIMIT 1');
        $ok = true;
    } catch (Throwable) {
        $ok = false;
    }
    return $GLOBALS['__operator_gateway_per_line'] = $ok;
}

/**
 * The forms a line may be written in, most specific first: as given, and with/without a leading 98 — so a
 * row for 98500040957831 also matches a send from 500040957831 and the other way round.
 *
 * @return list<string>
 */
function operator_gateway_sender_keys(string $sender): array {
    $sender = (string)(normalize_originator($sender) ?? '');
    if ($sender === '') {
        return [];
    }
    $keys = [$sender];
    if (str_starts_with($sender, '98') && strlen($sender) > 4) {
        $keys[] = substr($sender, 2);
    } else {
        $keys[] = '98' . $sender;
    }
    return $keys;
}

/**
 * Whether any dedicated choice can apply to a send from $sender: an every-line row, or a row for this line.
 * False for every other line, so their sends skip the per-recipient operator check entirely (no cost).
 */
function operator_gateway_applies_to_sender(string $sender): bool {
    $map = operator_gateway_map();
    if ($map === []) {
        return false;
    }
    if (isset($map[''])) {
        return true;
    }
    foreach (operator_gateway_sender_keys($sender) as $key) {
        if (isset($map[$key])) return true;
    }
    return false;
}

/**
 * The compiled dedicated gateway for a recipient of a send from $sender, or null when there is none that
 * can send now. $msisdn may be in any accepted format; $sender '' looks at the every-line choices only.
 */
function operator_gateway_for_destination(string $msisdn, string $sender = ''): ?array {
    if (!operator_gateway_applies_to_sender($sender)) {
        return null;
    }
    $map = operator_gateway_map();
    $normalized = normalize_msisdn($msisdn);
    if ($normalized === null) {
        return null;
    }
    $operatorId = sms_resolve_operator($normalized)['operator_id'];
    if ($operatorId === null) {
        return null;
    }
    $operatorId = (int)$operatorId;
    foreach ([...operator_gateway_sender_keys($sender), ''] as $key) {
        if (!isset($map[$key][$operatorId])) {
            continue;
        }
        $connector = gateway_compiled($map[$key][$operatorId]);
        if ($connector !== null && $connector['send_enabled']
            && !($connector['is_mock'] && !gateway_mock_enabled())
            && gateway_supports_operator($connector, $operatorId)) {
            return $connector;
        }
    }
    return null;
}

/** The dedicated gateway id for a recipient (0 = none) — the pricing and preview side of the same rule. */
function operator_gateway_id_for_destination(string $msisdn, string $sender = ''): int {
    $connector = operator_gateway_for_destination($msisdn, $sender);
    return $connector === null ? 0 : (int)$connector['gateway_id'];
}

/**
 * Splits route groups (sms_pricing_route_groups_for_destinations()) of a send from $sender so the
 * recipients whose operator has a usable dedicated gateway form groups of their own, tagged 'gateway_id'.
 * Each keeps its route (price, route_id); only the carrier changes. Groups with no such recipient are
 * returned unchanged.
 *
 * @param list<array{route:?array,destinations:list<string>}> $groups
 * @return list<array{route:?array,destinations:list<string>,gateway_id?:int}>
 */
function operator_gateway_split_groups(array $groups, string $sender = ''): array {
    if (!operator_gateway_applies_to_sender($sender)) {
        return $groups;
    }
    $out = [];
    foreach ($groups as $group) {
        $rest = [];
        $dedicated = [];
        foreach ($group['destinations'] as $destination) {
            $gatewayId = operator_gateway_id_for_destination((string)$destination, $sender);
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
 * Every active operator with its every-line dedicated gateway (or none), for the panel.
 *
 * @return list<array{operator_id:int, code:string, name:string, gateway_id:?int}>
 */
function operator_gateway_rows(): array {
    try {
        $on = operator_gateways_per_line() ? "og.operator_id = o.id AND og.sender = ''" : 'og.operator_id = o.id';
        return array_map(static fn(array $r): array => [
            'operator_id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name'],
            'gateway_id' => $r['gateway_id'] !== null ? (int)$r['gateway_id'] : null,
        ], db()->query(
            "SELECT o.id, o.code, o.name, og.gateway_id
               FROM ellsms_sms_operators o
               LEFT JOIN ellsms_sms_operator_gateways og ON {$on}
              WHERE o.status = 'active'
              ORDER BY o.priority, o.id"
        )->fetchAll());
    } catch (Throwable) {
        return [];
    }
}

/**
 * The choices made for single lines, for the panel.
 *
 * @return list<array{sender:string, operator_id:int, operator_name:string, gateway_id:int, gateway_name:string, gateway_code:string}>
 */
function operator_gateway_line_rows(): array {
    if (!operator_gateways_per_line()) {
        return [];
    }
    try {
        return array_map(static fn(array $r): array => [
            'sender' => (string)$r['sender'], 'operator_id' => (int)$r['operator_id'], 'operator_name' => (string)$r['operator_name'],
            'gateway_id' => (int)$r['gateway_id'], 'gateway_name' => (string)$r['gateway_name'], 'gateway_code' => (string)$r['gateway_code'],
        ], db()->query(
            "SELECT og.sender, og.operator_id, o.name AS operator_name, og.gateway_id, g.name AS gateway_name, g.code AS gateway_code
               FROM ellsms_sms_operator_gateways og
               JOIN ellsms_sms_operators o ON o.id = og.operator_id
               JOIN ellsms_sms_gateways g ON g.id = og.gateway_id
              WHERE og.sender <> ''
              ORDER BY og.sender, o.priority, o.id"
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
 * Sets (gateway_id > 0) or clears (0) the dedicated gateway of one operator, for every line ($sender '')
 * or for one line. The gateway must carry the operator — or carry every operator (no assignment) —
 * otherwise it would refuse the very recipients it is meant for. Returns an error message, or null.
 */
function operator_gateway_set(int $operatorId, int $gatewayId, string $sender = ''): ?string {
    $db = db();
    if ($sender !== '') {
        $sender = (string)(normalize_originator($sender) ?? '');
        if ($sender === '' || strlen($sender) > OPERATOR_GATEWAY_SENDER_MAX) {
            return 'شماره‌ی خط معتبر نیست.';
        }
        if (!operator_gateways_per_line()) {
            return 'برای تنظیم درگاه هر خط، مایگریشن 2026_12_23_operator_gateways_per_line.sql باید اجرا شده باشد.';
        }
    }
    $where = operator_gateways_per_line() ? 'operator_id = ? AND sender = ?' : 'operator_id = ?';
    $whereArgs = operator_gateways_per_line() ? [$operatorId, $sender] : [$operatorId];
    if ($gatewayId <= 0) {
        $db->prepare("DELETE FROM ellsms_sms_operator_gateways WHERE {$where}")->execute($whereArgs);
        operator_gateway_cache_reset();
        return null;
    }
    $st = $db->prepare('SELECT status FROM ellsms_sms_gateways WHERE id = ?');
    $st->execute([$gatewayId]);
    if ($st->fetchColumn() !== 'active') {
        return 'درگاه انتخاب‌شده فعال نیست.';
    }
    $st = $db->prepare("SELECT operator_id FROM ellsms_sms_gateway_operators WHERE gateway_id = ? AND status = 'active'");
    $st->execute([$gatewayId]);
    $carried = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($carried !== [] && !in_array($operatorId, $carried, true)) {
        return 'این درگاه این اپراتور را پشتیبانی نمی‌کند؛ ابتدا اپراتور را در زبانه‌ی «اپراتورها»ی درگاه اضافه کنید.';
    }
    if (operator_gateways_per_line()) {
        $db->prepare(
            'INSERT INTO ellsms_sms_operator_gateways (sender, operator_id, gateway_id) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE gateway_id = VALUES(gateway_id)'
        )->execute([$sender, $operatorId, $gatewayId]);
    } else {
        $db->prepare(
            'INSERT INTO ellsms_sms_operator_gateways (operator_id, gateway_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE gateway_id = VALUES(gateway_id)'
        )->execute([$operatorId, $gatewayId]);
    }
    operator_gateway_cache_reset();
    return null;
}

/**
 * The one-line choices of a line, whichever way it is written (with or without 98): operator_id => gateway_id.
 * For the numbers page. The most specific spelling wins, as on the send path.
 *
 * @return array<int,int>
 */
function operator_gateway_choices_for_line(string $line): array {
    $keys = operator_gateway_sender_keys($line);
    if ($keys === [] || !operator_gateways_per_line()) {
        return [];
    }
    $out = [];
    try {
        $st = db()->prepare('SELECT sender, operator_id, gateway_id FROM ellsms_sms_operator_gateways WHERE sender IN (?, ?)');
        $st->execute([$keys[0], $keys[1]]);
        $rows = $st->fetchAll();
    } catch (Throwable) {
        return [];
    }
    foreach (array_reverse($keys) as $key) { // the exact spelling last, so it wins
        foreach ($rows as $r) {
            if ((string)$r['sender'] === $key) $out[(int)$r['operator_id']] = (int)$r['gateway_id'];
        }
    }
    return $out;
}

/**
 * Sets (gateway_id > 0) or clears (0) one operator's gateway for one line, from the numbers page. A row the
 * line already has under its other spelling (98… / without 98) is replaced, so the line never has two.
 * Returns an error message, or null.
 */
function operator_gateway_set_for_line(string $line, int $operatorId, int $gatewayId): ?string {
    $keys = operator_gateway_sender_keys($line);
    if ($keys === []) {
        return 'شماره‌ی خط معتبر نیست.';
    }
    if ($gatewayId > 0) {
        $error = operator_gateway_set($operatorId, $gatewayId, $keys[0]);
        if ($error !== null) return $error;
    } else {
        operator_gateway_set($operatorId, 0, $keys[0]);
    }
    operator_gateway_set($operatorId, 0, $keys[1]);
    return null;
}
