<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';

function games_text(int $status, string $line): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $line, "\n";
    exit;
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
$usernameOk = is_string($username) && preg_match('/^[A-Za-z0-9]{1,20}$/', $username) === 1;
$passwordOk = is_string($password) && $password !== '' && strlen($password) <= 20;
if ($type !== 'application/x-www-form-urlencoded' || !$usernameOk || !$passwordOk) {
    audit_denial(null, '-', '-', 'games', 'bad_request');
    games_text(400, 'bad request');
}

$userId = null;
try {
    $db = db();
    $stmt = $db->prepare('SELECT id, password_hash FROM core.users WHERE username = ?');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $hash = $row['password_hash'] ?? DUMMY_HASH;
    $ok = password_verify($password, $hash) && $row;
    if (!$ok) {
        if (!$row) {
            audit_denial(null, $username, $username, 'games', 'unknown_user');
        } else {
            audit_denial((int) $row['id'], $username, $username, 'games', 'bad_password');
        }
        games_text(403, 'denied');
    }
    $userId = (int) $row['id'];
    $fresh = (int) HEARTBEAT_FRESH_SECONDS;

    $sql = 'SELECT c.id, c.game_name
            FROM core.catalog c
            JOIN core.membership m ON m.catalog_id = c.id AND m.user_id = ?
            JOIN core.hosts h ON h.host_id = c.host_id
            WHERE m.member_role IN (\'member\', \'master\')
              AND c.state = \'ready\'
              AND c.opcode IS NULL
              AND c.published_port BETWEEN 1 AND 65535
              AND c.game_heartbeat >= (UTC_TIMESTAMP() - INTERVAL ' . $fresh . ' SECOND)
              AND h.heartbeat >= (UTC_TIMESTAMP() - INTERVAL ' . $fresh . ' SECOND)
            ORDER BY c.id';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $lines = [];
    while ($game = $result->fetch_assoc()) {
        $id = (string) $game['id'];
        $name = (string) $game['game_name'];
        if (preg_match('/^[1-9][0-9]*$/', $id) !== 1 || !ident_ok($name)) {
            error_log('games list row refused');
            audit_denial($userId, $username, $username, 'games', 'error');
            games_text(500, 'The panel cannot reach the database.');
        }
        $lines[] = 'id ' . $id . ' name ' . $name;
    }

    try {
        audit($userId, $username, '', 'games', 'ok', client_ip());
    } catch (Throwable $e) {
        error_log($e->getMessage());
    }

    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    if ($lines !== []) {
        echo implode("\n", $lines), "\n";
    }
} catch (Throwable $e) {
    error_log($e->getMessage());
    if (!headers_sent()) {
        $actor = is_string($username) && username_ok($username) ? $username : '-';
        audit_denial($userId, $actor, $actor, 'games', 'error');
        games_text(500, 'The panel cannot reach the database.');
    }
}
