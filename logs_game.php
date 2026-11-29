<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';

const LOG_ROWS = 200;
/* PROTO_AGENT_ACTOR_BASE. An agent actor id is this plus agent.id. */
const AGENT_ACTOR_BASE = 2147483648;
/* PROTO_PLAYER_OBJECT_BASE. A body id is this plus the account id. */
const PLAYER_OBJECT_BASE = 4294967296;

app_session();
$me = require_admin();

$gameId = filter_input(INPUT_GET, 'game', FILTER_VALIDATE_INT);
$selected = null;
if ($gameId !== false && $gameId !== null && $gameId >= 1) {
    $stmt = db()->prepare(
        'SELECT id, game_name, database_name FROM core.catalog WHERE id = ?'
    );
    $stmt->bind_param('i', $gameId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row) {
        $selected = $row;
    }
}

$inner = '<h1>Logs</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '.</p>';
$inner .= logs_game_pane($selected);

layout_open($me, 'logs');
echo $inner;
layout_close();

function logs_game_pane(?array $selected): string
{
    if ($selected === null) {
        return '<section class="card"><h2>Game logs</h2><p>That game is not in the catalog.</p></section>';
    }
    $name = (string) $selected['game_name'];
    $database = (string) $selected['database_name'];
    $html = '<h2>' . h($name) . '</h2>';
    $html .= logs_card('Active players', logs_players($database));
    $html .= logs_card('Active agents', logs_agents($database));
    $html .= logs_card('Communication log', logs_communication($database));
    $html .= logs_card('Agent host', logs_host($database));
    $html .= logs_card('Agent log', logs_agent($database));
    $html .= logs_card('Simulation log', logs_simulation($database));
    $html .= logs_card('Simulation trace', logs_trace($database));
    $html .= logs_card('Agent error log', logs_agent_error($database));
    $html .= logs_card('Message log', logs_message($database));
    $html .= logs_card('Admin log', logs_admin($database));
    return $html;
}

function logs_card(string $title, string $body): string
{
    return '<section class="card"><h2>' . h($title) . '</h2>' . $body . '</section>';
}

function logs_qual(string $database): ?string
{
    if (!database_name_ok($database)) {
        return null;
    }
    return forum_qual($database);
}

function logs_target_joins(): string
{
    $body = PLAYER_OBJECT_BASE;
    $agentStart = $body + AGENT_ACTOR_BASE;
    $playerEnd = $agentStart;
    $agentEnd = $body * 2;
    return " LEFT JOIN core.users tu"
        . " ON l.target REGEXP '^[0-9]+$'"
        . " AND CAST(l.target AS UNSIGNED) >= {$body}"
        . " AND CAST(l.target AS UNSIGNED) < {$playerEnd}"
        . " AND tu.id = CAST(l.target AS UNSIGNED) - {$body}"
        . " LEFT JOIN __DB__.agent ta"
        . " ON l.target REGEXP '^[0-9]+$'"
        . " AND CAST(l.target AS UNSIGNED) >= {$agentStart}"
        . " AND CAST(l.target AS UNSIGNED) < {$agentEnd}"
        . " AND ta.id = CAST(l.target AS UNSIGNED) - {$agentStart}";
}

function logs_target_label(?string $target, ?string $username, ?string $agentName, ?string $kind): string
{
    if ($target === null || $target === '') {
        return '';
    }
    if ($username !== null && $username !== '') {
        return $username;
    }
    if ($agentName !== null && $agentName !== '') {
        return $agentName;
    }
    $label = match ($kind ?? '') {
        '51' => 'deer',
        '11' => 'meat',
        '20' => 'hall',
        '30' => 'player',
        '31' => 'dead-player',
        '40' => 'unit',
        '41' => 'dead-unit',
        default => '',
    };
    if ($label !== '' && preg_match('/^[0-9]+$/', $target) === 1) {
        return $label . '-' . $target;
    }
    return $target;
}

function logs_rows(string $database, string $sql): array|string
{
    $qual = logs_qual($database);
    if ($qual === null) {
        return 'That database name is not available.';
    }
    try {
        return db()->query(str_replace('__DB__', $qual, $sql))->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        return 'This log is not available.';
    }
}

function logs_table(array|string $rows, array $columns): string
{
    if (is_string($rows)) {
        return '<p>' . h($rows) . '</p>';
    }
    if ($rows === []) {
        return '<p>No rows.</p>';
    }
    $html = '<div class="scroller"><table><thead><tr>';
    foreach ($columns as $label) {
        $html .= '<th>' . h($label) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach (array_keys($columns) as $key) {
            $html .= '<td>' . h((string) ($row[$key] ?? '')) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div>';
    return $html;
}

function logs_players(string $database): string
{
    // key_hash is not selected. The column grant does not include it.
    $rows = logs_rows(
        $database,
        'SELECT p.id, p.user_id, u.username, p.expires_at, p.non_expiring, p.created_at
         FROM __DB__.active_player p
         LEFT JOIN core.users u ON u.id = p.user_id
         ORDER BY p.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            $rows[$i]['who'] = $row['username'] !== null && $row['username'] !== ''
                ? (string) $row['username']
                : (string) $row['user_id'];
            $rows[$i]['expires'] = $row['expires_at'] === null ? '' : stamp((string) $row['expires_at']);
            $rows[$i]['keeps'] = (int) $row['non_expiring'] === 1 ? 'Yes' : 'No';
            $rows[$i]['when'] = stamp((string) $row['created_at']);
        }
    }
    return logs_table($rows, [
        'who' => 'User',
        'when' => 'Started',
        'keeps' => 'Non-expiring',
        'expires' => 'Expires',
    ]);
}

/* Full host grid, then every caste. An empty slot leaves caste,
 * script, and agent blank. An unplaced caste leaves worker and slot blank.
 * key_hash is not selected.
 */
function logs_host(string $database): string
{
    $slots = logs_rows(
        $database,
        'SELECT w.worker_name, w.slot, w.think_hz, c.display_name, w.script,
                a.agent_name, w.updated_at
         FROM __DB__.worker_slot w
         LEFT JOIN __DB__.caste c ON c.id = w.caste_id
         LEFT JOIN __DB__.agent a ON a.id = c.agent_id
         ORDER BY w.worker_name, w.slot
         LIMIT ' . LOG_ROWS
    );
    if (is_array($slots)) {
        foreach ($slots as $i => $row) {
            $slots[$i]['worker'] = (string) $row['worker_name'];
            $slots[$i]['slot'] = (string) $row['slot'];
            $slots[$i]['rate'] = (string) $row['think_hz'];
            $slots[$i]['caste'] = $row['display_name'] !== null ? (string) $row['display_name'] : '';
            $slots[$i]['script'] = $row['script'] !== null ? (string) $row['script'] : '';
            $slots[$i]['agent'] = $row['agent_name'] !== null && $row['agent_name'] !== ''
                ? (string) $row['agent_name']
                : '';
            $slots[$i]['since'] = stamp((string) $row['updated_at']);
        }
    }
    $castes = logs_rows(
        $database,
        'SELECT c.display_name, c.id, a.agent_name, c.caste_type, c.ordinal, c.think_hz,
                w.worker_name, w.slot
         FROM __DB__.caste c
         JOIN __DB__.agent a ON a.id = c.agent_id
         LEFT JOIN __DB__.worker_slot w ON w.caste_id = c.id
         ORDER BY a.agent_name, c.caste_type, c.ordinal
         LIMIT ' . LOG_ROWS
    );
    if (is_array($castes)) {
        foreach ($castes as $i => $row) {
            $castes[$i]['caste'] = $row['display_name'] !== null ? (string) $row['display_name'] : '';
            $castes[$i]['caste_id'] = (string) $row['id'];
            $castes[$i]['agent'] = $row['agent_name'] !== null && $row['agent_name'] !== ''
                ? (string) $row['agent_name']
                : '';
            $castes[$i]['script'] = (string) $row['caste_type'];
            $castes[$i]['ordinal'] = (string) $row['ordinal'];
            $castes[$i]['rate'] = (string) $row['think_hz'];
            $castes[$i]['worker'] = $row['worker_name'] !== null ? (string) $row['worker_name'] : '';
            $castes[$i]['slot'] = $row['slot'] !== null ? (string) $row['slot'] : '';
        }
    }
    return '<p class="meta">Slots</p>'
        . logs_table($slots, [
            'worker' => 'Worker',
            'slot' => 'Slot',
            'rate' => 'Rate',
            'caste' => 'Caste',
            'script' => 'Script',
            'agent' => 'Agent',
            'since' => 'Since',
        ])
        . '<p class="meta">Castes</p>'
        . logs_table($castes, [
            'caste' => 'Caste',
            'caste_id' => 'Caste id',
            'rate' => 'Rate',
            'agent' => 'Agent',
            'script' => 'Script',
            'ordinal' => 'Ordinal',
            'worker' => 'Worker',
            'slot' => 'Slot',
        ]);
}

/* Occupied worker slots. Empty grid rows are capacity and are omitted.
 * display_name is caste_type-ordinal. key_hash is not selected.
 */
function logs_agents(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT a.agent_name, c.display_name, w.script,
                w.worker_name, w.slot, w.think_hz, w.updated_at
         FROM __DB__.worker_slot w
         JOIN __DB__.caste c ON c.id = w.caste_id
         JOIN __DB__.agent a ON a.id = c.agent_id
         WHERE w.caste_id IS NOT NULL
         ORDER BY w.worker_name, w.slot
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            $rows[$i]['agent'] = $row['agent_name'] !== null && $row['agent_name'] !== ''
                ? (string) $row['agent_name']
                : '';
            $rows[$i]['caste'] = $row['display_name'] !== null ? (string) $row['display_name'] : '';
            $rows[$i]['script'] = $row['script'] !== null ? (string) $row['script'] : '';
            $rows[$i]['worker'] = (string) $row['worker_name'];
            $rows[$i]['slot'] = (string) $row['slot'];
            $rows[$i]['rate'] = (string) $row['think_hz'];
            $rows[$i]['since'] = stamp((string) $row['updated_at']);
        }
    }
    return logs_table($rows, [
        'agent' => 'Agent',
        'caste' => 'Caste',
        'script' => 'Script',
        'worker' => 'Worker',
        'slot' => 'Slot',
        'rate' => 'Rate',
        'since' => 'Since',
    ]);
}

function logs_message(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT event_kind, team_id, detail, created_at
         FROM __DB__.message_log
         ORDER BY id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            $rows[$i]['when'] = stamp((string) $row['created_at']);
            $rows[$i]['team'] = $row['team_id'] === null ? '' : (string) $row['team_id'];
            $rows[$i]['detail'] = $row['detail'] === null ? '' : (string) $row['detail'];
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'event_kind' => 'Kind',
        'team' => 'Team',
        'detail' => 'Detail',
    ]);
}

function logs_agent(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT l.sim_tick, l.generation, l.world_version, l.agent_version, l.event_kind,
                l.agent_id, a.agent_name,
                l.caste_id, c.caste_type, c.ordinal,
                l.actor_id, l.entity_id, l.action, l.command, l.target, l.target_kind,
                tu.username AS target_user, ta.agent_name AS target_agent, l.comment,
                l.outcome, l.created_at, l.sketch_id, l.`cursor`, l.revision,
                l.reject_reason, l.affordance_id, l.request_seq
         FROM __DB__.agent_log l
         LEFT JOIN __DB__.agent a ON a.id = l.agent_id
         LEFT JOIN __DB__.caste c ON c.id = l.caste_id'
        . logs_target_joins() . '
         ORDER BY l.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            if ($row['agent_name'] !== null && $row['agent_name'] !== '') {
                $rows[$i]['agent'] = (string) $row['agent_name'];
            } elseif ($row['agent_id'] === null) {
                $rows[$i]['agent'] = '';
            } else {
                $rows[$i]['agent'] = (string) $row['agent_id'];
            }
            if ($row['caste_type'] !== null && $row['caste_type'] !== ''
                && $row['ordinal'] !== null && (int) $row['ordinal'] >= 1) {
                $rows[$i]['caste'] = (string) $row['caste_type'] . '-'
                    . (string) (int) $row['ordinal'];
            } else {
                $rows[$i]['caste'] = '';
            }
            $rows[$i]['actor_id'] = logs_blank($row['actor_id']);
            $rows[$i]['entity_id'] = logs_blank($row['entity_id']);
            $rows[$i]['command'] = $row['command'] === null ? '' : (string) $row['command'];
            $rows[$i]['target'] = logs_target_label(
                $row['target'] === null ? null : (string) $row['target'],
                $row['target_user'] === null ? null : (string) $row['target_user'],
                $row['target_agent'] === null ? null : (string) $row['target_agent'],
                $row['target_kind'] === null ? null : (string) $row['target_kind']
            );
            $rows[$i]['comment'] = $row['comment'] === null ? '' : (string) $row['comment'];
            $rows[$i]['when'] = stamp((string) $row['created_at']);
            $rows[$i]['tick'] = (string) $row['sim_tick'];
            $rows[$i]['generation'] = (string) $row['generation'];
            $rows[$i]['world_version'] = $row['world_version'] === null ? '' : (string) $row['world_version'];
            $rows[$i]['agent_version'] = $row['agent_version'] === null ? '' : (string) $row['agent_version'];
            $rows[$i]['sketch_id'] = $row['sketch_id'] === null ? '' : (string) $row['sketch_id'];
            $rows[$i]['cursor'] = $row['cursor'] === null ? '' : (string) $row['cursor'];
            $rows[$i]['revision'] = $row['revision'] === null ? '' : (string) $row['revision'];
            $rows[$i]['reject_reason'] = $row['reject_reason'] === null ? '' : (string) $row['reject_reason'];
            $rows[$i]['affordance_id'] = $row['affordance_id'] === null ? '' : (string) $row['affordance_id'];
            $rows[$i]['request_seq'] = $row['request_seq'] === null ? '' : (string) $row['request_seq'];
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'tick' => 'Tick',
        'generation' => 'Gen',
        'world_version' => 'World',
        'agent_version' => 'Ver',
        'agent' => 'Agent',
        'caste' => 'Caste',
        'actor_id' => 'Actor',
        'entity_id' => 'Entity',
        'event_kind' => 'Kind',
        'action' => 'Action',
        'command' => 'Command',
        'target' => 'Target',
        'sketch_id' => 'Sketch',
        'cursor' => 'Cursor',
        'revision' => 'Revision',
        'reject_reason' => 'Reject',
        'affordance_id' => 'Affordance',
        'request_seq' => 'Request',
        'comment' => 'Comment',
        'outcome' => 'Outcome',
    ]);
}

/* Non-decision rows. Actor is the mind and entity is the body.
 * Both stay blank when the row names no unit.
 */
function logs_agent_error(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT l.sim_tick, l.generation, l.world_version, l.agent_version, l.event_kind,
                l.agent_id, a.agent_name,
                l.caste_id, c.caste_type, c.ordinal,
                l.actor_id, l.entity_id, l.action, l.target,
                tu.username AS target_user, ta.agent_name AS target_agent,
                l.comment, l.outcome, l.created_at
         FROM __DB__.agent_error_log l
         LEFT JOIN __DB__.agent a ON a.id = l.agent_id
         LEFT JOIN __DB__.caste c ON c.id = l.caste_id'
        . logs_target_joins() . '
         ORDER BY l.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            if ($row['agent_name'] !== null && $row['agent_name'] !== '') {
                $rows[$i]['agent'] = (string) $row['agent_name'];
            } elseif ($row['agent_id'] === null) {
                $rows[$i]['agent'] = '';
            } else {
                $rows[$i]['agent'] = (string) $row['agent_id'];
            }
            if ($row['caste_type'] !== null && $row['caste_type'] !== ''
                && $row['ordinal'] !== null && (int) $row['ordinal'] >= 1) {
                $rows[$i]['caste'] = (string) $row['caste_type'] . '-'
                    . (string) (int) $row['ordinal'];
            } else {
                $rows[$i]['caste'] = '';
            }
            $rows[$i]['actor_id'] = logs_blank($row['actor_id']);
            $rows[$i]['entity_id'] = logs_blank($row['entity_id']);
            $rows[$i]['target'] = logs_target_label(
                $row['target'] === null ? null : (string) $row['target'],
                $row['target_user'] === null ? null : (string) $row['target_user'],
                $row['target_agent'] === null ? null : (string) $row['target_agent'],
                null
            );
            $rows[$i]['comment'] = $row['comment'] === null ? '' : (string) $row['comment'];
            $rows[$i]['outcome'] = $row['outcome'] === null ? '' : (string) $row['outcome'];
            $rows[$i]['when'] = stamp((string) $row['created_at']);
            $rows[$i]['tick'] = (string) $row['sim_tick'];
            $rows[$i]['generation'] = (string) $row['generation'];
            $rows[$i]['world_version'] = $row['world_version'] === null ? '' : (string) $row['world_version'];
            $rows[$i]['agent_version'] = $row['agent_version'] === null ? '' : (string) $row['agent_version'];
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'tick' => 'Tick',
        'generation' => 'Gen',
        'world_version' => 'World',
        'agent_version' => 'Ver',
        'agent' => 'Agent',
        'caste' => 'Caste',
        'actor_id' => 'Actor',
        'entity_id' => 'Entity',
        'event_kind' => 'Kind',
        'action' => 'Action',
        'target' => 'Target',
        'comment' => 'Comment',
        'outcome' => 'Outcome',
    ]);
}

function logs_name(?string $name, mixed $id): string
{
    if ($name !== null && $name !== '') {
        return $name;
    }
    if ($id === null || $id === '') {
        return '';
    }
    return (string) $id;
}

function logs_communication(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT l.event_kind, l.user_id, u.username, l.agent_id, a.agent_name,
                l.reason, l.ip, l.created_at
         FROM __DB__.communication_log l
         LEFT JOIN core.users u ON u.id = l.user_id
         LEFT JOIN __DB__.agent a ON a.id = l.agent_id
         ORDER BY l.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            $rows[$i]['who'] = logs_name(
                $row['username'] === null ? null : (string) $row['username'],
                $row['user_id']
            );
            $rows[$i]['agent'] = logs_name(
                $row['agent_name'] === null ? null : (string) $row['agent_name'],
                $row['agent_id']
            );
            $rows[$i]['when'] = stamp((string) $row['created_at']);
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'event_kind' => 'Kind',
        'who' => 'User',
        'user_id' => 'User id',
        'agent' => 'Agent',
        'agent_id' => 'Agent id',
        'reason' => 'Reason',
        'ip' => 'IP',
    ]);
}

function logs_simulation(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT l.sim_tick, l.generation, l.world_version, l.event_kind, l.actor_id, u.username,
                a.agent_name, l.entity_id, l.resource_kind, l.action, l.target, l.target_kind,
                tu.username AS target_user, ta.agent_name AS target_agent, l.outcome, l.created_at
         FROM __DB__.simulation_log l
         LEFT JOIN core.users u ON u.id = l.actor_id
         LEFT JOIN __DB__.agent a
           ON l.actor_id >= ' . AGENT_ACTOR_BASE . '
          AND l.actor_id < ' . (AGENT_ACTOR_BASE * 2) . '
          AND a.id = l.actor_id - ' . AGENT_ACTOR_BASE
        . logs_target_joins() . '
         ORDER BY l.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            if ($row['username'] !== null && $row['username'] !== '') {
                $rows[$i]['who'] = (string) $row['username'];
            } elseif ($row['agent_name'] !== null && $row['agent_name'] !== '') {
                $rows[$i]['who'] = (string) $row['agent_name'];
            } elseif ($row['actor_id'] === null) {
                $rows[$i]['who'] = '';
            } else {
                $rows[$i]['who'] = (string) $row['actor_id'];
            }
            $rows[$i]['entity_id'] = logs_blank($row['entity_id']);
            $rows[$i]['resource_kind'] = logs_blank($row['resource_kind']);
            $rows[$i]['target'] = logs_target_label(
                $row['target'] === null ? null : (string) $row['target'],
                $row['target_user'] === null ? null : (string) $row['target_user'],
                $row['target_agent'] === null ? null : (string) $row['target_agent'],
                $row['target_kind'] === null ? null : (string) $row['target_kind']
            );
            $rows[$i]['when'] = stamp((string) $row['created_at']);
            $rows[$i]['tick'] = (string) $row['sim_tick'];
            $rows[$i]['generation'] = logs_blank($row['generation']);
            $rows[$i]['world_version'] = (string) $row['world_version'];
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'tick' => 'Tick',
        'generation' => 'Generation',
        'world_version' => 'World',
        'who' => 'Actor',
        'entity_id' => 'Entity',
        'resource_kind' => 'Resource',
        'action' => 'Action',
        'target' => 'Target',
        'event_kind' => 'Kind',
        'outcome' => 'Outcome',
    ]);
}

function logs_blank(mixed $value): string
{
    return $value === null ? '' : (string) $value;
}

function logs_pause_ms(mixed $ns): string
{
    if ($ns === null || $ns === '') {
        return '';
    }
    $text = number_format(((float) $ns) / 1000000, 3, '.', '');
    $text = rtrim(rtrim($text, '0'), '.');
    return $text === '' ? '0' : $text;
}

function logs_admin(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT process_name, region_name, current_occ, max_occ, threshold_pct,
                gc_count, gc_pause_ns, gc_tasks, gc_mailbox_full, gc_bytes, logged_at
         FROM __DB__.admin_log
         ORDER BY logged_at DESC, id DESC
         LIMIT 50'
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            $rows[$i]['when'] = stamp((string) $row['logged_at']);
            $rows[$i]['process_name'] = (string) $row['process_name'];
            $rows[$i]['region_name'] = (string) $row['region_name'];
            $rows[$i]['current_occ'] = logs_blank($row['current_occ']);
            $rows[$i]['max_occ'] = logs_blank($row['max_occ']);
            $rows[$i]['threshold_pct'] = logs_blank($row['threshold_pct']);
            $rows[$i]['gc_count'] = logs_blank($row['gc_count']);
            $rows[$i]['pause_ms'] = logs_pause_ms($row['gc_pause_ns']);
            $rows[$i]['gc_tasks'] = logs_blank($row['gc_tasks']);
            $rows[$i]['gc_mailbox_full'] = logs_blank($row['gc_mailbox_full']);
            $rows[$i]['gc_bytes'] = logs_blank($row['gc_bytes']);
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'process_name' => 'Process',
        'region_name' => 'Region',
        'current_occ' => 'Current',
        'max_occ' => 'Max',
        'threshold_pct' => 'Threshold',
        'gc_count' => 'Collections',
        'pause_ms' => 'Pause ms',
        'gc_tasks' => 'Tasks',
        'gc_mailbox_full' => 'Mailbox',
        'gc_bytes' => 'Bytes',
    ]);
}

function logs_trace(string $database): string
{
    $rows = logs_rows(
        $database,
        'SELECT l.sim_tick, l.generation, l.world_version, l.event_kind, l.actor_id, u.username,
                a.agent_name, l.entity_id, l.resource_kind, l.action, l.target, l.target_kind,
                tu.username AS target_user, ta.agent_name AS target_agent, l.outcome, l.log_rank,
                l.created_at
         FROM __DB__.simulation_trace l
         LEFT JOIN core.users u ON u.id = l.actor_id
         LEFT JOIN __DB__.agent a
           ON l.actor_id >= ' . AGENT_ACTOR_BASE . '
          AND l.actor_id < ' . (AGENT_ACTOR_BASE * 2) . '
          AND a.id = l.actor_id - ' . AGENT_ACTOR_BASE
        . logs_target_joins() . '
         ORDER BY l.id DESC
         LIMIT ' . LOG_ROWS
    );
    if (is_array($rows)) {
        foreach ($rows as $i => $row) {
            if ($row['username'] !== null && $row['username'] !== '') {
                $rows[$i]['who'] = (string) $row['username'];
            } elseif ($row['agent_name'] !== null && $row['agent_name'] !== '') {
                $rows[$i]['who'] = (string) $row['agent_name'];
            } elseif ($row['actor_id'] === null) {
                $rows[$i]['who'] = '';
            } else {
                $rows[$i]['who'] = (string) $row['actor_id'];
            }
            $rows[$i]['entity_id'] = logs_blank($row['entity_id']);
            $rows[$i]['resource_kind'] = logs_blank($row['resource_kind']);
            $rows[$i]['target'] = logs_target_label(
                $row['target'] === null ? null : (string) $row['target'],
                $row['target_user'] === null ? null : (string) $row['target_user'],
                $row['target_agent'] === null ? null : (string) $row['target_agent'],
                $row['target_kind'] === null ? null : (string) $row['target_kind']
            );
            $rows[$i]['when'] = stamp((string) $row['created_at']);
            $rows[$i]['tick'] = (string) $row['sim_tick'];
            $rows[$i]['generation'] = logs_blank($row['generation']);
            $rows[$i]['world_version'] = (string) $row['world_version'];
            $rows[$i]['log_rank'] = (string) $row['log_rank'];
        }
    }
    return logs_table($rows, [
        'when' => 'When',
        'tick' => 'Tick',
        'generation' => 'Generation',
        'world_version' => 'World',
        'who' => 'Actor',
        'entity_id' => 'Entity',
        'resource_kind' => 'Resource',
        'action' => 'Action',
        'target' => 'Target',
        'event_kind' => 'Kind',
        'outcome' => 'Outcome',
        'log_rank' => 'Rank',
    ]);
}
