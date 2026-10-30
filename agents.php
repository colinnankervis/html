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
$roster = agents_roster($games);

$inner = '<h1>Agents</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '. The key stays on the game host. This page does not show it.</p>';
if ($error !== '') {
    $inner .= '<p class="notice">' . h($error) . '</p>';
} elseif ($notice !== '') {
    $inner .= '<p class="notice">' . h($notice) . '</p>';
}

$inner .= '<section class="card"><h2>Create an agent</h2>';
$inner .= '<p class="context">Create and delete wait up to thirty seconds. The game can be ready, stopped, or failed.</p>';
if ($games === []) {
    $inner .= '<p>No games are ready, stopped, or failed.</p>';
} else {
    $inner .= agents_form('create_agent');
    $inner .= '<div class="field"><label for="agent_name">Name</label>';
    $inner .= '<input id="agent_name" name="agent_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}"></div>';
    $inner .= agents_game_select($games);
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
        ]);
        $inner .= '</td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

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

function agents_button(string $action, string $label, array $fields): string
{
    $html = agents_form($action);
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . h((string) $name) . '" value="' . h((string) $value) . '">';
    }
    $html .= '<button type="submit">' . h($label) . '</button></form>';
    return $html;
}

function agents_game_select(array $games): string
{
    $html = '<div class="field"><label for="agent_game">Game</label>';
    $html .= '<select id="agent_game" name="catalog_id" required>';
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
    $stmt = db()->prepare('SELECT opcode FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['error' => 'That game is not in the catalog.', 'notice' => ''];
    }
    if ($row['opcode'] !== null && $row['opcode'] !== '') {
        return ['error' => 'A request is already recorded for this game.', 'notice' => ''];
    }
    $opcode = 'create-agent';
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        "UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL
         AND state IN ('ready', 'stopped', 'failed')"
    );
    $stmt->bind_param('si', $opcode, $catalogId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $db->rollback();
        return ['error' => 'That game changed. Look at the row and try again.', 'notice' => ''];
    }
    audit((int) $me['id'], $me['username'], $database, 'create_agent');
    $db->commit();
    $result = control_finish($catalogId, 'create-agent', ['agent_name' => $name]);
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    if (agents_find($database, $name)) {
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
    $stmt = db()->prepare('SELECT opcode FROM core.catalog WHERE id = ?');
    $stmt->bind_param('i', $catalogId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['error' => 'That game is not in the catalog.', 'notice' => ''];
    }
    if ($row['opcode'] !== null && $row['opcode'] !== '') {
        return ['error' => 'A request is already recorded for this game.', 'notice' => ''];
    }
    $opcode = 'delete-agent';
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        "UPDATE core.catalog SET opcode = ? WHERE id = ? AND opcode IS NULL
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
    $result = control_finish($catalogId, 'delete-agent', ['agent_name' => $name]);
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    if (!agents_find($database, $name)) {
        return ['error' => '', 'notice' => 'Agent ' . $name . ' was removed.'];
    }
    return ['error' => 'The master did not remove the agent.', 'notice' => ''];
}
