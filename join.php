<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';

function join_text(int $status, string $line): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $line, "\n";
    exit;
}

function join_bind_address(): ?string
{
    $text = file_get_contents(GAMED_CONF);
    if ($text === false) {
        error_log('gamed.conf is unreadable');
        return null;
    }
    $bind = '';
    foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        if ($key === 'bind_address') {
            $bind = $value;
        }
    }
    if ($bind === '' || preg_match('/^[A-Za-z0-9._:-]+$/', $bind) !== 1) {
        error_log('gamed.conf bind_address is missing');
        return null;
    }
    return $bind;
}

function join_target(int $catalogId): string
{
    try {
        $stmt = db()->prepare('SELECT game_name FROM core.catalog WHERE id = ?');
        $stmt->bind_param('i', $catalogId);
        $stmt->execute();
        $game = $stmt->get_result()->fetch_assoc();
        if ($game && ident_ok((string) $game['game_name'])) {
            return (string) $game['game_name'];
        }
    } catch (Throwable $e) {
        error_log($e->getMessage());
    }
    return (string) $catalogId;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit;
}

$type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
$username = $_POST['username'] ?? null;
$password = $_POST['password'] ?? null;
$catalogRaw = $_POST['catalog_id'] ?? null;
$usernameOk = is_string($username) && preg_match('/^[A-Za-z0-9]{1,20}$/', $username) === 1;
$passwordOk = is_string($password) && $password !== '' && strlen($password) <= 20;
$catalogOk = is_string($catalogRaw) && preg_match('/^[1-9][0-9]{0,18}$/', $catalogRaw) === 1;
if ($type !== 'application/x-www-form-urlencoded' || !$usernameOk || !$passwordOk || !$catalogOk) {
    audit_denial(null, '-', '-', 'join', 'bad_request');
    join_text(400, 'bad request');
}
$catalogId = (int) $catalogRaw;
if ((string) $catalogId !== $catalogRaw) {
    audit_denial(null, '-', '-', 'join', 'bad_request');
    join_text(400, 'bad request');
}

$userId = null;
$gameName = null;
try {
    $db = db();
    $stmt = $db->prepare('SELECT id, password_hash FROM core.users WHERE username = ?');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $hash = $row['password_hash'] ?? DUMMY_HASH;
    $ok = password_verify($password, $hash) && $row;
    if (!$ok) {
        $target = join_target($catalogId);
        if (!$row) {
            audit_denial(null, $username, $target, 'join', 'unknown_user');
        } else {
            audit_denial((int) $row['id'], $username, $target, 'join', 'bad_password');
        }
        join_text(403, 'denied');
    }
    $userId = (int) $row['id'];

    $stmt = $db->prepare(
        'SELECT game_name, database_name, state, opcode, published_port FROM core.catalog WHERE id = ?'
    );
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    if (!$game) {
        audit_denial($userId, $username, (string) $catalogId, 'join', 'no_game');
        join_text(403, 'denied');
    }
    $gameName = (string) $game['game_name'];
    $named = ident_ok($gameName) ? $gameName : (string) $catalogId;

    $stmt = $db->prepare('SELECT 1 FROM core.membership WHERE user_id = ? AND catalog_id = ?');
    $stmt->bind_param('ii', $userId, $catalogId);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) {
        audit_denial($userId, $username, $named, 'join', 'not_a_member');
        join_text(403, 'denied');
    }

    $port = $game['published_port'] ?? null;
    $portN = $port === null ? 0 : (int) $port;
    $ready = $game['state'] === 'ready'
        && $game['opcode'] === null
        && $port !== null
        && $portN >= 1
        && $portN <= 65535;
    if (!$ready) {
        audit_denial($userId, $username, $named, 'join', 'not_ready');
        join_text(403, 'denied');
    }

    $database = (string) $game['database_name'];
    if (!database_name_ok($database) || !ident_ok($gameName)) {
        error_log('join catalog name refused');
        audit_denial($userId, $username, $named, 'join', 'error');
        join_text(500, 'The panel cannot reach the database.');
    }
    $bind = join_bind_address();
    if ($bind === null) {
        audit_denial($userId, $username, $named, 'join', 'error');
        join_text(500, 'The panel cannot reach the database.');
    }

    $raw = random_bytes(32);
    // The table stores SHA-256. The response line is bin2hex of the raw key.
    // One row per user_id. 600 seconds matches COMM_IDLE_SEC in the
    // communication daemon. A heartbeat refreshes the same window.
    // ON DUPLICATE KEY UPDATE needs SELECT on key_hash. This account's
    // column select omits that column, so a duplicate user_id is an update.
    $keySeconds = 600;
    $keyHash = hash('sha256', $raw, false);
    $table = forum_qual($database) . '.active_player';
    $insert = 'INSERT INTO ' . $table
        . ' (user_id, key_hash, expires_at, non_expiring)'
        . ' VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . $keySeconds . ' SECOND, 0)';
    $update = 'UPDATE ' . $table
        . ' SET key_hash = ?, expires_at = UTC_TIMESTAMP() + INTERVAL ' . $keySeconds . ' SECOND,'
        . ' non_expiring = 0, created_at = CURRENT_TIMESTAMP'
        . ' WHERE user_id = ?';
    $db->begin_transaction();
    try {
        try {
            $stmt = $db->prepare($insert);
            $stmt->bind_param('is', $userId, $keyHash);
            $stmt->execute();
        } catch (mysqli_sql_exception $e) {
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }
            $stmt = $db->prepare($update);
            $stmt->bind_param('si', $keyHash, $userId);
            $stmt->execute();
            if ($stmt->affected_rows < 1) {
                throw new RuntimeException('active player row was not updated');
            }
        }
        audit($userId, $username, $gameName, 'join', 'ok', client_ip());
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'key ', bin2hex($raw), "\n";
    echo 'host ', $bind, "\n";
    echo 'port ', $portN, "\n";
} catch (Throwable $e) {
    error_log($e->getMessage());
    if (!headers_sent()) {
        $actor = is_string($username) && username_ok($username) ? $username : '-';
        $target = '-';
        if (is_string($gameName) && ident_ok($gameName)) {
            $target = $gameName;
        } elseif (isset($catalogId)) {
            $target = (string) $catalogId;
        }
        audit_denial($userId, $actor, $target, 'join', 'error');
        join_text(500, 'The panel cannot reach the database.');
    }
}
