<?php
declare(strict_types=1);

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'app.php') {
    http_response_code(404);
    exit;
}

const HEARTBEAT_FRESH_SECONDS = 60;

$app_cluster = getenv('CLUSTER_NAME');
if (!is_string($app_cluster) || $app_cluster === '') {
    $app_cluster = 'gamed';
} elseif (preg_match('/^[A-Za-z0-9_-]+$/', $app_cluster) !== 1) {
    $app_cluster = '';
}
if ($app_cluster === '') {
    define('DB_CNF', '');
    define('GAMED_CONF', '');
} else {
    define('DB_CNF', '/etc/' . $app_cluster . '/gameweb.cnf');
    define('GAMED_CONF', '/etc/' . $app_cluster . '/' . $app_cluster . '.conf');
}
unset($app_cluster);
const DUMMY_HASH = '$2y$12$/BeF0qo3QRVxU1FmHToSyOXqX5gGNBB.VSsUjnFrzAJTnJb/KYlw2';

function app_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('claimant');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
    header('Vary: HX-Request');
}

function db(): mysqli
{
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }
    $ini = parse_ini_file(DB_CNF, true, INI_SCANNER_RAW);
    $client = is_array($ini) ? ($ini['client'] ?? null) : null;
    $user = is_array($client) ? (string) ($client['user'] ?? '') : '';
    $password = is_array($client) ? (string) ($client['password'] ?? '') : '';
    $host = is_array($client) ? (string) ($client['host'] ?? '') : '';
    $port = 3306;
    $socket = null;
    $ok = $user !== '' && $password !== '' && $host !== '';
    if ($ok && isset($client['port']) && $client['port'] !== '') {
        if (preg_match('/^[0-9]+$/', (string) $client['port']) !== 1) {
            $ok = false;
        } else {
            $port = (int) $client['port'];
            if ($port < 1 || $port > 65535) {
                $ok = false;
            }
        }
    }
    if ($ok && $host === 'localhost') {
        $socket = (string) ($client['socket'] ?? '');
        if ($socket === '') {
            $ok = false;
        }
    } elseif ($ok && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        $ok = false;
    }
    if (!$ok) {
        error_log('gameweb credential file is unreadable');
        http_response_code(500);
        exit('The panel cannot reach the database.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $mysqli = mysqli_init();
        $mysqli->real_connect($host, $user, $password, 'core', $port, $socket);
        $mysqli->set_charset('utf8mb4');
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        http_response_code(500);
        exit('The panel cannot reach the database.');
    }
    $db = $mysqli;
    return $db;
}

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_hx(): bool
{
    return isset($_SERVER['HTTP_HX_REQUEST']);
}

function hx_target(): string
{
    return $_SERVER['HTTP_HX_TARGET'] ?? '';
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    $sent = $_POST['csrf'] ?? '';
    if ($sent === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    $have = $_SESSION['csrf'] ?? '';
    return is_string($sent) && is_string($have) && $have !== '' && hash_equals($have, $sent);
}

function current_user(): ?array
{
    $id = $_SESSION['user_id'] ?? 0;
    if (!is_int($id) && !is_string($id)) {
        return null;
    }
    $id = (int) $id;
    if ($id < 1) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, username, application_admin FROM core.users WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        $_SESSION = [];
        return null;
    }
    return $row;
}

function require_user(): array
{
    $user = current_user();
    if ($user) {
        return $user;
    }
    if (is_hx()) {
        http_response_code(200);
        echo '<section class="card">' . login_form('Sign in again to continue.', '') . '</section>';
        exit;
    }
    header('Location: /enter.php', true, 303);
    exit;
}

function require_admin(): array
{
    $user = require_user();
    if ((int) $user['application_admin'] === 1) {
        return $user;
    }
    if (is_hx()) {
        http_response_code(403);
        echo '<h1>Admin</h1><p>The application admin role is required.</p>';
        exit;
    }
    header('Location: /home.php', true, 303);
    exit;
}

function flash(?string $message = null): string
{
    if ($message !== null) {
        $_SESSION['flash'] = $message;
        return '';
    }
    $text = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    return is_string($text) ? $text : '';
}

function role_name(array $user): string
{
    return (int) $user['application_admin'] === 1 ? 'Application admin' : 'Account';
}

function client_ip(): ?string
{
    $raw = $_SERVER['REMOTE_ADDR'] ?? null;
    if (!is_string($raw)) {
        return null;
    }
    $ip = filter_var($raw, FILTER_VALIDATE_IP);
    if (!is_string($ip)) {
        return null;
    }
    return $ip;
}

function audit(?int $userId, string $username, string $target, string $action, string $outcome = 'ok', ?string $ip = null): void
{
    $stmt = db()->prepare(
        'INSERT INTO core.operator_audit (actor_user_id, actor, target, action, outcome, ip) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('isssss', $userId, $username, $target, $action, $outcome, $ip);
    $stmt->execute();
}

function audit_denial(?int $userId, string $username, string $target, string $action, string $outcome): void
{
    try {
        audit($userId, $username, $target, $action, $outcome, client_ip());
    } catch (Throwable $e) {
        error_log($e->getMessage());
    }
}

function username_ok(string $username): bool
{
    return preg_match('/^[A-Za-z0-9]{1,20}$/', $username) === 1;
}

function password_pair_error(string $password, string $confirm): string
{
    if ($password === '' || strlen($password) > 20 || strlen($confirm) > 20) {
        return 'Use a password of at most 20 characters.';
    }
    if (!hash_equals($password, $confirm)) {
        return 'Enter the same password in both fields.';
    }
    return '';
}

function ident_ok(string $name): bool
{
    return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $name) === 1;
}

/* Blank is stored as NULL. value is null when the field is empty. */
function profile_name(string $value): array
{
    $value = trim($value);
    if ($value === '') {
        return ['ok' => true, 'value' => null];
    }
    if (!ident_ok($value)) {
        return ['ok' => false, 'value' => null];
    }
    return ['ok' => true, 'value' => $value];
}

function mysql_absent(mysqli_sql_exception $e): bool
{
    $code = (int) $e->getCode();
    return $code === 1049 || $code === 1146;
}

function database_name_ok(string $name): bool
{
    return ident_ok($name)
        && !in_array($name, ['core', 'mysql', 'information_schema', 'performance_schema', 'sys'], true);
}

function stamp(string $mysqlTime): string
{
    $when = strtotime($mysqlTime);
    if ($when === false) {
        return $mysqlTime;
    }
    return date('j M Y, H:i', $when);
}

function login_form(string $error, string $username): string
{
    $notice = $error === '' ? '' : '<p class="notice">' . h($error) . '</p>';
    return '<h2>Sign in</h2>'
        . '<p class="context">Use your panel account.</p>'
        . $notice
        . '<form method="post" action="/enter.php">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<div class="field"><label for="username">Username</label>'
        . '<input id="username" name="username" maxlength="20" autocomplete="username" value="' . h($username) . '" required></div>'
        . '<div class="field"><label for="password">Password</label>'
        . '<input id="password" name="password" type="password" maxlength="20" autocomplete="current-password" required></div>'
        . '<div class="choices"><button class="primary" type="submit">Sign in</button>'
        . '<a href="/signup.php">Sign up</a></div>'
        . '</form>';
}

function running_player_count(string $database): ?int
{
    if (!database_name_ok($database)) {
        return null;
    }
    try {
        $row = db()->query(
            'SELECT COUNT(id) AS players FROM `' . $database . '`.active_player'
        )->fetch_assoc();
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        return null;
    }
    if ($row === null || $row['players'] === null) {
        return null;
    }
    return (int) $row['players'];
}

function running_games_section(): string
{
    $games = [];
    $catalogError = '';
    try {
        $sql = 'SELECT c.game_name, c.database_name, h.address
                FROM catalog c
                JOIN hosts h ON h.host_id = c.host_id
                WHERE c.state = \'ready\'
                  AND c.game_heartbeat >= (UTC_TIMESTAMP() - INTERVAL ' . HEARTBEAT_FRESH_SECONDS . ' SECOND)
                  AND h.heartbeat >= (UTC_TIMESTAMP() - INTERVAL ' . HEARTBEAT_FRESH_SECONDS . ' SECOND)
                ORDER BY c.game_name';
        $result = db()->query($sql);
        while ($row = $result->fetch_assoc()) {
            $count = running_player_count((string) $row['database_name']);
            $row['players'] = $count === null ? '' : (string) $count;
            $games[] = $row;
        }
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        $catalogError = 'The catalog could not be read.';
    }
    $html = '<section class="card">';
    $html .= '<h2>Running games</h2>';
    $html .= '<p class="context">Ready games whose heartbeats are under a minute old.</p>';
    if ($catalogError !== '') {
        $html .= '<p>' . h($catalogError) . '</p>';
    } elseif ($games === []) {
        $html .= '<p>No games are running.</p>';
    } else {
        $html .= '<table><thead><tr><th>Host</th><th>Game</th><th>Players</th></tr></thead><tbody>';
        foreach ($games as $game) {
            $html .= '<tr><td>' . h((string) $game['address'])
                . '</td><td>' . h((string) $game['game_name'])
                . '</td><td>' . h((string) $game['players']) . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</section>';
    return $html;
}

function theme_boot(): string
{
    return '<script>(function(){var theme="light";try{theme=localStorage.getItem("theme")||"light";}catch(e){}'
        . 'if(theme!=="dark"){theme="light";}document.documentElement.setAttribute("data-theme",theme);})();</script>';
}

function theme_button(): string
{
    return '<button type="button" class="theme" id="theme">Dark</button>';
}

function page_scripts(bool $htmx): string
{
    $bind = '<script>(function(){var root=document.documentElement;var button=document.getElementById("theme");'
        . 'if(!button){return;}function label(theme){button.textContent=theme==="dark"?"Light":"Dark";}'
        . 'label(root.getAttribute("data-theme")||"light");button.addEventListener("click",function(){'
        . 'var next=root.getAttribute("data-theme")==="dark"?"light":"dark";root.setAttribute("data-theme",next);'
        . 'try{localStorage.setItem("theme",next);}catch(e){}label(next);});})();</script>';
    if (!$htmx) {
        return $bind;
    }
    return '<script src="/htmx.min.js"></script>'
        . '<script>document.body.addEventListener("htmx:configRequest",function(event){'
        . 'var meta=document.querySelector(\'meta[name="csrf-token"]\');'
        . 'if(meta){event.detail.headers["X-CSRF-Token"]=meta.getAttribute("content");}});</script>'
        . $bind;
}

function document_open(string $bodyClass, bool $csrfMeta, bool $floatingTheme = true): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    if ($csrfMeta) {
        echo '<meta name="csrf-token" content="' . h(csrf_token()) . '">';
    }
    echo '<title>Claimant</title>';
    echo theme_boot();
    echo '<link rel="stylesheet" href="/front.css"></head>';
    echo '<body class="' . h($bodyClass) . '">';
    if ($floatingTheme) {
        echo theme_button();
    }
}

function document_close(bool $htmx): void
{
    echo page_scripts($htmx);
    echo '</body></html>';
}

function manages_players(array $user): bool
{
    if ((int) $user['application_admin'] === 1) {
        return true;
    }
    $id = (int) $user['id'];
    $stmt = db()->prepare(
        'SELECT 1 FROM core.membership WHERE user_id = ? AND member_role = \'master\' LIMIT 1'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return (bool) $stmt->get_result()->fetch_row();
}

function layout_open(array $user, string $active): void
{
    $role = role_name($user);
    $players = $active === 'players' ? ' aria-current="page"' : '';
    $agents = $active === 'agents' ? ' aria-current="page"' : '';
    $teams = $active === 'teams' ? ' aria-current="page"' : '';
    $board = $active === 'board' ? ' aria-current="page"' : '';
    $messages = $active === 'messages' ? ' aria-current="page"' : '';
    $logs = $active === 'logs' ? ' aria-current="page"' : '';
    $admin = $active === 'admin' ? ' aria-current="page"' : '';
    document_open('app', true, false);
    echo '<div class="shell"><aside class="rail">';
    echo '<a class="wordmark" href="/home.php">Claimant</a>';
    echo '<p class="role">' . h($role) . '</p>';
    echo '<nav aria-label="Panel">';
    if (manages_players($user)) {
        echo '<a href="/players.php"' . $players . '>Players</a>';
        echo '<a href="/agents.php"' . $agents . '>Agents</a>';
        echo '<a href="/teams.php"' . $teams . '>Teams</a>';
    }
    echo '<a href="/board.php"' . $board . '>Message board</a>';
    echo '<a href="/messages.php"' . $messages . '>Private messages</a>';
    if ((int) $user['application_admin'] === 1) {
        echo '<a href="/logs.php"' . $logs . '>Logs</a>';
        echo '<a href="/admin.php"' . $admin . '>Admin</a>';
    }
    echo '</nav>';
    echo theme_button();
    echo '<form method="post" action="/logout.php">';
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
    echo '<button type="submit">Log out</button></form>';
    echo '</aside><div class="pane" id="pane">';
}

function layout_close(): void
{
    echo '</div></div>';
    document_close(true);
}
