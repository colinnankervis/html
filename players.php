<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';

app_session();
$me = require_user();
if (!manages_players($me)) {
    if (is_hx()) {
        http_response_code(403);
        echo '<h1>Players</h1><p>A game you master is required.</p>';
        exit;
    }
    header('Location: /home.php', true, 303);
    exit;
}

$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_ok()) {
        http_response_code(403);
        $error = 'The form expired. Try again.';
    } else {
        $result = players_act($me, is_string($action) ? $action : '');
        $error = $result['error'];
        $notice = $result['notice'];
    }
    if ($error === '' && $notice !== '' && !is_hx()) {
        flash($notice);
        header('Location: /players.php', true, 303);
        exit;
    }
}

if ($notice === '') {
    $notice = flash();
}

$games = players_games($me);
$users = db()->query(
    'SELECT id, username FROM core.users ORDER BY username'
)->fetch_all(MYSQLI_ASSOC);
$roster = players_roster($me);

$inner = '<h1>Players</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '. Adding a player does not grant game master.</p>';
if ($error !== '') {
    $inner .= '<p class="notice">' . h($error) . '</p>';
} elseif ($notice !== '') {
    $inner .= '<p class="notice">' . h($notice) . '</p>';
}

$inner .= '<section class="card"><h2>Add to a game</h2>';
if ($games === []) {
    $inner .= '<p>No games are available.</p>';
} else {
    $inner .= players_form('add_player');
    $inner .= players_user_select($users);
    $inner .= players_game_select($games);
    $inner .= '<button class="primary" type="submit">Add player</button></form>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>On a game</h2>';
if ($roster === []) {
    $inner .= '<p>No accounts are on these games.</p>';
} else {
    $inner .= '<table><thead><tr><th>Game</th><th>User</th><th>Role</th><th></th></tr></thead><tbody>';
    foreach ($roster as $row) {
        $role = $row['member_role'] === 'master' ? 'Game master' : 'Player';
        $inner .= '<tr><td>' . h($row['game_name']) . '</td>';
        $inner .= '<td>' . h($row['username']) . '</td>';
        $inner .= '<td>' . h($role) . '</td><td>';
        if ($row['member_role'] === 'member') {
            $inner .= players_button('remove_player', 'Remove', [
                'user_id' => (int) $row['user_id'],
                'catalog_id' => (int) $row['catalog_id'],
            ]);
        }
        $inner .= '</td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

if (is_hx()) {
    echo $inner;
    exit;
}

layout_open($me, 'players');
echo $inner;
layout_close();

function players_form(string $action): string
{
    return '<form method="post" action="/players.php" hx-post="/players.php" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">';
}

function players_button(string $action, string $label, array $fields): string
{
    $html = players_form($action);
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . h((string) $name) . '" value="' . h((string) $value) . '">';
    }
    $html .= '<button type="submit">' . h($label) . '</button></form>';
    return $html;
}

function players_user_select(array $users): string
{
    $html = '<div class="field"><label for="player_user">User</label>';
    $html .= '<select id="player_user" name="user_id" required>';
    $html .= '<option value="">Choose a user</option>';
    foreach ($users as $user) {
        $html .= '<option value="' . (int) $user['id'] . '">' . h($user['username']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function players_game_select(array $games): string
{
    $html = '<div class="field"><label for="player_game">Game</label>';
    $html .= '<select id="player_game" name="catalog_id" required>';
    $html .= '<option value="">Choose a game</option>';
    foreach ($games as $game) {
        $html .= '<option value="' . (int) $game['id'] . '">' . h($game['game_name']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function players_games(array $me): array
{
    if ((int) $me['application_admin'] === 1) {
        return db()->query(
            'SELECT id, game_name, database_name FROM core.catalog ORDER BY game_name'
        )->fetch_all(MYSQLI_ASSOC);
    }
    $id = (int) $me['id'];
    $stmt = db()->prepare(
        'SELECT c.id, c.game_name, c.database_name
         FROM core.membership m
         JOIN core.catalog c ON c.id = m.catalog_id
         WHERE m.user_id = ? AND m.member_role = \'master\'
         ORDER BY c.game_name'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function players_roster(array $me): array
{
    if ((int) $me['application_admin'] === 1) {
        return db()->query(
            'SELECT u.id AS user_id, u.username, m.member_role, c.id AS catalog_id, c.game_name
             FROM core.membership m
             JOIN core.users u ON u.id = m.user_id
             JOIN core.catalog c ON c.id = m.catalog_id
             ORDER BY c.game_name, u.username'
        )->fetch_all(MYSQLI_ASSOC);
    }
    $id = (int) $me['id'];
    $stmt = db()->prepare(
        'SELECT u.id AS user_id, u.username, m.member_role, c.id AS catalog_id, c.game_name
         FROM core.membership mine
         JOIN core.catalog c ON c.id = mine.catalog_id
         JOIN core.membership m ON m.catalog_id = c.id
         JOIN core.users u ON u.id = m.user_id
         WHERE mine.user_id = ? AND mine.member_role = \'master\'
         ORDER BY c.game_name, u.username'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function players_act(array $me, string $action): array
{
    try {
        return match ($action) {
            'add_player' => players_add($me),
            'remove_player' => players_remove($me),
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

function players_pair(array $me): ?array
{
    $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1 || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return null;
    }
    $userId = (int) $userId;
    $catalogId = (int) $catalogId;
    $stmt = db()->prepare('SELECT id, username FROM core.users WHERE id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $allowed = false;
    $game = null;
    foreach (players_games($me) as $row) {
        if ((int) $row['id'] === $catalogId) {
            $allowed = true;
            $game = $row;
            break;
        }
    }
    if (!$user || !$allowed || !$game) {
        return null;
    }
    return ['user' => $user, 'game' => $game];
}

function players_add(array $me): array
{
    $pair = players_pair($me);
    if (!$pair) {
        return ['error' => 'Choose a user and a game.', 'notice' => ''];
    }
    $user = $pair['user'];
    $game = $pair['game'];
    $userId = (int) $user['id'];
    $catalogId = (int) $game['id'];
    $stmt = db()->prepare(
        'SELECT member_role FROM core.membership WHERE user_id = ? AND catalog_id = ?'
    );
    $stmt->bind_param('ii', $userId, $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && $row['member_role'] === 'master') {
        return ['error' => 'That account is already game master of ' . $game['game_name'] . '.', 'notice' => ''];
    }
    if ($row && $row['member_role'] === 'member') {
        return ['error' => 'That account is already on ' . $game['game_name'] . '.', 'notice' => ''];
    }
    $role = 'member';
    $target = 'member:' . $user['username'] . ':' . $game['database_name'];
    $db = db();
    $db->begin_transaction();
    try {
        $stmt = $db->prepare(
            'INSERT INTO core.membership (user_id, catalog_id, member_role) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('iis', $userId, $catalogId, $role);
        $stmt->execute();
        audit((int) $me['id'], $me['username'], $target, 'add_player');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        $db->rollback();
        if ((int) $e->getCode() === 1062) {
            return ['error' => 'That account is already on ' . $game['game_name'] . '.', 'notice' => ''];
        }
        throw $e;
    }
    return ['error' => '', 'notice' => 'Added ' . $user['username'] . ' to ' . $game['game_name'] . '.'];
}

function players_remove(array $me): array
{
    $pair = players_pair($me);
    if (!$pair) {
        return ['error' => 'Choose a user and a game.', 'notice' => ''];
    }
    $user = $pair['user'];
    $game = $pair['game'];
    $userId = (int) $user['id'];
    $catalogId = (int) $game['id'];
    $target = 'member:' . $user['username'] . ':' . $game['database_name'];
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        'DELETE FROM core.membership WHERE user_id = ? AND catalog_id = ? AND member_role = \'member\''
    );
    $stmt->bind_param('ii', $userId, $catalogId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $db->rollback();
        return ['error' => 'That account is not a player on ' . $game['game_name'] . '.', 'notice' => ''];
    }
    audit((int) $me['id'], $me['username'], $target, 'remove_player');
    $db->commit();
    return ['error' => '', 'notice' => 'Removed ' . $user['username'] . ' from ' . $game['game_name'] . '.'];
}
