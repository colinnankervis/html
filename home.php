<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';

app_session();
$me = require_user();
$role = role_name($me);

layout_open($me, 'home');
echo '<h1>' . h($role) . '</h1>';
echo '<p class="context">Signed in as ' . h($me['username']) . '.</p>';
if ((int) $me['application_admin'] === 1) {
    echo '<p class="copy">You can add and delete users, grant roles, and request games from Admin. Logs shows the operator audit and a game\'s logs. Players adds an account to a game. Start, stop, and restart ask the master and wait for the catalog.</p>';
} elseif (manages_players($me)) {
    echo '<p class="copy">Players adds an account to a game you master.</p>';
} else {
    echo '<p class="copy">Your account is signed in. Game membership is read when you join a game.</p>';
}

$mastered = [];
try {
    $uid = (int) $me['id'];
    $stmt = db()->prepare(
        'SELECT c.id, c.game_name
         FROM core.membership m
         JOIN core.catalog c ON c.id = m.catalog_id
         WHERE m.user_id = ? AND m.member_role = \'master\'
         ORDER BY c.game_name'
    );
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $mastered = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} catch (mysqli_sql_exception $e) {
    error_log($e->getMessage());
}
if ($mastered !== []) {
    echo '<h2>Games you master</h2>';
    echo '<ul class="threads">';
    foreach ($mastered as $game) {
        $id = (int) $game['id'];
        echo '<li>' . h($game['game_name']);
        echo '<span class="meta"><a href="/game-board.php?game=' . $id . '">Board</a>';
        echo ' · <a href="/game-messages.php?game=' . $id . '">Messages</a></span></li>';
    }
    echo '</ul>';
}

echo '<div class="choices">';
echo '<a href="/board.php">Message board</a>';
echo '<a href="/messages.php">Private messages</a>';
echo '</div>';
echo '<form class="logout" method="post" action="/logout.php">';
echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
echo '<button type="submit">Log out</button>';
echo '</form>';
layout_close();
