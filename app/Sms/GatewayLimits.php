<?php
/**
 * «سرعت ارسال صف API» per gateway: how many requests the API send queue may have open to a gateway at
 * once, and how many recipients per second it may hand it. docs/api-async-send.fa.md.
 */

declare(strict_types=1);

/** Upper bound of one gateway's connections and of the whole worker pool (one PHP process each). */
const GATEWAY_LIMIT_MAX_CONNECTIONS = 200;
const GATEWAY_LIMIT_MAX_PER_SECOND = 10000;
/** A worker waits this long for a gateway's turn; after that it hands the job back and serves another. */
const GATEWAY_LIMIT_MAX_WAIT_SECONDS = 5;

/** Connections of a gateway without its own setting. */
function gateway_limits_default_connections(): int {
    $n = filter_var(env('API_DISPATCH_MAX_INFLIGHT', '8'), FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => GATEWAY_LIMIT_MAX_CONNECTIONS]]);
    if (!$n) throw new InvalidArgumentException('Invalid dispatch concurrency');
    return $n;
}

/** @return array<int,array{connections:?int,per_second:?int}>|null null until the migration is applied */
function gateway_limits_all(): ?array {
    try {
        $rows = db()->query("SELECT l.gateway_id,l.max_connections,l.messages_per_second FROM ellsms_sms_gateway_send_limits l
            JOIN ellsms_sms_gateways g ON g.id=l.gateway_id WHERE g.status='active'")->fetchAll();
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        return null;
    }
    $limits = [];
    foreach ($rows as $row) {
        $limits[(int)$row['gateway_id']] = [
            'connections' => $row['max_connections'] === null ? null : (int)$row['max_connections'],
            'per_second' => $row['messages_per_second'] === null ? null : (int)$row['messages_per_second'],
        ];
    }
    return $limits;
}

/** One gateway's own settings, archived or not, for its admin page. null until the migration is applied. */
function gateway_limits_of(int $gatewayId): ?array {
    try {
        $st = db()->prepare('SELECT max_connections AS connections,messages_per_second AS per_second
            FROM ellsms_sms_gateway_send_limits WHERE gateway_id=?');
        $st->execute([$gatewayId]);
        return $st->fetch() ?: ['connections' => null, 'per_second' => null];
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        return null;
    }
}

/** Workers needed so every gateway can reach its own number of connections. */
function gateway_limits_pool_size(array $limits): int {
    return min(GATEWAY_LIMIT_MAX_CONNECTIONS,
        gateway_limits_default_connections() + array_sum(array_column($limits, 'connections')));
}

/** Saves one gateway's limits; an empty field is the default. Never touches config_version. */
function gateway_limits_save(int $gatewayId, string $connections, string $perSecond, int $actorUserId): array {
    $values = [];
    foreach ([[$connections, GATEWAY_LIMIT_MAX_CONNECTIONS, 'اتصال هم‌زمان'],
              [$perSecond, GATEWAY_LIMIT_MAX_PER_SECOND, 'پیامک در ثانیه']] as [$raw, $max, $label]) {
        $raw = trim(from_persian_digits($raw));
        $n = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($raw !== '' && $n === false) {
            return ['ok' => false, 'error' => "«{$label}» باید عددی بین ۱ تا " . to_persian_digits((string)$max) . ' باشد یا خالی بماند.'];
        }
        $values[] = $raw === '' ? null : $n;
    }
    try {
        db()->prepare('INSERT INTO ellsms_sms_gateway_send_limits (gateway_id,max_connections,messages_per_second) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE max_connections=VALUES(max_connections),messages_per_second=VALUES(messages_per_second)')
            ->execute([$gatewayId, ...$values]);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        return ['ok' => false, 'error' => 'ابتدا مایگریشن 2027_01_05_gateway_send_limits.sql را اجرا کنید.'];
    }
    audit($actorUserId, 'gateway.send_limits', "gateway={$gatewayId} connections=" . ($values[0] ?? 'default')
        . ' per_second=' . ($values[1] ?? 'unlimited'));
    return ['ok' => true];
}

function gateway_limits_lock_name(int $gatewayId, int $slot): string {
    static $db = null;
    $db ??= substr(hash('sha256', (string)db()->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
    return "gw:{$db}:{$gatewayId}:{$slot}";
}

/**
 * Takes one connection of the gateway and waits for $recipients messages' turn. Returns the lock to give
 * to gateway_limits_release() ('' = this gateway needs none), or the seconds to come back after.
 */
function gateway_limits_acquire(int $gatewayId, int $recipients, array $limits, int $hint = 0): string|int {
    $limit = $limits[$gatewayId] ?? ['connections' => null, 'per_second' => null];
    $lock = '';
    // With no gateway set, the pool itself is no larger than one gateway's default.
    if (array_filter(array_column($limits, 'connections'))) {
        $max = $limit['connections'] ?? gateway_limits_default_connections();
        $st = db()->prepare('SELECT GET_LOCK(?,0)');
        $until = microtime(true) + 1;
        do {
            for ($i = 0; $i < $max && $lock === ''; ++$i) {
                $name = gateway_limits_lock_name($gatewayId, ($hint + $i) % $max);
                $st->execute([$name]);
                if ((int)$st->fetchColumn() === 1) $lock = $name;
                $st->closeCursor();
            }
            if ($lock !== '') break;
            usleep(50000);
        } while (microtime(true) < $until);
        if ($lock === '') return 1;
    }
    if ($limit['per_second'] === null) return $lock;
    $wait = db_transaction(static function (PDO $db) use ($gatewayId, $recipients, $limit): int {
        $st = $db->prepare('SELECT GREATEST(0,TIMESTAMPDIFF(MICROSECOND,UTC_TIMESTAMP(6),next_at))
            FROM ellsms_sms_gateway_send_limits WHERE gateway_id=? FOR UPDATE');
        $st->execute([$gatewayId]);
        $wait = (int)$st->fetchColumn();
        if ($wait <= GATEWAY_LIMIT_MAX_WAIT_SECONDS * 1000000) {
            $db->prepare('UPDATE ellsms_sms_gateway_send_limits
                SET next_at=GREATEST(next_at,UTC_TIMESTAMP(6))+INTERVAL ? MICROSECOND WHERE gateway_id=?')
               ->execute([(int)ceil($recipients * 1000000 / $limit['per_second']), $gatewayId]);
        }
        return $wait;
    });
    if ($wait > GATEWAY_LIMIT_MAX_WAIT_SECONDS * 1000000) {
        gateway_limits_release($lock);
        return (int)ceil($wait / 1000000);
    }
    if ($wait > 0) usleep($wait);
    return $lock;
}

function gateway_limits_release(string $lock): void {
    if ($lock === '') return;
    $st = db()->prepare('SELECT RELEASE_LOCK(?)');
    $st->execute([$lock]);
    $st->closeCursor();
}
