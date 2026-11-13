<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/control.php';
require __DIR__ . '/lib/forum.php';

app_session();
$me = require_user();
if (!manages_players($me)) {
    if (is_hx()) {
        http_response_code(403);
        echo '<h1>Agents</h1><p>A game you master is required.</p>';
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
        $result = agents_act($me, is_string($action) ? $action : '');
        $error = $result['error'];
        $notice = $result['notice'];
    }
    if ($error === '' && $notice !== '' && !is_hx()) {
        flash($notice);
        header('Location: /agents.php', true, 303);
        exit;
    }
}

if ($notice === '') {
    $notice = flash();
}

$games = agents_games($me);
$agentHosts = control_hosts('agent_supervise');
$roster = agents_roster($games);
$profiles = agents_profiles($roster);

$inner = '<h1>Agents</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '. The key stays on the game host. This page does not show it.</p>';
if ($error !== '') {
    $inner .= '<p class="notice">' . h($error) . '</p>';
} elseif ($notice !== '') {
    $inner .= '<p class="notice">' . h($notice) . '</p>';
}

$inner .= '<section class="card"><h2>Create an agent</h2>';
$inner .= '<p class="context">Create and delete wait up to thirty seconds. The game can be ready, stopped, or failed.</p>';
if ($games === [] || $agentHosts === []) {
    $inner .= '<p>No games are ready, stopped, or failed, or no agent host has registered in the last minute.</p>';
} else {
    $inner .= agents_form('create_agent');
    $inner .= '<div class="field"><label for="agent_name">Name</label>';
    $inner .= '<input id="agent_name" name="agent_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}"></div>';
    $inner .= agents_game_select($games);
    $inner .= control_host_select($agentHosts, 'create_agent_host');
    $inner .= '<button class="primary" type="submit">Create</button></form>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>On a game</h2>';
if ($roster === []) {
    $inner .= '<p>No agents are recorded.</p>';
} else {
    $inner .= '<table><thead><tr><th>Game</th><th>Name</th><th>Recorded</th><th></th></tr></thead><tbody>';
    foreach ($roster as $row) {
        $inner .= '<tr><td>' . h($row['game_name']) . '</td>';
        $inner .= '<td>' . h($row['agent_name']) . '</td>';
        $inner .= '<td>' . h(stamp((string) $row['created_at'])) . '</td><td>';
        $inner .= agents_button('delete_agent', 'Delete', [
            'catalog_id' => (int) $row['catalog_id'],
            'agent_name' => (string) $row['agent_name'],
        ], $agentHosts, 'delete_agent_host_' . (int) $row['catalog_id'] . '_' . (int) $row['agent_id']);
        $inner .= '</td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

if ($roster !== []) {
    if ($profiles['failed'] && $profiles['rows'] === []) {
        $inner .= '<section class="card"><h2>Agent profiles</h2>';
        $inner .= '<p>Profiles could not be read.</p></section>';
    } elseif ($profiles['rows'] === []) {
        $inner .= '<section class="card"><h2>Agent profiles</h2>';
        $inner .= '<p>Profiles are not on these games yet.</p></section>';
    } else {
        $byGame = [];
        foreach ($profiles['rows'] as $row) {
            $byGame[(int) $row['catalog_id']][] = $row;
        }
        foreach ($byGame as $gameRows) {
            $inner .= '<section class="card"><h2>' . h((string) $gameRows[0]['game_name']) . '</h2>';
            $inner .= '<p class="context">The recorded name is the key. The display name is what login sends. Changing it does not rename the key. Belief Map is off unless the box is checked.</p>';
            foreach ($gameRows as $row) {
                $suffix = (int) $row['catalog_id'] . '_' . (int) $row['agent_id'];
                $inner .= '<h2>' . h($row['agent_name']) . '</h2>';
                $inner .= agents_form('save_agent_profile');
                $inner .= '<input type="hidden" name="catalog_id" value="' . (int) $row['catalog_id'] . '">';
                $inner .= '<input type="hidden" name="agent_name" value="' . h($row['agent_name']) . '">';
                $inner .= '<div class="field"><label for="agent_display_' . $suffix . '">Display name</label>';
                $inner .= '<input id="agent_display_' . $suffix . '" name="display_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}" value="' . h($row['display_name']) . '"></div>';
                $inner .= '<div class="field"><label for="agent_belief_' . $suffix . '">Belief Map</label>';
                $inner .= '<input type="hidden" name="belief_map" value="0">';
                $inner .= '<input id="agent_belief_' . $suffix . '" type="checkbox" name="belief_map" value="1"'
                    . ((int) $row['belief_map'] === 1 ? ' checked' : '') . '></div>';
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

layout_open($me, 'agents');
echo $inner;
layout_close();

function agents_form(string $action): string
{
    return '<form method="post" action="/agents.php" hx-post="/agents.php" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
        . '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">';
}

function agents_button(string $action, string $label, array $fields, array $hosts = [], string $hostField = ''): string
{
    $html = agents_form($action);
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . h((string) $name) . '" value="' . h((string) $value) . '">';
    }
    if ($hosts !== [] && $hostField !== '') {
        $html .= control_host_select($hosts, $hostField);
    }
    $html .= '<button type="submit">' . h($label) . '</button></form>';
    return $html;
}

function agents_chosen_host(): ?array
{
    $posted = trim((string) ($_POST['host_id'] ?? ''));
    foreach (control_hosts('agent_supervise') as $host) {
        if ((string) $host['host_id'] === $posted) {
            return $host;
        }
    }
    return null;
}

function agents_game_select(array $games, string $id = 'agent_game'): string
{
    $html = '<div class="field"><label for="' . h($id) . '">Game</label>';
    $html .= '<select id="' . h($id) . '" name="catalog_id" required>';
    $html .= '<option value="">Choose a game</option>';
    foreach ($games as $game) {
        $html .= '<option value="' . (int) $game['id'] . '">' . h($game['game_name']) . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function agents_games(array $me): array
{
    if ((int) $me['application_admin'] === 1) {
        return db()->query(
            "SELECT id, game_name, database_name, state
             FROM core.catalog
             WHERE state IN ('ready', 'stopped', 'failed')
             ORDER BY game_name"
        )->fetch_all(MYSQLI_ASSOC);
    }
    $id = (int) $me['id'];
    $stmt = db()->prepare(
        "SELECT c.id, c.game_name, c.database_name, c.state
         FROM core.membership m
         JOIN core.catalog c ON c.id = m.catalog_id
         WHERE m.user_id = ? AND m.member_role = 'master'
           AND c.state IN ('ready', 'stopped', 'failed')
         ORDER BY c.game_name"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function agents_roster(array $games): array
{
    $rows = [];
    foreach ($games as $game) {
        $database = (string) $game['database_name'];
        if (!database_name_ok($database)) {
            continue;
        }
        try {
            $listed = db()->query(
                'SELECT id, agent_name, created_at FROM ' . forum_qual($database)
                . '.agent ORDER BY agent_name'
            )->fetch_all(MYSQLI_ASSOC);
        } catch (mysqli_sql_exception $e) {
            error_log($e->getMessage());
            continue;
        }
        foreach ($listed as $agent) {
            $rows[] = [
                'catalog_id' => (int) $game['id'],
                'game_name' => (string) $game['game_name'],
                'database_name' => $database,
                'agent_id' => (int) $agent['id'],
                'agent_name' => (string) $agent['agent_name'],
                'created_at' => (string) $agent['created_at'],
            ];
        }
    }
    return $rows;
}

function agents_act(array $me, string $action): array
{
    try {
        return match ($action) {
            'create_agent' => agents_create($me),
            'delete_agent' => agents_delete($me),
            'save_agent_profile' => agents_save_profile($me),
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

function agents_game(array $me, int $catalogId): ?array
{
    foreach (agents_games($me) as $game) {
        if ((int) $game['id'] === $catalogId) {
            return $game;
        }
    }
    return null;
}

function agents_find(string $database, string $name): ?array
{
    if (!database_name_ok($database) || !ident_ok($name)) {
        return null;
    }
    $sql = 'SELECT id, agent_name, created_at FROM ' . forum_qual($database)
        . '.agent WHERE agent_name = ?';
    $stmt = db()->prepare($sql);
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function agents_create(array $me): array
{
    $name = trim((string) ($_POST['agent_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return ['error' => 'Choose a game and an agent name.', 'notice' => ''];
    }
    $catalogId = (int) $catalogId;
    $game = agents_game($me, $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return ['error' => 'Choose a game and an agent name.', 'notice' => ''];
    }
    $database = (string) $game['database_name'];
    if (agents_find($database, $name)) {
        return ['error' => 'That agent is already recorded.', 'notice' => ''];
    }
    $host = agents_chosen_host();
    if ($host === null) {
        return ['error' => 'Choose an agent host that is supervising.', 'notice' => ''];
    }
    $stmt = db()->prepare('SELECT agent_opcode FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['error' => 'That game is not in the catalog.', 'notice' => ''];
    }
    if ($row['agent_opcode'] !== null && $row['agent_opcode'] !== '') {
        return ['error' => 'A request is already recorded for this game.', 'notice' => ''];
    }
    $opcode = 'create-agent';
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        "UPDATE core.catalog SET agent_opcode = ? WHERE id = ? AND agent_opcode IS NULL
         AND state IN ('ready', 'stopped', 'failed')"
    );
    $stmt->bind_param('si', $opcode, $catalogId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $db->rollback();
        return ['error' => 'That game changed. Look at the row and try again.', 'notice' => ''];
    }
    $db->commit();
    $result = control_finish(
        $catalogId,
        'create-agent',
        ['agent_name' => $name],
        (string) $host['address'],
        (int) $host['control_port'],
        (string) $host['host_id']
    );
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    if (agents_find($database, $name)) {
        audit((int) $me['id'], $me['username'], $database, 'create_agent');
        return ['error' => '', 'notice' => 'Agent ' . $name . ' is recorded.'];
    }
    return ['error' => 'The master did not record the agent.', 'notice' => ''];
}

function agents_delete(array $me): array
{
    $name = trim((string) ($_POST['agent_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $catalogId = (int) $catalogId;
    $game = agents_game($me, $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $database = (string) $game['database_name'];
    if (!agents_find($database, $name)) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $host = agents_chosen_host();
    if ($host === null) {
        return ['error' => 'Choose an agent host that is supervising.', 'notice' => ''];
    }
    $stmt = db()->prepare('SELECT agent_opcode FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['error' => 'That game is not in the catalog.', 'notice' => ''];
    }
    if ($row['agent_opcode'] !== null && $row['agent_opcode'] !== '') {
        return ['error' => 'A request is already recorded for this game.', 'notice' => ''];
    }
    $opcode = 'delete-agent';
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        "UPDATE core.catalog SET agent_opcode = ? WHERE id = ? AND agent_opcode IS NULL
         AND state IN ('ready', 'stopped', 'failed')"
    );
    $stmt->bind_param('si', $opcode, $catalogId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $db->rollback();
        return ['error' => 'That game changed. Look at the row and try again.', 'notice' => ''];
    }
    audit((int) $me['id'], $me['username'], $database, 'delete_agent');
    $db->commit();
    $result = control_finish(
        $catalogId,
        'delete-agent',
        ['agent_name' => $name],
        (string) $host['address'],
        (int) $host['control_port'],
        (string) $host['host_id']
    );
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    if (!agents_find($database, $name)) {
        return ['error' => '', 'notice' => 'Agent ' . $name . ' was removed.'];
    }
    return ['error' => 'The master did not remove the agent.', 'notice' => ''];
}

function agents_profiles(array $roster): array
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
                'SELECT agent_id, agent_name, belief_map FROM ' . forum_qual($database)
                . '.agent_profile'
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
            $found[(int) $profile['agent_id']] = $profile;
        }
        foreach ($rows as $row) {
            $profile = $found[(int) $row['agent_id']] ?? null;
            $out[] = [
                'catalog_id' => (int) $row['catalog_id'],
                'game_name' => (string) $row['game_name'],
                'agent_id' => (int) $row['agent_id'],
                'agent_name' => (string) $row['agent_name'],
                'display_name' => $profile === null
                    ? (string) $row['agent_name']
                    : (string) $profile['agent_name'],
                'belief_map' => $profile === null ? 0 : (int) ($profile['belief_map'] ?? 0),
            ];
        }
    }
    return ['rows' => $out, 'failed' => $failed];
}

function agents_request_opcode(array $me, int $catalogId, string $opcode, string $auditAction, string $database, bool $auditNow = true): ?string
{
    $stmt = db()->prepare('SELECT agent_opcode FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return 'That game is not in the catalog.';
    }
    if ($row['agent_opcode'] !== null && $row['agent_opcode'] !== '') {
        return 'A request is already recorded for this game.';
    }
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        "UPDATE core.catalog SET agent_opcode = ? WHERE id = ? AND agent_opcode IS NULL
         AND state IN ('ready', 'stopped', 'failed')"
    );
    $stmt->bind_param('si', $opcode, $catalogId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        $db->rollback();
        return 'That game changed. Look at the row and try again.';
    }
    $stmt->close();
    if ($auditNow) {
        audit((int) $me['id'], $me['username'], $database, $auditAction);
    }
    $db->commit();
    return null;
}

function agents_save_profile(array $me): array
{
    $keyName = trim((string) ($_POST['agent_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($keyName) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $game = agents_game($me, (int) $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $database = (string) $game['database_name'];
    $agent = agents_find($database, $keyName);
    if (!$agent) {
        return ['error' => 'That agent is not recorded.', 'notice' => ''];
    }
    $display = trim((string) ($_POST['display_name'] ?? ''));
    if (!ident_ok($display)) {
        return ['error' => 'Use a display name that starts with a letter.', 'notice' => ''];
    }
    $belief = (string) ($_POST['belief_map'] ?? '0');
    if ($belief !== '0' && $belief !== '1') {
        return ['error' => 'Belief Map is on or off.', 'notice' => ''];
    }
    $agentId = (int) $agent['id'];
    $flag = (int) $belief;
    $qual = forum_qual($database);
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare('SELECT agent_id FROM ' . $qual . '.agent_profile WHERE agent_id = ?');
    $stmt->bind_param('i', $agentId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existing) {
        $stmt = $db->prepare(
            'UPDATE ' . $qual . '.agent_profile SET agent_name = ?, belief_map = ? WHERE agent_id = ?'
        );
        $stmt->bind_param('sii', $display, $flag, $agentId);
    } else {
        $stmt = $db->prepare(
            'INSERT INTO ' . $qual . '.agent_profile (agent_id, agent_name, belief_map) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('isi', $agentId, $display, $flag);
    }
    $stmt->execute();
    $stmt->close();
    audit((int) $me['id'], $me['username'], $database, 'save_agent_profile');
    $db->commit();
    return ['error' => '', 'notice' => 'Saved the profile for ' . $keyName . '.'];
}
