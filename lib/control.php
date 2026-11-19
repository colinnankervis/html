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
    $text = file_get_contents(GAMED_CONF);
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

const CONTROL_READ_CONFIG = 14;
const CONTROL_CONF_MAX = 65536;

function control_read_exact($socket, int $need): ?string
{
    $buf = '';
    while (strlen($buf) < $need) {
        $chunk = fread($socket, $need - strlen($buf));
        if (!is_string($chunk) || $chunk === '') {
            return null;
        }
        $buf .= $chunk;
    }
    return $buf;
}

/* One read of the game config from the master at $host:$port.
 * catalog.host_id names that master. Null when the file is not
 * returned. This does not set opcode. */
function control_read_config(int $catalogId, string $host, int $port, int $actor): ?string
{
    $key = control_key();
    if ($key === null || $actor < 1 || $catalogId < 1 || $port < 1 || $port > 65535
        || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return null;
    }
    $payload = control_le64($catalogId)
        . control_le16(0)
        . control_le16(0)
        . control_le16(0)
        . control_le16(0)
        . control_pad32('')
        . control_pad32('')
        . control_pad32('')
        . control_pad32('')
        . $key
        . control_le64($actor);
    if (strlen($payload) !== CONTROL_PAYLOAD_BYTES) {
        return null;
    }
    $frame = control_le32(CONTROL_MAGIC)
        . control_le16(CONTROL_VERSION)
        . control_le16(CONTROL_READ_CONFIG)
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
        return null;
    }
    stream_set_timeout($socket, 2);
    $bytes = $frame . $payload;
    $sent = fwrite($socket, $bytes);
    if ($sent !== strlen($bytes)) {
        fclose($socket);
        return null;
    }
    $header = control_read_exact($socket, 16);
    if ($header === null) {
        fclose($socket);
        return null;
    }
    $fields = unpack('Vmagic/vversion/vtype/Vnbytes/Vreserved', $header);
    if ($fields === false || $fields['magic'] !== CONTROL_MAGIC
        || $fields['version'] !== CONTROL_VERSION
        || $fields['type'] !== 0
        || $fields['reserved'] !== 0
        || $fields['nbytes'] > CONTROL_CONF_MAX) {
        fclose($socket);
        return null;
    }
    $body = '';
    if ($fields['nbytes'] > 0) {
        $got = control_read_exact($socket, $fields['nbytes']);
        if ($got === null) {
            fclose($socket);
            return null;
        }
        $body = $got;
    }
    fclose($socket);
    return $body;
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
        'start-agent' => 10,
        'stop-agent' => 11,
        'restart-agent' => 12,
        'reload-teams' => 13,
        default => 0,
    };
}

function control_agent_opcode(string $name): bool
{
    return in_array($name, [
        'create-agent',
        'delete-agent',
        'create-family',
        'delete-family',
        'start-agent',
        'stop-agent',
        'restart-agent',
    ], true);
}

function control_column(string $opcode): string
{
    return control_agent_opcode($opcode) ? 'agent_opcode' : 'opcode';
}

/* flag is core_daemons_supervise or agent_supervise. A host is listed
 * while its heartbeat is newer than one minute. */
function control_hosts(string $flag): array
{
    if ($flag !== 'core_daemons_supervise' && $flag !== 'agent_supervise') {
        return [];
    }
    $sql = 'SELECT host_id, display_name, address, control_port FROM core.hosts '
        . 'WHERE ' . $flag . ' = 1 AND heartbeat IS NOT NULL '
        . 'AND heartbeat > UTC_TIMESTAMP() - INTERVAL 1 MINUTE '
        . 'ORDER BY display_name';
    return db()->query($sql)->fetch_all(MYSQLI_ASSOC);
}

function control_host_row(string $hostId): ?array
{
    if (!ident_ok($hostId)) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT host_id, display_name, address, control_port FROM core.hosts WHERE host_id = ?'
    );
    $stmt->bind_param('s', $hostId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function control_host_select(array $hosts, string $id, string $selected = '', string $form = ''): string
{
    $formAttr = $form !== '' ? ' form="' . h($form) . '"' : '';
    $html = '<div class="field"><label for="' . h($id) . '">Host</label>';
    $html .= '<select id="' . h($id) . '" name="host_id"' . $formAttr . ' required>';
    $html .= '<option value="">Choose a host</option>';
    foreach ($hosts as $host) {
        $value = (string) $host['host_id'];
        $mark = $selected !== '' && $selected === $value ? ' selected' : '';
        $html .= '<option value="' . h($value) . '"' . $mark . '>' . h((string) $host['display_name']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

/* One frame, then the socket closes. The wait is control_poll.
 * $host and $port are that master's registered address and control port.
 * Pair create sends $frameHostId. Agent opcodes send it too. Pair start,
 * stop, restart, and delete send that length as 0. */
function control_send(
    int $catalogId,
    string $opcode,
    array $names,
    string $host,
    int $port,
    string $frameHostId = ''
): ?string {
    $type = control_opcode($opcode);
    $key = control_key();
    $user = current_user();
    $actor = $user ? (int) $user['id'] : 0;
    if ($type === 0 || $key === null || $actor < 1 || $port < 1 || $port > 65535
        || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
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
        $hostId = $frameHostId;
        if ($hostId === '') {
            return 'Choose the master that supervises the game.';
        }
    } elseif ($opcode === 'create-agent' || $opcode === 'delete-agent') {
        $config = (string) ($names['agent_name'] ?? '');
        $hostId = $frameHostId;
    } elseif ($opcode === 'create-family' || $opcode === 'delete-family') {
        $config = (string) ($names['family_name'] ?? '');
        $hostId = $frameHostId;
    } elseif (control_agent_opcode($opcode)) {
        $hostId = $frameHostId;
    }
    if (control_agent_opcode($opcode) && $hostId === '') {
        return 'Choose the master that supervises agents.';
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

function control_agent_outcome(array $row): array
{
    $state = (string) ($row['agent_state'] ?? '');
    if ($state === 'ready') {
        return ['error' => '', 'notice' => 'The plane host is ready.'];
    }
    if ($state === 'stopped') {
        return ['error' => '', 'notice' => 'The plane host is stopped.'];
    }
    if ($state === 'failed') {
        return ['error' => 'The master marked the plane host failed.', 'notice' => ''];
    }
    return ['error' => '', 'notice' => 'The master finished the request.'];
}

function control_poll(int $catalogId, int $seconds, string $column, string $opcode = ''): array
{
    if ($column !== 'opcode' && $column !== 'agent_opcode') {
        return ['error' => 'The control message could not be built. The catalog row was left unchanged.', 'notice' => ''];
    }
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $stmt = db()->prepare(
            'SELECT state, opcode, agent_state, agent_opcode, published_port FROM core.catalog WHERE id = ?'
        );
        $stmt->bind_param('i', $catalogId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            if ($opcode === 'delete') {
                return ['error' => '', 'notice' => 'The game was deleted.'];
            }
            return ['error' => 'That game is no longer in the catalog.', 'notice' => ''];
        }
        if ($row[$column] === null) {
            if ($column === 'agent_opcode') {
                return control_agent_outcome($row);
            }
            return control_outcome($row);
        }
        usleep(200000);
    }
    return [
        'error' => 'The master did not finish in time. The catalog row was left unchanged.',
        'notice' => '',
    ];
}

function control_finish(
    int $catalogId,
    string $opcode,
    array $names,
    string $host,
    int $port,
    string $frameHostId = ''
): array {
    $sendError = control_send($catalogId, $opcode, $names, $host, $port, $frameHostId);
    if ($sendError !== null) {
        return ['error' => $sendError, 'notice' => ''];
    }
    $seconds = ($opcode === 'create' || $opcode === 'delete') ? 60 : 30;
    set_time_limit($seconds + 15);
    $resume = session_status() === PHP_SESSION_ACTIVE;
    if ($resume) {
        session_write_close();
    }
    $result = control_poll($catalogId, $seconds, control_column($opcode), $opcode);
    if ($resume && session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    return $result;
}
