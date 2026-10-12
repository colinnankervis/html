<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/forum.php';

app_session();
$me = require_user();
forum_messages($me, [
    'qual' => '',
    'path' => '/messages.php',
    'keep' => [],
    'active' => 'messages',
    'game' => '',
]);
