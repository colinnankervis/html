<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';

app_session();
$me = require_user();
$game = forum_open_game($me);
if (!forum_database_ready($game['database_name'])) {
    forum_unavailable($me, $game, 'Message board');
}
$scope = forum_scope($game, '/game-board.php', '');
$scope['thread_path'] = '/game-thread.php';
forum_board($me, $scope);
