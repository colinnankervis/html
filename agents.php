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
$families = agents_families($games);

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
    $inner .= '<section class="card"><h2>Agent profiles</h2>';
    $inner .= '<p class="context">The recorded name is the key. The display name is what login sends. Changing it does not rename the key. Spawn looks like x:12 y:34.</p>';
    if ($profiles['failed'] && $profiles['rows'] === []) {
        $inner .= '<p>Profiles could not be read.</p>';
    } elseif ($profiles['rows'] === []) {
        $inner .= '<p>Profiles are not on these games yet.</p>';
    } else {
        foreach ($profiles['rows'] as $row) {
            $suffix = (int) $row['catalog_id'] . '_' . (int) $row['agent_id'];
            $inner .= '<h2>' . h($row['game_name']) . ' · ' . h($row['agent_name']) . '</h2>';
            $inner .= agents_form('save_agent_profile');
            $inner .= '<input type="hidden" name="catalog_id" value="' . (int) $row['catalog_id'] . '">';
            $inner .= '<input type="hidden" name="agent_name" value="' . h($row['agent_name']) . '">';
            $inner .= '<div class="field"><label for="agent_display_' . $suffix . '">Display name</label>';
            $inner .= '<input id="agent_display_' . $suffix . '" name="display_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}" value="' . h($row['display_name']) . '"></div>';
            $inner .= '<div class="field"><label for="agent_spawn_' . $suffix . '">Spawn</label>';
            $inner .= '<input id="agent_spawn_' . $suffix . '" name="spawn_location" maxlength="64" pattern="x:-?[0-9]+ y:-?[0-9]+" value="' . h($row['spawn_location']) . '"></div>';
            $inner .= '<button type="submit">Save</button></form>';
        }
    }
    $inner .= '</section>';
}

$inner .= '<section class="card"><h2>Create a family</h2>';
$inner .= '<p class="context">Create and delete wait up to thirty seconds. The name cannot match an agent. The key stays on the game host.</p>';
if ($games === [] || $agentHosts === []) {
    $inner .= '<p>No games are ready, stopped, or failed, or no agent host has registered in the last minute.</p>';
} else {
    $inner .= agents_form('create_family');
    $inner .= '<div class="field"><label for="family_name">Name</label>';
    $inner .= '<input id="family_name" name="family_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}"></div>';
    $inner .= agents_game_select($games, 'family_game');
    $inner .= control_host_select($agentHosts, 'create_family_host');
    $inner .= '<button class="primary" type="submit">Create</button></form>';
}
$inner .= '</section>';

$inner .= '<section class="card"><h2>Families</h2>';
if ($families['failed'] && $families['rows'] === []) {
    $inner .= '<p>Families could not be read.</p>';
} elseif ($families['rows'] === []) {
    $inner .= '<p>No families are recorded.</p>';
} else {
    $inner .= '<table><thead><tr><th>Game</th><th>Id</th><th>Name</th><th>Recorded</th><th></th></tr></thead><tbody>';
    foreach ($families['rows'] as $row) {
        $inner .= '<tr><td>' . h($row['game_name']) . '</td>';
        $inner .= '<td>' . (int) $row['family_id'] . '</td>';
        $inner .= '<td>' . h($row['family_name']) . '</td>';
        $inner .= '<td>' . h(stamp((string) $row['created_at'])) . '</td><td>';
        $inner .= agents_button('delete_family', 'Delete', [
            'catalog_id' => (int) $row['catalog_id'],
            'family_name' => (string) $row['family_name'],
        ], $agentHosts, 'delete_family_host_' . (int) $row['catalog_id'] . '_' . (int) ($row['family_id'] ?? 0));
        $inner .= '</td></tr>';
    }
    $inner .= '</tbody></table>';
}
$inner .= '</section>';

if ($families['rows'] !== []) {
    $inner .= '<section class="card"><h2>Homes and castes</h2>';
    $inner .= '<p class="context">The home base is the family spawn. A caste is not a live unit. A family holds at most 16. One caste, and one actor name, per family.</p>';
    foreach ($families['rows'] as $family) {
        $inner .= agents_family_block($family);
    }
    $inner .= '</section>';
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
            'create_family' => agents_create_family($me),
            'delete_family' => agents_delete_family($me),
            'save_family' => agents_save_family($me),
            'add_family_actor' => agents_add_actor($me),
            'save_family_actor' => agents_save_actor($me),
            'remove_family_actor' => agents_remove_actor($me),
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
    if (agents_family_find($database, $name)) {
        return ['error' => 'That name is already used by a family.', 'notice' => ''];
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
                'SELECT agent_id, spawn_location, agent_name FROM ' . forum_qual($database)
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
                'spawn_location' => $profile === null ? '' : (string) ($profile['spawn_location'] ?? ''),
            ];
        }
    }
    return ['rows' => $out, 'failed' => $failed];
}

function agents_families(array $games): array
{
    $out = [];
    $failed = false;
    foreach ($games as $game) {
        $database = (string) $game['database_name'];
        if (!database_name_ok($database)) {
            continue;
        }
        try {
            $listed = db()->query(
                'SELECT id, family_name, spawn_location, created_at FROM ' . forum_qual($database)
                . '.family ORDER BY family_name'
            )->fetch_all(MYSQLI_ASSOC);
        } catch (mysqli_sql_exception $e) {
            error_log($e->getMessage());
            if (!mysql_absent($e)) {
                $failed = true;
            }
            continue;
        }
        foreach ($listed as $family) {
            $familyId = (int) $family['id'];
            $actors = [];
            $actorsFailed = false;
            try {
                $stmt = db()->prepare(
                    'SELECT id, actor_base, actor_name, caste, singleton FROM ' . forum_qual($database)
                    . '.family_actor WHERE family_id = ? ORDER BY id'
                );
                $stmt->bind_param('i', $familyId);
                $stmt->execute();
                $actors = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
            } catch (mysqli_sql_exception $e) {
                error_log($e->getMessage());
                $actorsFailed = true;
            }
            $out[] = [
                'catalog_id' => (int) $game['id'],
                'game_name' => (string) $game['game_name'],
                'database_name' => $database,
                'family_id' => $familyId,
                'family_name' => (string) $family['family_name'],
                'spawn_location' => (string) ($family['spawn_location'] ?? ''),
                'created_at' => (string) $family['created_at'],
                'actors' => $actors,
                'actors_failed' => $actorsFailed,
            ];
        }
    }
    return ['rows' => $out, 'failed' => $failed];
}

function agents_family_block(array $family): string
{
    $catalogId = (int) $family['catalog_id'];
    $familyId = (int) $family['family_id'];
    $suffix = $catalogId . '_' . $familyId;
    $html = '<h2>' . h((string) $family['game_name']) . ' · ' . h((string) $family['family_name']) . '</h2>';
    $html .= agents_form('save_family');
    $html .= '<input type="hidden" name="catalog_id" value="' . $catalogId . '">';
    $html .= '<input type="hidden" name="family_name" value="' . h((string) $family['family_name']) . '">';
    $html .= '<div class="field"><label for="family_spawn_' . $suffix . '">Spawn</label>';
    $html .= '<input id="family_spawn_' . $suffix . '" name="spawn_location" maxlength="64" pattern="x:-?[0-9]+ y:-?[0-9]+" value="' . h((string) $family['spawn_location']) . '"></div>';
    $html .= '<button type="submit">Save home</button></form>';
    if ($family['actors_failed']) {
        $html .= '<p>Castes could not be read.</p>';
        return $html;
    }
    foreach ($family['actors'] as $actor) {
        $html .= agents_actor_form($family, $actor);
    }
    if (count($family['actors']) >= 16) {
        $html .= '<p>This family already has 16 castes.</p>';
        return $html;
    }
    $html .= '<p class="context">Add a caste</p>';
    $html .= agents_actor_fields($family, null);
    return $html;
}

function agents_actor_form(array $family, array $actor): string
{
    return agents_actor_fields($family, $actor)
        . agents_button('remove_family_actor', 'Remove', [
            'catalog_id' => (int) $family['catalog_id'],
            'family_id' => (int) $family['family_id'],
            'actor_id' => (int) $actor['id'],
        ]);
}

function agents_actor_fields(array $family, ?array $actor): string
{
    $catalogId = (int) $family['catalog_id'];
    $familyId = (int) $family['family_id'];
    $actorId = $actor === null ? 0 : (int) $actor['id'];
    $suffix = $catalogId . '_' . $familyId . '_' . $actorId;
    $action = $actor === null ? 'add_family_actor' : 'save_family_actor';
    $name = $actor === null ? '' : (string) $actor['actor_name'];
    $caste = $actor === null ? '' : (string) $actor['caste'];
    $base = $actor === null ? '' : (string) (int) $actor['actor_base'];
    $one = $actor !== null && (int) $actor['singleton'] === 1;
    $html = agents_form($action);
    $html .= '<input type="hidden" name="catalog_id" value="' . $catalogId . '">';
    $html .= '<input type="hidden" name="family_id" value="' . $familyId . '">';
    if ($actor !== null) {
        $html .= '<input type="hidden" name="actor_id" value="' . $actorId . '">';
    }
    $html .= '<div class="field"><label for="actor_name_' . $suffix . '">Actor name</label>';
    $html .= '<input id="actor_name_' . $suffix . '" name="actor_name" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}" value="' . h($name) . '"></div>';
    $html .= '<div class="field"><label for="caste_' . $suffix . '">Caste</label>';
    $html .= '<input id="caste_' . $suffix . '" name="caste" required maxlength="32" pattern="[A-Za-z][A-Za-z0-9_]{0,31}" value="' . h($caste) . '"></div>';
    $html .= '<div class="field"><label for="base_' . $suffix . '">Actor base</label>';
    $html .= '<input id="base_' . $suffix . '" name="actor_base" required inputmode="numeric" pattern="[1-9][0-9]*" value="' . h($base) . '"></div>';
    $html .= '<div class="field"><label for="one_' . $suffix . '">One of this caste</label>';
    $html .= '<select id="one_' . $suffix . '" name="singleton">';
    $html .= '<option value="0"' . ($one ? '' : ' selected') . '>No</option>';
    $html .= '<option value="1"' . ($one ? ' selected' : '') . '>Yes</option>';
    $html .= '</select></div>';
    $html .= '<button type="submit">' . ($actor === null ? 'Add caste' : 'Save') . '</button></form>';
    return $html;
}

function agents_family_find(string $database, string $name): ?array
{
    if (!database_name_ok($database) || !ident_ok($name)) {
        return null;
    }
    try {
        $stmt = db()->prepare(
            'SELECT id, family_name, created_at FROM ' . forum_qual($database)
            . '.family WHERE family_name = ?'
        );
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        /* 1142: the grant is not applied yet. Create-agent must still work. */
        if (mysql_absent($e) || (int) $e->getCode() === 1142) {
            error_log($e->getMessage());
            return null;
        }
        throw $e;
    }
    return $row ?: null;
}

function agents_family_by_id(string $database, int $id): ?array
{
    if (!database_name_ok($database) || $id < 1) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT id, family_name, spawn_location, created_at FROM ' . forum_qual($database)
        . '.family WHERE id = ?'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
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

function agents_create_family(array $me): array
{
    $name = trim((string) ($_POST['family_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return ['error' => 'Choose a game and a family name.', 'notice' => ''];
    }
    $catalogId = (int) $catalogId;
    $game = agents_game($me, $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return ['error' => 'Choose a game and a family name.', 'notice' => ''];
    }
    $database = (string) $game['database_name'];
    if (agents_find($database, $name)) {
        return ['error' => 'That name is already used by an agent.', 'notice' => ''];
    }
    if (agents_family_find($database, $name)) {
        return ['error' => 'That family is already recorded.', 'notice' => ''];
    }
    $host = agents_chosen_host();
    if ($host === null) {
        return ['error' => 'Choose an agent host that is supervising.', 'notice' => ''];
    }
    $error = agents_request_opcode($me, $catalogId, 'create-family', 'create_family', $database, false);
    if ($error !== null) {
        return ['error' => $error, 'notice' => ''];
    }
    $result = control_finish(
        $catalogId,
        'create-family',
        ['family_name' => $name],
        (string) $host['address'],
        (int) $host['control_port'],
        (string) $host['host_id']
    );
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    $recorded = agents_family_find($database, $name);
    if ($recorded) {
        audit((int) $me['id'], $me['username'], $database, 'create_family');
        return ['error' => '', 'notice' => 'Family ' . $name . ' is recorded as ' . (int) $recorded['id'] . '.'];
    }
    return ['error' => 'The master did not record the family.', 'notice' => ''];
}

function agents_delete_family(array $me): array
{
    $name = trim((string) ($_POST['family_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return ['error' => 'That family is not recorded.', 'notice' => ''];
    }
    $catalogId = (int) $catalogId;
    $game = agents_game($me, $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return ['error' => 'That family is not recorded.', 'notice' => ''];
    }
    $database = (string) $game['database_name'];
    if (!agents_family_find($database, $name)) {
        return ['error' => 'That family is not recorded.', 'notice' => ''];
    }
    $host = agents_chosen_host();
    if ($host === null) {
        return ['error' => 'Choose an agent host that is supervising.', 'notice' => ''];
    }
    $error = agents_request_opcode($me, $catalogId, 'delete-family', 'delete_family', $database);
    if ($error !== null) {
        return ['error' => $error, 'notice' => ''];
    }
    $result = control_finish(
        $catalogId,
        'delete-family',
        ['family_name' => $name],
        (string) $host['address'],
        (int) $host['control_port'],
        (string) $host['host_id']
    );
    if ($result['error'] !== '') {
        return ['error' => $result['error'], 'notice' => ''];
    }
    if (!agents_family_find($database, $name)) {
        return ['error' => '', 'notice' => 'Family ' . $name . ' was removed.'];
    }
    return ['error' => 'The master did not remove the family.', 'notice' => ''];
}

function agents_named_family(array $me): ?array
{
    $name = trim((string) ($_POST['family_name'] ?? ''));
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || $catalogId === false || $catalogId === null || $catalogId < 1) {
        return null;
    }
    $game = agents_game($me, (int) $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return null;
    }
    $family = agents_family_find((string) $game['database_name'], $name);
    if (!$family) {
        return null;
    }
    return ['game' => $game, 'family' => $family, 'name' => $name];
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
    $spawn = profile_spawn((string) ($_POST['spawn_location'] ?? ''));
    if (!$spawn['ok']) {
        return ['error' => 'Use a spawn like x:12 y:34, or leave it blank.', 'notice' => ''];
    }
    $agentId = (int) $agent['id'];
    $place = $spawn['value'];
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
            'UPDATE ' . $qual . '.agent_profile SET spawn_location = ?, agent_name = ? WHERE agent_id = ?'
        );
        $stmt->bind_param('ssi', $place, $display, $agentId);
    } else {
        $stmt = $db->prepare(
            'INSERT INTO ' . $qual . '.agent_profile (agent_id, spawn_location, agent_name) VALUES (?, ?, ?)'
        );
        $stmt->bind_param('iss', $agentId, $place, $display);
    }
    $stmt->execute();
    $stmt->close();
    audit((int) $me['id'], $me['username'], $database, 'save_agent_profile');
    $db->commit();
    return ['error' => '', 'notice' => 'Saved the profile for ' . $keyName . '.'];
}

function agents_save_family(array $me): array
{
    $scoped = agents_named_family($me);
    if (!$scoped) {
        return ['error' => 'That family is not recorded.', 'notice' => ''];
    }
    $spawn = profile_spawn((string) ($_POST['spawn_location'] ?? ''));
    if (!$spawn['ok']) {
        return ['error' => 'Use a spawn like x:12 y:34, or leave it blank.', 'notice' => ''];
    }
    $database = (string) $scoped['game']['database_name'];
    $familyId = (int) $scoped['family']['id'];
    $place = $spawn['value'];
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        'UPDATE ' . forum_qual($database) . '.family SET spawn_location = ? WHERE id = ?'
    );
    $stmt->bind_param('si', $place, $familyId);
    $stmt->execute();
    $stmt->close();
    audit((int) $me['id'], $me['username'], $database, 'save_family_spawn');
    $db->commit();
    return ['error' => '', 'notice' => 'Saved the home for ' . $scoped['name'] . '.'];
}

function agents_family_scope(array $me): ?array
{
    $catalogId = filter_input(INPUT_POST, 'catalog_id', FILTER_VALIDATE_INT);
    $familyId = filter_input(INPUT_POST, 'family_id', FILTER_VALIDATE_INT);
    if ($catalogId === false || $catalogId === null || $catalogId < 1
        || $familyId === false || $familyId === null || $familyId < 1) {
        return null;
    }
    $game = agents_game($me, (int) $catalogId);
    if (!$game || !database_name_ok((string) $game['database_name'])) {
        return null;
    }
    $family = agents_family_by_id((string) $game['database_name'], (int) $familyId);
    if (!$family) {
        return null;
    }
    return ['game' => $game, 'family' => $family];
}

function agents_actor_input(): ?array
{
    $name = trim((string) ($_POST['actor_name'] ?? ''));
    $caste = trim((string) ($_POST['caste'] ?? ''));
    $base = filter_input(INPUT_POST, 'actor_base', FILTER_VALIDATE_INT);
    $singleton = filter_input(INPUT_POST, 'singleton', FILTER_VALIDATE_INT);
    if (!ident_ok($name) || !ident_ok($caste) || $base === false || $base === null || $base < 1) {
        return null;
    }
    if ($singleton !== 0 && $singleton !== 1) {
        return null;
    }
    return [
        'actor_name' => $name,
        'caste' => $caste,
        'actor_base' => (int) $base,
        'singleton' => $singleton,
    ];
}

function agents_actor_row(string $database, int $familyId, int $actorId): ?array
{
    $stmt = db()->prepare(
        'SELECT id, actor_name, caste, actor_base, singleton FROM ' . forum_qual($database)
        . '.family_actor WHERE id = ? AND family_id = ?'
    );
    $stmt->bind_param('ii', $actorId, $familyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function agents_actor_clash(string $database, int $familyId, string $name, string $caste, int $exceptId): ?string
{
    $stmt = db()->prepare(
        'SELECT id, actor_name, caste FROM ' . forum_qual($database)
        . '.family_actor WHERE family_id = ? AND id <> ? AND (actor_name = ? OR caste = ?)'
    );
    $stmt->bind_param('iiss', $familyId, $exceptId, $name, $caste);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as $row) {
        if ((string) $row['caste'] === $caste) {
            return 'That caste is already in this family.';
        }
        if ((string) $row['actor_name'] === $name) {
            return 'That actor name is already in this family.';
        }
    }
    return null;
}

function agents_actor_count(string $database, int $familyId): int
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS n FROM ' . forum_qual($database) . '.family_actor WHERE family_id = ?'
    );
    $stmt->bind_param('i', $familyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['n'] : 0;
}

function agents_add_actor(array $me): array
{
    $scoped = agents_family_scope($me);
    $input = agents_actor_input();
    if (!$scoped || $input === null) {
        return ['error' => 'Use an actor name, a caste, and a base of at least 1.', 'notice' => ''];
    }
    $database = (string) $scoped['game']['database_name'];
    $familyId = (int) $scoped['family']['id'];
    $familyName = (string) $scoped['family']['family_name'];
    $qual = forum_qual($database);
    $db = db();
    $db->begin_transaction();
    try {
        /* Communication denies a login when the roster is above 16. */
        if (agents_actor_count($database, $familyId) >= 16) {
            $db->rollback();
            return ['error' => 'A family holds at most 16 castes.', 'notice' => ''];
        }
        $clash = agents_actor_clash(
            $database,
            $familyId,
            $input['actor_name'],
            $input['caste'],
            0
        );
        if ($clash !== null) {
            $db->rollback();
            return ['error' => $clash, 'notice' => ''];
        }
        $base = $input['actor_base'];
        $actorName = $input['actor_name'];
        $caste = $input['caste'];
        $singleton = $input['singleton'];
        $stmt = $db->prepare(
            'INSERT INTO ' . $qual
            . '.family_actor (family_id, actor_base, actor_name, caste, singleton) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('iissi', $familyId, $base, $actorName, $caste, $singleton);
        $stmt->execute();
        $stmt->close();
        audit((int) $me['id'], $me['username'], $database, 'add_family_actor');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        try {
            $db->rollback();
        } catch (mysqli_sql_exception $ignored) {
        }
        if ((int) $e->getCode() === 1062) {
            return ['error' => 'That caste or actor name is already in this family.', 'notice' => ''];
        }
        throw $e;
    }
    return ['error' => '', 'notice' => 'Added ' . $input['actor_name'] . ' to ' . $familyName . '.'];
}

function agents_save_actor(array $me): array
{
    $scoped = agents_family_scope($me);
    $input = agents_actor_input();
    $actorId = filter_input(INPUT_POST, 'actor_id', FILTER_VALIDATE_INT);
    if (!$scoped || $input === null || $actorId === false || $actorId === null || $actorId < 1) {
        return ['error' => 'Use an actor name, a caste, and a base of at least 1.', 'notice' => ''];
    }
    $actorId = (int) $actorId;
    $database = (string) $scoped['game']['database_name'];
    $familyId = (int) $scoped['family']['id'];
    if (!agents_actor_row($database, $familyId, $actorId)) {
        return ['error' => 'That caste is not in this family.', 'notice' => ''];
    }
    $clash = agents_actor_clash($database, $familyId, $input['actor_name'], $input['caste'], $actorId);
    if ($clash !== null) {
        return ['error' => $clash, 'notice' => ''];
    }
    $base = $input['actor_base'];
    $actorName = $input['actor_name'];
    $caste = $input['caste'];
    $singleton = $input['singleton'];
    $db = db();
    $db->begin_transaction();
    try {
        $stmt = $db->prepare(
            'UPDATE ' . forum_qual($database)
            . '.family_actor SET actor_base = ?, actor_name = ?, caste = ?, singleton = ? WHERE id = ? AND family_id = ?'
        );
        $stmt->bind_param('issiii', $base, $actorName, $caste, $singleton, $actorId, $familyId);
        $stmt->execute();
        $stmt->close();
        audit((int) $me['id'], $me['username'], $database, 'save_family_actor');
        $db->commit();
    } catch (mysqli_sql_exception $e) {
        try {
            $db->rollback();
        } catch (mysqli_sql_exception $ignored) {
        }
        if ((int) $e->getCode() === 1062) {
            return ['error' => 'That caste or actor name is already in this family.', 'notice' => ''];
        }
        throw $e;
    }
    return ['error' => '', 'notice' => 'Saved ' . $actorName . ' in ' . $scoped['family']['family_name'] . '.'];
}

function agents_remove_actor(array $me): array
{
    $scoped = agents_family_scope($me);
    $actorId = filter_input(INPUT_POST, 'actor_id', FILTER_VALIDATE_INT);
    if (!$scoped || $actorId === false || $actorId === null || $actorId < 1) {
        return ['error' => 'That caste is not in this family.', 'notice' => ''];
    }
    $actorId = (int) $actorId;
    $database = (string) $scoped['game']['database_name'];
    $familyId = (int) $scoped['family']['id'];
    $existing = agents_actor_row($database, $familyId, $actorId);
    if (!$existing) {
        return ['error' => 'That caste is not in this family.', 'notice' => ''];
    }
    $db = db();
    $db->begin_transaction();
    $stmt = $db->prepare(
        'DELETE FROM ' . forum_qual($database) . '.family_actor WHERE id = ? AND family_id = ?'
    );
    $stmt->bind_param('ii', $actorId, $familyId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        $db->rollback();
        return ['error' => 'That caste is not in this family.', 'notice' => ''];
    }
    $stmt->close();
    audit((int) $me['id'], $me['username'], $database, 'remove_family_actor');
    $db->commit();
    return [
        'error' => '',
        'notice' => 'Removed ' . $existing['actor_name'] . ' from ' . $scoped['family']['family_name'] . '.',
    ];
}
