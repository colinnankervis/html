<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';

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
$profiles = players_profiles($roster);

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

if ($roster !== []) {
    if ($profiles['failed'] && $profiles['rows'] === []) {
        $inner .= '<section class="card"><h2>Profiles</h2>';
        $inner .= '<p>Profiles could not be read.</p></section>';
    } elseif ($profiles['rows'] === []) {
        $inner .= '<section class="card"><h2>Profiles</h2>';
        $inner .= '<p>Profiles are not on these games yet.</p></section>';
    } else {
        $byGame = [];
        foreach ($profiles['rows'] as $row) {
            $byGame[(int) $row['catalog_id']][] = $row;
        }
        foreach ($byGame as $gameRows) {
            $inner .= '<section class="card"><h2>' . h((string) $gameRows[0]['game_name']) . '</h2>';
            $inner .= '<p class="context">The username stays the account name. An empty display name clears that value. Belief Map is off unless the box is checked. Default spawn is one world cell. Leave both boxes blank for no suggestion.</p>';
            foreach ($gameRows as $row) {
                $suffix = (int) $row['catalog_id'] . '_' . (int) $row['user_id'];
                $inner .= '<h2>' . h($row['username']) . '</h2>';
                $inner .= players_form('save_player_profile');
                $inner .= '<input type="hidden" name="user_id" value="' . (int) $row['user_id'] . '">';
                $inner .= '<input type="hidden" name="catalog_id" value="' . (int) $row['catalog_id'] . '">';
                $inner .= '<div class="field"><label for="display_' . $suffix . '">Display name</label>';
                $inner .= '<input id="display_' . $suffix . '" name="display_name" maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}" value="' . h($row['display_name']) . '"></div>';
                $inner .= '<div class="field"><label for="belief_' . $suffix . '">Belief Map</label>';
                $inner .= '<input type="hidden" name="belief_map" value="0">';
                $inner .= '<input id="belief_' . $suffix . '" type="checkbox" name="belief_map" value="1"'
                    . ((int) $row['belief_map'] === 1 ? ' checked' : '') . '></div>';
                $inner .= '<div class="field"><span>Default spawn</span></div>';
                $inner .= '<div class="field"><label for="spawn_x_' . $suffix . '">X</label>';
                $inner .= '<input id="spawn_x_' . $suffix . '" name="spawn_x" inputmode="numeric" maxlength="11" value="'
                    . h($row['spawn_x']) . '"></div>';
                $inner .= '<div class="field"><label for="spawn_y_' . $suffix . '">Y</label>';
                $inner .= '<input id="spawn_y_' . $suffix . '" name="spawn_y" inputmode="numeric" maxlength="11" value="'
                    . h($row['spawn_y']) . '"></div>';
                $inner .= '<button type="submit">Save</button></form>';
            }
            $inner .= '</section>';
        }
    }
}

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
            'SELECT u.id AS user_id, u.username, m.member_role, c.id AS catalog_id, c.game_name,
                    c.database_name
             FROM core.membership m
             JOIN core.users u ON u.id = m.user_id
             JOIN core.catalog c ON c.id = m.catalog_id
             ORDER BY c.game_name, u.username'
        )->fetch_all(MYSQLI_ASSOC);
    }
    $id = (int) $me['id'];
    $stmt = db()->prepare(
        'SELECT u.id AS user_id, u.username, m.member_role, c.id AS catalog_id, c.game_name,
                c.database_name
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
            'save_player_profile' => players_save_profile($me),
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

function players_spawn_text(?array $profile, string $column): string
{
    if ($profile === null || !array_key_exists($column, $profile) || $profile[$column] === null) {
        return '';
    }
    return (string) (int) $profile[$column];
}

function players_i32(string $text): bool
{
    if (!preg_match('/^-?(?:0|[1-9][0-9]*)$/', $text)) {
        return false;
    }
    $n = (int) $text;
    if ($n < -2147483648 || $n > 2147483647) {
        return false;
    }
    return (string) $n === $text || $text === '-0';
}

function players_spawn_pair(): array
{
    $x = trim((string) ($_POST['spawn_x'] ?? ''));
    $y = trim((string) ($_POST['spawn_y'] ?? ''));
    if ($x === '' && $y === '') {
        return ['ok' => true, 'error' => '', 'x' => null, 'y' => null];
    }
    if ($x === '' || $y === '') {
        return ['ok' => false, 'error' => 'Set both default spawn coordinates, or leave both blank.', 'x' => null, 'y' => null];
    }
    if (!players_i32($x) || !players_i32($y)) {
        return ['ok' => false, 'error' => 'Default spawn X and Y are whole numbers.', 'x' => null, 'y' => null];
    }
    return ['ok' => true, 'error' => '', 'x' => (int) $x, 'y' => (int) $y];
}

function players_profiles(array $roster): array
{
    $byDb = [];
    foreach ($roster as $row) {
        $database = (string) ($row['database_name'] ?? '');
        if (!database_name_ok($database)) {
            continue;
        }
        $byDb[$database][] = $row;
    }
    $out = [];
    $failed = false;
    foreach ($byDb as $database => $rows) {
        try {
            $listed = db()->query(
                'SELECT user_id, display_name, belief_map, spawn_x, spawn_y FROM ' . forum_qual($database)
                . '.player_profile'
            )->fetch_all(MYSQLI_ASSOC);
        } catch (mysqli_sql_exception $e) {
            error_log($e->getMessage());
            if (!mysql_absent($e)) {
                $failed = true;
            }
            continue;
        }
        $found = [];
        foreach ($listed as $profile) {
            $found[(int) $profile['user_id']] = $profile;
        }
        foreach ($rows as $row) {
            $profile = $found[(int) $row['user_id']] ?? null;
            $out[] = [
                'catalog_id' => (int) $row['catalog_id'],
                'game_name' => (string) $row['game_name'],
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'display_name' => $profile === null ? '' : (string) ($profile['display_name'] ?? ''),
                'belief_map' => $profile === null ? 0 : (int) ($profile['belief_map'] ?? 0),
                'spawn_x' => players_spawn_text($profile, 'spawn_x'),
                'spawn_y' => players_spawn_text($profile, 'spawn_y'),
            ];
        }
    }
    return ['rows' => $out, 'failed' => $failed];
}

function players_save_profile(array $me): array
{
    $pair = players_pair($me);
    if (!$pair || !database_name_ok((string) $pair['game']['database_name'])) {
        return ['error' => 'Choose a user and a game.', 'notice' => ''];
    }
    $user = $pair['user'];
    $game = $pair['game'];
    $userId = (int) $user['id'];
    $catalogId = (int) $game['id'];
    $database = (string) $game['database_name'];
    $name = profile_name((string) ($_POST['display_name'] ?? ''));
    $belief = (string) ($_POST['belief_map'] ?? '0');
    if (!$name['ok']) {
        return ['error' => 'Use a display name that starts with a letter, or leave it blank.', 'notice' => ''];
    }
    if ($belief !== '0' && $belief !== '1') {
        return ['error' => 'Belief Map is on or off.', 'notice' => ''];
    }
    $spawn = players_spawn_pair();
    if (!$spawn['ok']) {
        return ['error' => $spawn['error'], 'notice' => ''];
    }
    $stmt = db()->prepare(
        'SELECT member_role FROM core.membership WHERE user_id = ? AND catalog_id = ?'
    );
    $stmt->bind_param('ii', $userId, $catalogId);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) {
        return ['error' => 'That account is not on ' . $game['game_name'] . '.', 'notice' => ''];
    }
    $display = $name['value'];
    $flag = (int) $belief;
    $spawnX = $spawn['x'];
    $spawnY = $spawn['y'];
    $qual = forum_qual($database);
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare('SELECT user_id FROM ' . $qual . '.player_profile WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existing) {
        if ($spawnX === null) {
            $stmt = $db->prepare(
                'UPDATE ' . $qual . '.player_profile SET display_name = ?, belief_map = ?, spawn_x = NULL, spawn_y = NULL WHERE user_id = ?'
            );
            $stmt->bind_param('sii', $display, $flag, $userId);
        } else {
            $stmt = $db->prepare(
                'UPDATE ' . $qual . '.player_profile SET display_name = ?, belief_map = ?, spawn_x = ?, spawn_y = ? WHERE user_id = ?'
            );
            $stmt->bind_param('siiii', $display, $flag, $spawnX, $spawnY, $userId);
        }
        $stmt->execute();
        $stmt->close();
    } elseif ($display !== null || $flag === 1 || $spawnX !== null) {
        if ($spawnX === null) {
            $stmt = $db->prepare(
                'INSERT INTO ' . $qual . '.player_profile (user_id, display_name, belief_map) VALUES (?, ?, ?)'
            );
            $stmt->bind_param('isi', $userId, $display, $flag);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO ' . $qual . '.player_profile (user_id, display_name, belief_map, spawn_x, spawn_y) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('isiii', $userId, $display, $flag, $spawnX, $spawnY);
        }
        $stmt->execute();
        $stmt->close();
    }
    $target = 'profile:' . $user['username'] . ':' . $database;
    audit((int) $me['id'], $me['username'], $target, 'save_player_profile');
    $db->commit();
    return ['error' => '', 'notice' => 'Saved the profile for ' . $user['username'] . '.'];
}
