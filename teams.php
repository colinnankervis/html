<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';
require __DIR__ . '/lib/control.php';

app_session();
$me = require_user();
if (!manages_players($me)) {
    if (is_hx()) {
        http_response_code(403);
        echo '<h1>Teams</h1><p>A game you master is required.</p>';
        exit;
    }
    header('Location: /home.php', true, 303);
    exit;
}

$error = '';
$notice = '';
$postedGame = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_ok()) {
        http_response_code(403);
        $error = 'The form expired. Try again.';
    } else {
        $result = teams_act($me, is_string($action) ? $action : '');
        $error = $result['error'];
        $notice = $result['notice'];
        $postedGame = $result['game'];
    }
    if ($error === '' && $notice !== '' && !is_hx()) {
        flash($notice);
        $target = '/teams.php';
        if ($postedGame >= 1) {
            $target .= '?game=' . $postedGame;
        }
        header('Location: ' . $target, true, 303);
        exit;
    }
}

if ($notice === '') {
    $notice = flash();
}

$games = teams_games($me);
$gameId = filter_input(INPUT_GET, 'game', FILTER_VALIDATE_INT);
if (($gameId === false || $gameId === null) && $postedGame >= 1) {
    $gameId = $postedGame;
}
$selected = null;
if ($gameId !== false && $gameId !== null && (int) $gameId >= 1) {
    foreach ($games as $game) {
        if ((int) $game['id'] === (int) $gameId) {
            $selected = $game;
            break;
        }
    }
}

$inner = '<h1>Teams</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '. A login belongs to at most one team. A change is picked up on the next login. The message process re-reads when the game is ready.</p>';
if ($error !== '') {
    $inner .= '<p class="notice">' . h($error) . '</p>';
} elseif ($notice !== '') {
    $inner .= '<p class="notice">' . h($notice) . '</p>';
}
$inner .= teams_picker($games, $selected);
if ($selected === null) {
    $inner .= '<section class="card"><h2>Membership</h2><p>Choose a game.</p></section>';
} else {
    $view = teams_view($selected);
    $inner .= teams_create_card($selected, $view);
    $inner .= teams_subscribe_card($selected, $view);
    $inner .= teams_members_card($selected, $view);
}

if (is_hx()) {
    echo $inner;
    exit;
}

layout_open($me, 'teams');
echo $inner;
layout_close();

function teams_act(array $me, string $action): array
{
    $fail = static function (string $error, int $game = 0): array {
        return ['error' => $error, 'notice' => '', 'game' => $game];
    };
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if ($catalogId === false || $catalogId === null || $catalogId < 1) {
        return $fail('Choose a game.');
    }
    $game = teams_catalog($me, (int) $catalogId);
    if ($game === null) {
        return $fail('That game is not available.');
    }
    $id = (int) $game['id'];
    if (!database_name_ok((string) $game['database_name'])) {
        return $fail('That database name is not available.', $id);
    }
    try {
        if ($action === 'create_team') {
            $name = teams_name((string) ($_POST['name'] ?? ''));
            if ($name === null) {
                return $fail('Enter a team name of at most 64 characters.', $id);
            }
            teams_insert_team($game, $name);
            $done = 'Team ' . $name . ' was created.';
        } elseif ($action === 'delete_team') {
            $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
            if ($teamId === false || $teamId === null || $teamId < 1) {
                return $fail('Choose a team.', $id);
            }
            if (!teams_delete_team($game, (int) $teamId)) {
                return $fail('That team is not on this game.', $id);
            }
            $done = 'The team was deleted.';
        } elseif ($action === 'subscribe') {
            $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
            $login = teams_login_value((string) ($_POST['login'] ?? ''));
            if ($teamId === false || $teamId === null || $teamId < 1 || $login === null) {
                return $fail('Choose a team and a login.', $id);
            }
            $why = teams_subscribe($game, (int) $teamId, $login['type'], $login['id']);
            if ($why !== '') {
                return $fail($why, $id);
            }
            $done = 'The login was subscribed.';
        } elseif ($action === 'unsubscribe') {
            $teamId = filter_input(INPUT_POST, 'team_id', FILTER_VALIDATE_INT);
            $loginType = filter_input(INPUT_POST, 'login_type', FILTER_VALIDATE_INT);
            $loginId = filter_input(INPUT_POST, 'login_id', FILTER_VALIDATE_INT);
            if ($teamId === false || $teamId === null || $teamId < 1
                || $loginType === false || $loginType === null
                || ($loginType !== 1 && $loginType !== 2)
                || $loginId === false || $loginId === null || $loginId < 1) {
                return $fail('That membership is not on this game.', $id);
            }
            if (!teams_unsubscribe($game, (int) $teamId, (int) $loginType, (int) $loginId)) {
                return $fail('That login is not on that team.', $id);
            }
            $done = 'The login was unsubscribed.';
        } else {
            return $fail('That action is not available.', $id);
        }
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        if ((int) $e->getCode() === 1062) {
            return $fail('That login is already on a team.', $id);
        }
        if ((int) $e->getCode() === 1146) {
            return $fail('Teams are not on this game yet.', $id);
        }
        return $fail('The team change was not saved.', $id);
    }
    return ['error' => '', 'notice' => $done . teams_reload($game), 'game' => $id];
}

function teams_name(string $raw): ?string
{
    $name = trim($raw);
    if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
        return null;
    }
    $chars = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($chars < 1 || $chars > 64) {
        return null;
    }
    return $name;
}

function teams_login_value(string $raw): ?array
{
    if (preg_match('/^([12]):([1-9][0-9]{0,18})$/', $raw, $match) !== 1) {
        return null;
    }
    return ['type' => (int) $match[1], 'id' => (int) $match[2]];
}

function teams_qual(array $game): string
{
    return forum_qual((string) $game['database_name']);
}

function teams_insert_team(array $game, string $name): void
{
    $stmt = db()->prepare('INSERT INTO ' . teams_qual($game) . '.team (name) VALUES (?)');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->close();
}

function teams_delete_team(array $game, int $teamId): bool
{
    $stmt = db()->prepare('DELETE FROM ' . teams_qual($game) . '.team WHERE id = ?');
    $stmt->bind_param('i', $teamId);
    $stmt->execute();
    $gone = $stmt->affected_rows === 1;
    $stmt->close();
    return $gone;
}

function teams_subscribe(array $game, int $teamId, int $loginType, int $loginId): string
{
    $qual = teams_qual($game);
    $stmt = db()->prepare('SELECT id FROM ' . $qual . '.team WHERE id = ?');
    $stmt->bind_param('i', $teamId);
    $stmt->execute();
    $team = $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$team) {
        return 'That team is not on this game.';
    }
    if ($loginType === 1) {
        $stmt = db()->prepare('SELECT id FROM core.users WHERE id = ?');
        $stmt->bind_param('i', $loginId);
        $stmt->execute();
        $who = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$who) {
            return 'That player is not an account.';
        }
    } else {
        $stmt = db()->prepare('SELECT id FROM ' . $qual . '.agent WHERE id = ?');
        $stmt->bind_param('i', $loginId);
        $stmt->execute();
        $who = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$who) {
            return 'That agent is not on this game.';
        }
    }
    $stmt = db()->prepare(
        'SELECT team_id FROM ' . $qual . '.team_member WHERE login_type = ? AND login_id = ? LIMIT 1'
    );
    $stmt->bind_param('ii', $loginType, $loginId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($existing) {
        return 'That login is already on a team.';
    }
    $stmt = db()->prepare(
        'INSERT INTO ' . $qual . '.team_member (team_id, login_type, login_id) VALUES (?, ?, ?)'
    );
    $stmt->bind_param('iii', $teamId, $loginType, $loginId);
    $stmt->execute();
    $stmt->close();
    return '';
}

function teams_unsubscribe(array $game, int $teamId, int $loginType, int $loginId): bool
{
    $stmt = db()->prepare(
        'DELETE FROM ' . teams_qual($game)
        . '.team_member WHERE team_id = ? AND login_type = ? AND login_id = ?'
    );
    $stmt->bind_param('iii', $teamId, $loginType, $loginId);
    $stmt->execute();
    $gone = $stmt->affected_rows === 1;
    $stmt->close();
    return $gone;
}

function teams_clear_reload(int $catalogId): void
{
    $stmt = db()->prepare(
        'UPDATE core.catalog SET opcode = NULL WHERE id = ? AND opcode = \'reload-teams\''
    );
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $stmt->close();
}

function teams_reload(array $game): string
{
    $fallback = ' The message process re-reads on SIGHUP.';
    if ((string) $game['state'] !== 'ready') {
        return $fallback;
    }
    $address = (string) ($game['address'] ?? '');
    $port = (int) ($game['control_port'] ?? 0);
    if ($address === '' || $port < 1) {
        return $fallback;
    }
    $id = (int) $game['id'];
    $stmt = db()->prepare(
        'UPDATE core.catalog SET opcode = \'reload-teams\' WHERE id = ? AND opcode IS NULL AND state = \'ready\''
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $claimed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$claimed) {
        return $fallback;
    }
    $result = control_finish($id, 'reload-teams', [], $address, $port);
    if ($result['error'] !== '') {
        teams_clear_reload($id);
        return $fallback;
    }
    return ' Team tables will be re-read.';
}

function teams_games(array $me): array
{
    $sql = 'SELECT c.id, c.game_name, c.database_name, c.state, c.host_id, h.address, h.control_port
            FROM core.catalog c
            LEFT JOIN core.hosts h ON h.host_id = c.host_id';
    if ((int) $me['application_admin'] === 1) {
        return db()->query($sql . ' ORDER BY c.game_name')->fetch_all(MYSQLI_ASSOC);
    }
    $id = (int) $me['id'];
    $stmt = db()->prepare(
        $sql . ' JOIN core.membership m ON m.catalog_id = c.id
                 WHERE m.user_id = ? AND m.member_role = \'master\'
                 ORDER BY c.game_name'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function teams_catalog(array $me, int $catalogId): ?array
{
    foreach (teams_games($me) as $game) {
        if ((int) $game['id'] === $catalogId) {
            return $game;
        }
    }
    return null;
}

function teams_view(array $game): array
{
    $empty = ['error' => '', 'teams' => [], 'members' => [], 'players' => [], 'agents' => []];
    if (!database_name_ok((string) $game['database_name'])) {
        $empty['error'] = 'That database name is not available.';
        return $empty;
    }
    $qual = teams_qual($game);
    try {
        $teams = db()->query(
            'SELECT id, name FROM ' . $qual . '.team ORDER BY name, id'
        )->fetch_all(MYSQLI_ASSOC);
        $members = db()->query(
            'SELECT m.team_id, t.name AS team_name, m.login_type, m.login_id,
                    u.username, a.agent_name
             FROM ' . $qual . '.team_member m
             JOIN ' . $qual . '.team t ON t.id = m.team_id
             LEFT JOIN core.users u ON m.login_type = 1 AND u.id = m.login_id
             LEFT JOIN ' . $qual . '.agent a ON m.login_type = 2 AND a.id = m.login_id
             ORDER BY t.name, m.login_type, m.login_id'
        )->fetch_all(MYSQLI_ASSOC);
        $agents = db()->query(
            'SELECT id, agent_name FROM ' . $qual . '.agent ORDER BY agent_name, id'
        )->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        $empty['error'] = 'Teams are not on this game yet.';
        return $empty;
    }
    $players = db()->query('SELECT id, username FROM core.users ORDER BY username')->fetch_all(MYSQLI_ASSOC);
    return [
        'error' => '',
        'teams' => $teams,
        'members' => $members,
        'players' => $players,
        'agents' => $agents,
    ];
}

function teams_picker(array $games, ?array $selected): string
{
    $current = $selected === null ? 0 : (int) $selected['id'];
    $html = '<form method="get" action="/teams.php">';
    $html .= '<div class="field"><label for="team_game">Game</label>';
    $html .= '<select id="team_game" name="game">';
    $html .= '<option value="">Choose a game</option>';
    foreach ($games as $game) {
        $id = (int) $game['id'];
        $picked = $id === $current ? ' selected' : '';
        $html .= '<option value="' . $id . '"' . $picked . '>' . h((string) $game['game_name']) . '</option>';
    }
    $html .= '</select></div><button type="submit">Show teams</button></form>';
    return $html;
}

function teams_form(string $action, int $catalogId): string
{
    return '<form method="post" action="/teams.php?game=' . $catalogId . '" hx-post="/teams.php?game=' . $catalogId
        . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="catalog_id" value="' . $catalogId . '">';
}

function teams_create_card(array $game, array $view): string
{
    $id = (int) $game['id'];
    $html = '<section class="card"><h2>Create or delete a team</h2>';
    if ($view['error'] !== '') {
        return $html . '<p>' . h($view['error']) . '</p></section>';
    }
    $html .= teams_form('create_team', $id);
    $html .= '<div class="field"><label for="team_name">Name</label>';
    $html .= '<input id="team_name" name="name" maxlength="64" required></div>';
    $html .= '<button class="primary" type="submit">Create team</button></form>';
    if ($view['teams'] === []) {
        $html .= '<p>No teams.</p>';
    } else {
        $html .= '<table><thead><tr><th>Team</th><th></th></tr></thead><tbody>';
        foreach ($view['teams'] as $team) {
            $html .= '<tr><td>' . h((string) $team['name']) . '</td><td>';
            $html .= teams_form('delete_team', $id);
            $html .= '<input type="hidden" name="team_id" value="' . (int) $team['id'] . '">';
            $html .= '<button type="submit">Delete</button></form></td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</section>';
    return $html;
}

function teams_subscribe_card(array $game, array $view): string
{
    $id = (int) $game['id'];
    $html = '<section class="card"><h2>Subscribe or unsubscribe</h2>';
    if ($view['error'] !== '') {
        return $html . '<p>' . h($view['error']) . '</p></section>';
    }
    if ($view['teams'] === []) {
        return $html . '<p>Create a team first.</p></section>';
    }
    $html .= '<p class="context">A player or an agent can be on one team. Unsubscribe is on the membership list.</p>';
    $html .= teams_form('subscribe', $id);
    $html .= '<div class="field"><label for="sub_team">Team</label><select id="sub_team" name="team_id" required>';
    $html .= '<option value="">Choose a team</option>';
    foreach ($view['teams'] as $team) {
        $html .= '<option value="' . (int) $team['id'] . '">' . h((string) $team['name']) . '</option>';
    }
    $html .= '</select></div>';
    $html .= '<div class="field"><label for="sub_login">Login</label><select id="sub_login" name="login" required>';
    $html .= '<option value="">Choose a player or an agent</option>';
    foreach ($view['players'] as $player) {
        $html .= '<option value="1:' . (int) $player['id'] . '">Player ' . h((string) $player['username']) . '</option>';
    }
    foreach ($view['agents'] as $agent) {
        $html .= '<option value="2:' . (int) $agent['id'] . '">Agent ' . h((string) $agent['agent_name']) . '</option>';
    }
    $html .= '</select></div>';
    $html .= '<button type="submit">Subscribe</button></form></section>';
    return $html;
}

function teams_members_card(array $game, array $view): string
{
    $id = (int) $game['id'];
    $html = '<section class="card"><h2>Membership</h2>';
    if ($view['error'] !== '') {
        return $html . '<p>' . h($view['error']) . '</p></section>';
    }
    if ($view['members'] === []) {
        return $html . '<p>No members.</p></section>';
    }
    $html .= '<table><thead><tr><th>Team</th><th>Login</th><th></th></tr></thead><tbody>';
    foreach ($view['members'] as $row) {
        $kind = (int) $row['login_type'] === 2 ? 'Agent' : 'Player';
        if ((int) $row['login_type'] === 2 && $row['agent_name'] !== null && $row['agent_name'] !== '') {
            $label = (string) $row['agent_name'];
        } elseif ((int) $row['login_type'] === 1 && $row['username'] !== null && $row['username'] !== '') {
            $label = (string) $row['username'];
        } else {
            $label = (string) $row['login_id'];
        }
        $html .= '<tr><td>' . h((string) $row['team_name']) . '</td>';
        $html .= '<td>' . h($kind . ' ' . $label) . '</td><td>';
        $html .= teams_form('unsubscribe', $id);
        $html .= '<input type="hidden" name="team_id" value="' . (int) $row['team_id'] . '">';
        $html .= '<input type="hidden" name="login_type" value="' . (int) $row['login_type'] . '">';
        $html .= '<input type="hidden" name="login_id" value="' . (int) $row['login_id'] . '">';
        $html .= '<button type="submit">Unsubscribe</button></form></td></tr>';
    }
    $html .= '</tbody></table></section>';
    return $html;
}
