<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/control.php';

app_session();
$me = require_admin();
$uid = (int) $me['id'];

$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_ok()) {
        http_response_code(403);
        $error = 'The form expired. Try again.';
    } else {
        $result = admin_act($me, $action);
        $error = $result['error'];
        $notice = $result['notice'];
    }
    if ($error === '' && $notice !== '' && !is_hx()) {
        flash($notice);
        header('Location: /admin.php', true, 303);
        exit;
    }
}

if ($notice === '') {
    $notice = flash();
}

$users = db()->query(
    'SELECT u.id, u.username, u.application_admin,
            GROUP_CONCAT(c.game_name ORDER BY c.game_name SEPARATOR \', \') AS games
     FROM core.users u
     LEFT JOIN core.membership m ON m.user_id = u.id AND m.member_role = \'master\'
     LEFT JOIN core.catalog c ON c.id = m.catalog_id
     GROUP BY u.id, u.username, u.application_admin
     ORDER BY u.username'
)->fetch_all(MYSQLI_ASSOC);

$games = db()->query(
    'SELECT id, game_name, database_name, config_name, host_id, state, opcode, published_port,
            agent_host_id, agent_state, agent_opcode
     FROM core.catalog
     ORDER BY game_name'
)->fetch_all(MYSQLI_ASSOC);
$coreHosts = control_hosts('core_daemons_supervise');
$agentHosts = control_hosts('agent_supervise');

$inner = '<h1>Admin</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '.</p>';
if ($error !== '') {
    $inner .= '<p class="notice">' . h($error) . '</p>';
} elseif ($notice !== '') {
    $inner .= '<p class="notice">' . h($notice) . '</p>';
}

$inner .= '<div class="bento">';
$inner .= '<section class="card"><h2>Add user</h2>';
$inner .= '<p class="context">You set the password. The new account is not an application admin.</p>';
$inner .= admin_form('add_user');
$inner .= '<div class="field"><label for="username">Username</label><input id="username" name="username" maxlength="20" autocomplete="off" required></div>';
$inner .= '<div class="field"><label for="password">Password</label><input id="password" name="password" type="password" maxlength="20" autocomplete="new-password" required></div>';
$inner .= '<div class="field"><label for="confirm">Password again</label><input id="confirm" name="confirm" type="password" maxlength="20" autocomplete="new-password" required></div>';
$inner .= '<button class="primary" type="submit">Add user</button></form></section>';

$inner .= '<section class="card"><h2>Create game</h2>';
$inner .= '<p class="context">Records a pending row and asks the master to bring the pair up. The game database is not created yet.</p>';
$inner .= admin_form('create_game');
$inner .= '<div class="field"><label for="game_name">Game name</label><input id="game_name" name="game_name" maxlength="32" required></div>';
$inner .= '<div class="field"><label for="database_name">Database name</label><input id="database_name" name="database_name" maxlength="32"></div>';
$inner .= '<div class="field"><label for="config_name">Config name</label><input id="config_name" name="config_name" maxlength="32"></div>';
$inner .= '<p class="meta">Database and config names match the game name when left blank.</p>';
if ($coreHosts === []) {
    $inner .= '<p>No game host has registered in the last minute.</p>';
} else {
    $inner .= control_host_select($coreHosts, 'create_game_host');
}
$inner .= '<button class="primary" type="submit">Create game</button></form></section>';
$inner .= '</div>';

$inner .= '<section class="card"><h2>Users</h2>';
$inner .= '<p class="context">Revoke the application admin role before deleting an account. Your own application admin role stays in place.</p>';
if ($users === []) {
    $inner .= '<p>No users.</p>';
} else {
    $inner .= '<table><thead><tr><th>User</th><th>Roles</th><th></th></tr></thead><tbody>';
    foreach ($users as $user) {
        $roles = admin_roles($user);
        $inner .= '<tr><td>' . h($user['username']) . '</td><td>' . h($roles) . '</td><td>';
        if ((int) $user['application_admin'] !== 1) {
            $inner .= '<div class="actions">' . admin_button('delete_user', 'Delete', ['id' => (int) $user['id']]) . '</div>';
        }
        $inner .= '</td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

$grantAdmins = [];
$revokeAdmins = [];
foreach ($users as $user) {
    if ((int) $user['application_admin'] === 1) {
        if ((int) $user['id'] !== $uid) {
            $revokeAdmins[] = $user;
        }
    } else {
        $grantAdmins[] = $user;
    }
}

$inner .= '<section class="card"><h2>Application admin</h2>';
if ($grantAdmins === []) {
    $inner .= '<p>Every account already has the application admin role.</p>';
} else {
    $inner .= admin_form('grant_admin');
    $inner .= admin_user_select($grantAdmins, 'grant_admin_user');
    $inner .= '<button type="submit">Grant</button></form>';
}
if ($revokeAdmins === []) {
    $inner .= '<p>There is no other application admin to revoke.</p>';
} else {
    $inner .= admin_form('revoke_admin');
    $inner .= admin_user_select($revokeAdmins, 'revoke_admin_user');
    $inner .= '<button type="submit">Revoke</button></form>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>Game master</h2>';
$inner .= '<p class="context">Game master is a role on one game.</p>';
if ($games === []) {
    $inner .= '<p>Create a game before granting a game master.</p>';
} else {
    $inner .= admin_form('grant_master');
    $inner .= admin_user_select($users, 'grant_master_user');
    $inner .= admin_game_select($games, 'grant_master_game');
    $inner .= '<button type="submit">Grant</button></form>';
    $inner .= admin_form('revoke_master');
    $inner .= admin_user_select($users, 'revoke_master_user');
    $inner .= admin_game_select($games, 'revoke_master_game');
    $inner .= '<button type="submit">Revoke</button></form>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>Games</h2>';
$inner .= '<p class="context">Each button sends one control message. Start, stop, and restart wait up to thirty seconds. Delete waits up to sixty seconds. A timeout leaves the catalog row as it is.</p>';
if ($games === []) {
    $inner .= '<p>No games are in the catalog.</p>';
} else {
    $inner .= '<table><thead><tr><th>Game</th><th>Database</th><th>State</th><th>Port</th><th>Opcode</th><th>Host</th></tr></thead><tbody>';
    foreach ($games as $game) {
        $id = (int) $game['id'];
        $opcode = $game['opcode'] === null || $game['opcode'] === '' ? 'none' : $game['opcode'];
        $port = $game['published_port'] === null || $game['published_port'] === '' ? '' : (string) $game['published_port'];
        $assigned = (string) ($game['host_id'] ?? '');
        $selectedHost = $assigned;
        if ($selectedHost === '' && count($coreHosts) === 1) {
            $selectedHost = (string) $coreHosts[0]['host_id'];
        }
        $inner .= '<tr><td>' . h($game['game_name']);
        $inner .= '<span class="meta"><a href="/game-board.php?game=' . $id . '">Board</a>';
        $inner .= ' · <a href="/game-messages.php?game=' . $id . '">Messages</a></span></td>';
        $inner .= '<td>' . h($game['database_name']) . '</td>';
        $inner .= '<td>' . h($game['state']) . '</td>';
        $inner .= '<td>' . h($port) . '</td>';
        $inner .= '<td>' . h($opcode) . '</td><td>';
        $inner .= admin_row_form();
        $inner .= '<input type="hidden" name="id" value="' . $id . '">';
        $inner .= control_host_select(admin_host_choices($coreHosts, $assigned), 'game_host_' . $id, $selectedHost);
        $inner .= '<div class="actions">';
        $inner .= '<button type="submit" name="action" value="start_game">Start</button>';
        $inner .= '<button type="submit" name="action" value="stop_game">Stop</button>';
        $inner .= '<button type="submit" name="action" value="restart_game">Restart</button>';
        $inner .= '<button type="submit" name="action" value="delete_game" formnovalidate>Delete</button>';
        $inner .= '</div></form></td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>Agents</h2>';
$inner .= '<p class="context">One plane host per game. Start runs from stopped or failed. Stop and restart run from ready. Each waits up to thirty seconds.</p>';
if ($games === []) {
    $inner .= '<p>No games are in the catalog.</p>';
} else {
    $inner .= '<table><thead><tr><th>Game</th><th>Agent host</th><th>State</th><th>Opcode</th><th></th></tr></thead><tbody>';
    foreach ($games as $game) {
        $id = (int) $game['id'];
        $formId = 'agent_row_' . $id;
        $agentState = (string) ($game['agent_state'] ?? 'stopped');
        $agentOpcode = $game['agent_opcode'] === null || $game['agent_opcode'] === '' ? 'none' : $game['agent_opcode'];
        $agentHost = (string) ($game['agent_host_id'] ?? '');
        $inner .= '<tr><td>' . h($game['game_name']) . '</td><td>';
        $inner .= control_host_select(admin_host_choices($agentHosts, $agentHost), 'agent_host_' . $id, $agentHost, $formId);
        $inner .= '</td><td>' . h($agentState) . '</td>';
        $inner .= '<td>' . h($agentOpcode) . '</td><td>';
        $inner .= admin_row_form($formId);
        $inner .= '<input type="hidden" name="id" value="' . $id . '">';
        $inner .= '<div class="actions">';
        if ($agentState === 'stopped' || $agentState === 'failed') {
            $inner .= '<button type="submit" name="action" value="start_agent">Start</button>';
        }
        if ($agentState === 'ready') {
            $inner .= '<button type="submit" name="action" value="stop_agent">Stop</button>';
            $inner .= '<button type="submit" name="action" value="restart_agent">Restart</button>';
        }
        $inner .= '</div></form></td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

if (is_hx()) {
    echo $inner;
    exit;
}

layout_open($me, 'admin');
echo $inner;
layout_close();

function admin_form(string $action): string
{
    return '<form method="post" action="/admin.php" hx-post="/admin.php" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">';
}

function admin_row_form(string $id = ''): string
{
    $idAttr = $id !== '' ? ' id="' . h($id) . '"' : '';
    return '<form' . $idAttr . ' method="post" action="/admin.php" hx-post="/admin.php" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function admin_host_choices(array $fresh, string $assigned): array
{
    if ($assigned === '') {
        return $fresh;
    }
    foreach ($fresh as $host) {
        if ((string) $host['host_id'] === $assigned) {
            return $fresh;
        }
    }
    $row = control_host_row($assigned);
    if ($row) {
        array_unshift($fresh, $row);
    }
    return $fresh;
}

function admin_button(string $action, string $label, array $fields): string
{
    $html = admin_form($action);
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . h((string) $name) . '" value="' . h((string) $value) . '">';
    }
    $html .= '<button type="submit">' . h($label) . '</button></form>';
    return $html;
}

function admin_user_select(array $users, string $field): string
{
    $html = '<div class="field"><label for="' . h($field) . '">User</label>';
    $html .= '<select id="' . h($field) . '" name="user_id" required>';
    $html .= '<option value="">Choose a user</option>';
    foreach ($users as $user) {
        $html .= '<option value="' . (int) $user['id'] . '">' . h($user['username']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function admin_game_select(array $games, string $field): string
{
    $html = '<div class="field"><label for="' . h($field) . '">Game</label>';
    $html .= '<select id="' . h($field) . '" name="catalog_id" required>';
    $html .= '<option value="">Choose a game</option>';
    foreach ($games as $game) {
        $html .= '<option value="' . (int) $game['id'] . '">' . h($game['game_name']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function admin_roles(array $user): string
{
    $parts = [];
    if ((int) $user['application_admin'] === 1) {
        $parts[] = 'Application admin';
    }
    if (!empty($user['games'])) {
        $parts[] = 'Game master of ' . $user['games'];
    }
    if ($parts === []) {
        return 'Account';
    }
    return implode(', ', $parts);
}

function admin_act(array $me, string $action): array
{
    try {
        return match ($action) {
            'add_user' => admin_add_user($me),
            'delete_user' => admin_delete_user($me),
            'grant_admin' => admin_set_admin($me, true),
            'revoke_admin' => admin_set_admin($me, false),
            'grant_master' => admin_set_master($me, true),
            'revoke_master' => admin_set_master($me, false),
            'create_game' => admin_create_game($me),
            'start_game', 'stop_game', 'restart_game', 'delete_game' => admin_opcode($me, $action),
            'start_agent', 'stop_agent', 'restart_agent' => admin_agent($me, $action),
            default => ['error' => 'That action is not available.', 'notice' => ''],
        };
    } catch (mysqli_sql_exception $e) {
        try {
            db()->rollback();
        } catch (mysqli_sql_exception $ignored) {
        }
        error_log($e->getMessage());
        return ['error' => 'The change could not be saved.', 'notice' => ''];
    }
}

function admin_fail(string $error): array
{
    return ['error' => $error, 'notice' => ''];
}

function admin_ok(string $notice): array
{
    return ['error' => '', 'notice' => $notice];
}

function admin_user(int $id): ?array
{
    $stmt = db()->prepare('SELECT id, username, application_admin FROM core.users WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ?: null;
}

function admin_add_user(array $me): array
{
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';
    $pair = password_pair_error(is_string($password) ? $password : '', is_string($confirm) ? $confirm : '');
    if (!username_ok($username)) {
        return admin_fail('Usernames are letters and digits, at most 20 characters.');
    }
    if ($pair !== '') {
        return admin_fail($pair);
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $db = db();
    try {
        $db->begin_transaction();
        $stmt = $db->prepare('INSERT INTO core.users (username, password_hash) VALUES (?, ?)');
        $stmt->bind_param('ss', $username, $hash);
        $stmt->execute();
        audit((int) $me['id'], $me['username'], $username, 'add_user');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        $db->rollback();
        if ((int) $e->getCode() === 1062) {
            return admin_fail('That username is already in use.');
        }
        throw $e;
    }
    return admin_ok('Added ' . $username . '.');
}

function admin_delete_user(array $me): array
{
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        return admin_fail('That user is not available.');
    }
    $user = admin_user((int) $id);
    if (!$user) {
        return admin_fail('That user is not available.');
    }
    if ((int) $user['application_admin'] === 1) {
        return admin_fail('Revoke the application admin role before deleting this account.');
    }
    $db = db();
    try {
        $db->begin_transaction();
        $stmt = $db->prepare('DELETE FROM core.users WHERE id = ? AND application_admin = 0');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            $db->rollback();
            return admin_fail('Revoke the application admin role before deleting this account.');
        }
        audit((int) $me['id'], $me['username'], $user['username'], 'delete_user');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        $db->rollback();
        if ((int) $e->getCode() === 1451) {
            return admin_fail('This account still has posts, messages, or catalog requests.');
        }
        throw $e;
    }
    return admin_ok('Deleted ' . $user['username'] . '.');
}

function admin_set_admin(array $me, bool $grant): array
{
    $id = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        return admin_fail('Choose a user.');
    }
    $id = (int) $id;
    if (!$grant && $id === (int) $me['id']) {
        return admin_fail('You cannot revoke your own application admin role.');
    }
    $user = admin_user($id);
    if (!$user) {
        return admin_fail('Choose a user.');
    }
    $flag = (int) $user['application_admin'] === 1;
    if ($grant && $flag) {
        return admin_fail('That account is already an application admin.');
    }
    if (!$grant && !$flag) {
        return admin_fail('That account is not an application admin.');
    }
    $next = $grant ? 1 : 0;
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare('UPDATE core.users SET application_admin = ? WHERE id = ?');
    $stmt->bind_param('ii', $next, $id);
    $stmt->execute();
    $verb = $grant ? 'grant_role' : 'revoke_role';
    audit((int) $me['id'], $me['username'], 'application_admin:' . $user['username'], $verb);
    $db->commit();
    if ($grant) {
        return admin_ok('Granted application admin to ' . $user['username'] . '.');
    }
    return admin_ok('Revoked application admin from ' . $user['username'] . '.');
}

function admin_set_master(array $me, bool $grant): array
{
    $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1 || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return admin_fail('Choose a user and a game.');
    }
    $userId = (int) $userId;
    $catalogId = (int) $catalogId;
    $user = admin_user($userId);
    $stmt = db()->prepare('SELECT id, game_name, database_name FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    if (!$user || !$game) {
        return admin_fail('Choose a user and a game.');
    }
    $stmt = db()->prepare(
        'SELECT member_role FROM core.membership WHERE user_id = ? AND catalog_id = ?'
    );
    $stmt->bind_param('ii', $userId, $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $isMaster = $row && $row['member_role'] === 'master';
    if ($grant && $isMaster) {
        return admin_fail('That account is already game master of ' . $game['game_name'] . '.');
    }
    if (!$grant && !$isMaster) {
        return admin_fail('That account is not game master of ' . $game['game_name'] . '.');
    }
    $target = 'master:' . $user['username'] . ':' . $game['database_name'];
    $db = db();
    $db->begin_transaction();
    if ($grant && $row) {
        $role = 'master';
        $stmt = $db->prepare(
            'UPDATE core.membership SET member_role = ? WHERE user_id = ? AND catalog_id = ?'
        );
        $stmt->bind_param('sii', $role, $userId, $catalogId);
        $stmt->execute();
    } elseif ($grant) {
        $role = 'master';
        $stmt = $db->prepare(
            'INSERT INTO core.membership (user_id, catalog_id, member_role) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('iis', $userId, $catalogId, $role);
        $stmt->execute();
    } else {
        $stmt = $db->prepare(
            'DELETE FROM core.membership WHERE user_id = ? AND catalog_id = ? AND member_role = \'master\''
        );
        $stmt->bind_param('ii', $userId, $catalogId);
        $stmt->execute();
    }
    audit((int) $me['id'], $me['username'], $target, $grant ? 'grant_role' : 'revoke_role');
    $db->commit();
    if ($grant) {
        return admin_ok('Granted game master of ' . $game['game_name'] . ' to ' . $user['username'] . '.');
    }
    return admin_ok('Revoked game master of ' . $game['game_name'] . ' from ' . $user['username'] . '.');
}

function admin_create_game(array $me): array
{
    $gameName = trim($_POST['game_name'] ?? '');
    $databaseName = trim($_POST['database_name'] ?? '');
    $configName = trim($_POST['config_name'] ?? '');
    if ($databaseName === '') {
        $databaseName = $gameName;
    }
    if ($configName === '') {
        $configName = $gameName;
    }
    if (!ident_ok($gameName) || !ident_ok($configName)) {
        return admin_fail('Use a leading letter, then letters, digits, and underscore.');
    }
    if (!database_name_ok($databaseName)) {
        if (!ident_ok($databaseName)) {
            return admin_fail('Use a leading letter, then letters, digits, and underscore.');
        }
        return admin_fail('That database name is reserved.');
    }
    $opcode = 'create';
    $requester = (int) $me['id'];
    $db = db();
    try {
        $db->begin_transaction();
        $stmt = $db->prepare(
            'INSERT INTO core.catalog (game_name, database_name, config_name, requester_id, opcode)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('sssis', $gameName, $databaseName, $configName, $requester, $opcode);
        $stmt->execute();
        $catalogId = (int) $db->insert_id;
        audit($requester, $me['username'], $databaseName, 'create_game');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        $db->rollback();
        if ((int) $e->getCode() === 1062) {
            if (str_contains($e->getMessage(), 'catalog_game_name')) {
                return admin_fail('That game name is already in the catalog.');
            }
            return admin_fail('That database name is already in the catalog.');
        }
        throw $e;
    }
    $hostId = trim((string) ($_POST['host_id'] ?? ''));
    $target = null;
    foreach (control_hosts('core_daemons_supervise') as $host) {
        if ((string) $host['host_id'] === $hostId) {
            $target = $host;
            break;
        }
    }
    if ($target === null) {
        return admin_fail('Choose a game host that is supervising.');
    }
    return control_finish($catalogId, 'create', [
        'game_name' => $gameName,
        'database_name' => $databaseName,
        'config_name' => $configName,
    ], (string) $target['address'], (int) $target['control_port'], $hostId);
}

function admin_opcode_refusal(string $opcode, string $state): string
{
    $ok = match ($opcode) {
        'start' => $state === 'stopped',
        'stop', 'restart' => $state === 'ready',
        'delete' => in_array($state, ['ready', 'stopped', 'failed', 'destroy-requested'], true),
        default => false,
    };
    if ($ok) {
        return '';
    }
    return match ($opcode) {
        'start' => 'Start runs when the game is stopped.',
        'stop' => 'Stop runs when the game is ready.',
        'restart' => 'Restart runs when the game is ready.',
        'delete' => 'Delete runs when the game is ready, stopped, or failed.',
        default => 'That action is not available.',
    };
}

function admin_opcode_sql(string $opcode): string
{
    return match ($opcode) {
        'start' => "UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL AND state = 'stopped'",
        'stop', 'restart' => "UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL AND state = 'ready'",
        'delete' => "UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL AND state IN ('ready', 'stopped', 'failed', 'destroy-requested')",
        default => 'UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL AND 1 = 0',
    };
}

function admin_opcode(array $me, string $action): array
{
    $map = [
        'start_game' => 'start',
        'stop_game' => 'stop',
        'restart_game' => 'restart',
        'delete_game' => 'delete',
    ];
    $opcode = $map[$action];
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        return admin_fail('That game is not in the catalog.');
    }
    $id = (int) $id;
    $stmt = db()->prepare(
        'SELECT id, database_name, host_id, state, opcode, agent_state FROM core.catalog WHERE id = ?'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    if (!$game) {
        return admin_fail('That game is not in the catalog.');
    }
    if ($game['opcode'] !== null && $game['opcode'] !== '') {
        return admin_fail('A request is already recorded for this game.');
    }
    $refusal = admin_opcode_refusal($opcode, (string) $game['state']);
    if ($refusal !== '') {
        return admin_fail($refusal);
    }
    if ($opcode === 'delete' && (string) ($game['agent_state'] ?? '') === 'ready') {
        return admin_fail('Stop the plane host before deleting the game.');
    }
    $assigned = (string) ($game['host_id'] ?? '');
    $posted = trim((string) ($_POST['host_id'] ?? ''));
    /* A failed create never publishes host_id. Delete still goes to a
     * master that is supervising; the frame carries no host id. */
    if ($opcode === 'delete' && $assigned === '') {
        $target = null;
        foreach (control_hosts('core_daemons_supervise') as $host) {
            if ((string) $host['host_id'] === $posted) {
                $target = $host;
                break;
            }
        }
        if ($target === null) {
            return admin_fail('Choose a game host that is supervising.');
        }
    } else {
        if ($assigned === '' || $posted !== $assigned) {
            return admin_fail('This game is supervised by a different host.');
        }
        $target = control_host_row($assigned);
        if ($target === null) {
            return admin_fail('That host has no control address.');
        }
    }
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(admin_opcode_sql($opcode));
    $stmt->bind_param('si', $opcode, $id);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $db->rollback();
        return admin_fail('That game changed. Look at the row and try again.');
    }
    audit((int) $me['id'], $me['username'], $game['database_name'], $action);
    $db->commit();
    return control_finish($id, $opcode, [], (string) $target['address'], (int) $target['control_port']);
}

function admin_agent(array $me, string $action): array
{
    $map = [
        'start_agent' => 'start-agent',
        'stop_agent' => 'stop-agent',
        'restart_agent' => 'restart-agent',
    ];
    $opcode = $map[$action];
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        return admin_fail('That game is not in the catalog.');
    }
    $id = (int) $id;
    $stmt = db()->prepare(
        'SELECT id, database_name, config_name, agent_host_id, agent_state, agent_opcode
         FROM core.catalog WHERE id = ?'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$game) {
        return admin_fail('That game is not in the catalog.');
    }
    if ($game['agent_opcode'] !== null && $game['agent_opcode'] !== '') {
        return admin_fail('A request is already recorded for this plane host.');
    }
    $state = (string) $game['agent_state'];
    if ($opcode === 'start-agent' && $state !== 'stopped' && $state !== 'failed') {
        return admin_fail('Start runs when the plane host is stopped or failed.');
    }
    if ($opcode !== 'start-agent' && $state !== 'ready') {
        return admin_fail('Stop and restart run when the plane host is ready.');
    }
    $posted = trim((string) ($_POST['host_id'] ?? ''));
    $target = null;
    if ($opcode === 'start-agent') {
        foreach (control_hosts('agent_supervise') as $host) {
            if ((string) $host['host_id'] === $posted) {
                $target = $host;
                break;
            }
        }
        if ($target === null) {
            return admin_fail('Choose an agent host that is supervising.');
        }
    } else {
        $assigned = (string) ($game['agent_host_id'] ?? '');
        if ($assigned === '' || $posted !== $assigned) {
            return admin_fail('This plane host is supervised by a different host.');
        }
        $target = control_host_row($assigned);
        if ($target === null) {
            return admin_fail('That host has no control address.');
        }
    }
    $db = db();
    $db->begin_transaction();
    $sql = $opcode === 'start-agent'
        ? "UPDATE core.catalog SET agent_opcode = ? WHERE id = ? AND agent_opcode IS NULL AND agent_state IN ('stopped', 'failed')"
        : "UPDATE core.catalog SET agent_opcode = ? WHERE id = ? AND agent_opcode IS NULL AND agent_state = 'ready'";
    $stmt = $db->prepare($sql);
    $stmt->bind_param('si', $opcode, $id);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        $db->rollback();
        return admin_fail('That game changed. Look at the row and try again.');
    }
    $stmt->close();
    audit((int) $me['id'], $me['username'], (string) $game['database_name'], $action);
    $db->commit();
    return control_finish(
        $id,
        $opcode,
        [],
        (string) $target['address'],
        (int) $target['control_port'],
        (string) $target['host_id']
    );
}
