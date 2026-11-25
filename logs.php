<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/control.php';

const LOG_ROWS = 200;

app_session();
$me = require_admin();
$actor = (int) $me['id'];

$hosts = db()->query(
    'SELECT host_id, display_name, address, control_port,
            core_daemons_supervise, agent_supervise,
            (heartbeat IS NOT NULL
             AND heartbeat > UTC_TIMESTAMP() - INTERVAL 1 MINUTE) AS fresh,
            heartbeat
     FROM core.hosts
     ORDER BY display_name, host_id'
)->fetch_all(MYSQLI_ASSOC);

$games = db()->query(
    'SELECT c.id, c.game_name, c.database_name, c.state, c.agent_state,
            h.address, h.control_port
     FROM core.catalog c
     LEFT JOIN core.hosts h ON h.host_id = c.host_id
     ORDER BY c.game_name, c.id'
)->fetch_all(MYSQLI_ASSOC);

$inner = '<h1>Logs</h1>';
$inner .= '<p class="context">Signed in as ' . h($me['username']) . '.</p>';
$inner .= logs_host_cards($hosts);
$inner .= logs_audit_card();
$inner .= logs_game_cards($games, $actor);

layout_open($me, 'logs');
echo $inner;
layout_close();

function logs_host_role(array $host): string
{
    $core = (int) $host['core_daemons_supervise'] === 1;
    $agent = (int) $host['agent_supervise'] === 1;
    if ($core && $agent) {
        return 'both';
    }
    if ($core) {
        return 'games';
    }
    if ($agent) {
        return 'agents';
    }
    return 'neither';
}

function logs_host_cards(array $hosts): string
{
    if ($hosts === []) {
        return '<section class="card"><h2>Game hosts</h2><p>No game hosts are registered.</p></section>';
    }
    $html = '';
    foreach ($hosts as $host) {
        $html .= '<section class="card"><h2>' . h((string) $host['display_name']) . '</h2>';
        $html .= '<p>' . h((string) $host['address']) . ':' . h((string) $host['control_port']) . '</p>';
        $html .= '<p>' . h(logs_host_role($host)) . '</p>';
        if ((int) $host['fresh'] === 1) {
            $html .= '<p>running</p>';
        } elseif ($host['heartbeat'] === null || $host['heartbeat'] === '') {
            $html .= '<p>last seen</p>';
        } else {
            $html .= '<p>last seen ' . h(stamp((string) $host['heartbeat'])) . '</p>';
        }
        $html .= '</section>';
    }
    return $html;
}

function logs_audit_card(): string
{
    $html = '<section class="card"><h2>Operator audit</h2>';
    try {
        $rows = db()->query(
            'SELECT actor, target, action, outcome, ip, created_at
             FROM core.operator_audit
             ORDER BY id DESC
             LIMIT ' . LOG_ROWS
        )->fetch_all(MYSQLI_ASSOC);
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        return $html . '<p>The operator audit could not be read.</p></section>';
    }
    if ($rows === []) {
        return $html . '<p>No audit rows.</p></section>';
    }
    $html .= '<div class="scroller"><table><thead><tr>';
    $html .= '<th>When</th><th>Actor</th><th>Action</th><th>Outcome</th><th>Target</th><th>IP</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr><td>' . h(stamp((string) $row['created_at'])) . '</td>';
        $html .= '<td>' . h((string) $row['actor']) . '</td>';
        $html .= '<td>' . h((string) $row['action']) . '</td>';
        $html .= '<td>' . h((string) $row['outcome']) . '</td>';
        $html .= '<td>' . h((string) $row['target']) . '</td>';
        $html .= '<td>' . h($row['ip'] === null ? '' : (string) $row['ip']) . '</td></tr>';
    }
    $html .= '</tbody></table></div></section>';
    return $html;
}

/* Null when the game database cannot be read. Zero is a real count. */
function logs_count(string $database, string $sql): ?int
{
    if (!database_name_ok($database)) {
        return null;
    }
    try {
        $row = db()->query(str_replace('__DB__', '`' . $database . '`', $sql))->fetch_row();
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        return null;
    }
    if ($row === null || $row === false || !isset($row[0])) {
        return null;
    }
    return (int) $row[0];
}

function logs_game_cards(array $games, int $actor): string
{
    if ($games === []) {
        return '<section class="card"><h2>Games</h2><p>No games are in the catalog.</p></section>';
    }
    $html = '';
    foreach ($games as $game) {
        $id = (int) $game['id'];
        $name = (string) $game['game_name'];
        $html .= '<section class="card"><h2>' . h($name) . '</h2>';
        $html .= '<p>Game ' . h((string) $game['state']) . '</p>';
        $html .= '<p>Agent ' . h((string) $game['agent_state']) . '</p>';
        $database = (string) $game['database_name'];
        $players = logs_count($database, 'SELECT COUNT(id) FROM __DB__.active_player');
        $agents = logs_count(
            $database,
            'SELECT COUNT(*) FROM __DB__.worker_slot WHERE caste_id IS NOT NULL'
        );
        if ($players !== null) {
            $html .= '<p>Players ' . h((string) $players) . '</p>';
        }
        if ($agents !== null) {
            $html .= '<p>Agents ' . h((string) $agents) . '</p>';
        }
        $text = null;
        $address = $game['address'];
        $port = $game['control_port'];
        if (is_string($address) && $address !== '' && $port !== null && $port !== '') {
            $text = control_read_config($id, $address, (int) $port, $actor);
        }
        if ($text === null) {
            $html .= '<p>The configuration could not be read.</p>';
        } else {
            $html .= '<pre>' . h($text) . '</pre>';
        }
        $html .= '<p><a href="/logs_game.php?game=' . $id . '">Show ' . h($name) . ' logs</a></p>';
        $html .= '</section>';
    }
    return $html;
}
