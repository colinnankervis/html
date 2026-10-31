<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

const CONTROL_MAGIC = 0x314c5443;
const CONTROL_VERSION = 1;
const CONTROL_NAME_MAX = 32;
const CONTROL_KEY_BYTES = 32;
const CONTROL_PAYLOAD_BYTES = 184;

function control_le16(int $n): string
{
    return chr($n & 0xff) . chr(($n >> 8) & 0xff);
}

function control_le32(int $n): string
{
    return control_le16($n) . control_le16($n >> 16);
}

function control_le64(int $n): string
{
    $out = '';
    for ($i = 0; $i < 8; $i++) {
        $out .= chr($n & 0xff);
        $n >>= 8;
    }
    return $out;
}

function control_pad32(string $value): string
{
    if (strlen($value) > CONTROL_NAME_MAX) {
        $value = substr($value, 0, CONTROL_NAME_MAX);
    }
    return $value . str_repeat("\0", CONTROL_NAME_MAX - strlen($value));
}

function control_topology(): array
{
    $text = file_get_contents(MASTER_CONF);
    if ($text === false) {
        return [];
    }
    $out = [];
    foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $out[$key] = $value;
    }
    return $out;
}

function control_key(): ?string
{
    $ini = parse_ini_file(DB_CNF, true, INI_SCANNER_RAW);
    if ($ini === false || !isset($ini['control']['key']) || !is_string($ini['control']['key'])) {
        return null;
    }
    $raw = hex2bin($ini['control']['key']);
    if ($raw === false || strlen($raw) !== CONTROL_KEY_BYTES) {
        return null;
    }
    return $raw;
}

function control_opcode(string $name): int
{
    return match ($name) {
        'create' => 1,
        'start' => 2,
        'stop' => 3,
        'restart' => 4,
        'delete' => 5,
        'create-agent' => 6,
        'delete-agent' => 7,
        'create-family' => 8,
        'delete-family' => 9,
        default => 0,
    };
}

/* One frame, then the socket closes. The wait is control_poll. */
function control_send(int $catalogId, string $opcode, array $names): ?string
{
    $type = control_opcode($opcode);
    $topology = control_topology();
    $key = control_key();
    $user = current_user();
    $actor = $user ? (int) $user['id'] : 0;
    $host = $topology['bind_address'] ?? '';
    $port = (int) ($topology['control_port'] ?? 0);
    if ($type === 0 || $key === null || $actor < 1 || $host === '' || $port < 1) {
        return 'The control channel is not configured. The catalog row was left unchanged.';
    }
    $game = '';
    $database = '';
    $config = '';
    $hostId = '';
    if ($opcode === 'create') {
        $game = (string) ($names['game_name'] ?? '');
        $database = (string) ($names['database_name'] ?? '');
        $config = (string) ($names['config_name'] ?? '');
        $hostId = (string) ($topology['host_id'] ?? '');
    } elseif ($opcode === 'create-agent' || $opcode === 'delete-agent') {
        $config = (string) ($names['agent_name'] ?? '');
    } elseif ($opcode === 'create-family' || $opcode === 'delete-family') {
        $config = (string) ($names['family_name'] ?? '');
    }
    $payload = control_le64($catalogId)
        . control_le16(strlen($game))
        . control_le16(strlen($database))
        . control_le16(strlen($config))
        . control_le16(strlen($hostId))
        . control_pad32($game)
        . control_pad32($database)
        . control_pad32($config)
        . control_pad32($hostId)
        . $key
        . control_le64($actor);
    if (strlen($payload) !== CONTROL_PAYLOAD_BYTES) {
        return 'The control message could not be built. The catalog row was left unchanged.';
    }
    $frame = control_le32(CONTROL_MAGIC)
        . control_le16(CONTROL_VERSION)
        . control_le16($type)
        . control_le32(CONTROL_PAYLOAD_BYTES)
        . control_le32(0);
    $errno = 0;
    $errstr = '';
    $socket = stream_socket_client(
        'tcp://' . $host . ':' . $port,
        $errno,
        $errstr,
        2,
        STREAM_CLIENT_CONNECT
    );
    if ($socket === false) {
        return 'The master did not accept the control message. The catalog row was left unchanged.';
    }
    stream_set_timeout($socket, 5);
    $bytes = $frame . $payload;
    $sent = fwrite($socket, $bytes);
    fclose($socket);
    if ($sent !== strlen($bytes)) {
        return 'The master did not accept the control message. The catalog row was left unchanged.';
    }
    return null;
}

function control_outcome(array $row): array
{
    $state = (string) ($row['state'] ?? '');
    $port = $row['published_port'];
    if ($state === 'ready') {
        if ($port === null || $port === '') {
            return ['error' => '', 'notice' => 'Game is ready.'];
        }
        return ['error' => '', 'notice' => 'Game is ready on port ' . $port . '.'];
    }
    if ($state === 'stopped') {
        return ['error' => '', 'notice' => 'Game is stopped.'];
    }
    if ($state === 'destroy-requested') {
        return ['error' => '', 'notice' => 'Teardown is recorded. The database is still there.'];
    }
    if ($state === 'failed') {
        return ['error' => 'The master marked the game failed.', 'notice' => ''];
    }
    return ['error' => '', 'notice' => 'The master finished the row.'];
}

function control_poll(int $catalogId, int $seconds): array
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $stmt = db()->prepare(
            'SELECT state, opcode, published_port FROM core.catalog WHERE id = ?'
        );
        $stmt->bind_param('i', $catalogId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return ['error' => 'That game is no longer in the catalog.', 'notice' => ''];
        }
        if ($row['opcode'] === null) {
            return control_outcome($row);
        }
        usleep(200000);
    }
    return [
        'error' => 'The master did not finish in time. The catalog row was left unchanged.',
        'notice' => '',
    ];
}

function control_finish(int $catalogId, string $opcode, array $names): array
{
    $sendError = control_send($catalogId, $opcode, $names);
    if ($sendError !== null) {
        return ['error' => $sendError, 'notice' => ''];
    }
    $seconds = ($opcode === 'create' || $opcode === 'delete') ? 60 : 30;
    set_time_limit($seconds + 15);
    $resume = session_status() === PHP_SESSION_ACTIVE;
    if ($resume) {
        session_write_close();
    }
    $result = control_poll($catalogId, $seconds);
    if ($resume && session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    return $result;
}
