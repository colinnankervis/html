<?php
declare(strict_types=1);

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'forum.php') {
    http_response_code(404);
    exit;
}

function forum_qual(string $database): string
{
    if (!database_name_ok($database)) {
        throw new InvalidArgumentException('database');
    }
    return '`' . $database . '`';
}

function forum_database_ready(string $database): bool
{
    if (!database_name_ok($database)) {
        return false;
    }
    try {
        db()->query('SELECT 1 FROM `' . $database . '`.board_thread LIMIT 0');
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        return false;
    }
}

function forum_url(string $path, array $keep, array $extra = []): string
{
    $query = $keep;
    foreach ($extra as $key => $value) {
        $query[$key] = $value;
    }
    if ($query === []) {
        return $path;
    }
    return $path . '?' . http_build_query($query);
}

function forum_keep_inputs(array $keep): string
{
    $html = '';
    foreach ($keep as $key => $value) {
        $html .= '<input type="hidden" name="' . h((string) $key) . '" value="' . h((string) $value) . '">';
    }
    return $html;
}

function forum_target(string $qual, string $kind, int $id): string
{
    $prefix = $qual === '' ? '' : trim($qual, '`') . ':';
    return $prefix . $kind . ':' . $id;
}

function forum_users(string $qual): string
{
    return $qual === '' ? 'users' : 'core.users';
}

function forum_table(string $qual, string $table): string
{
    return $qual === '' ? $table : $qual . '.' . $table;
}

function forum_finish(array $me, string $active, string $inner): void
{
    if (is_hx()) {
        echo $inner;
        exit;
    }
    layout_open($me, $active);
    echo $inner;
    layout_close();
    exit;
}

function forum_open_game(array $me): array
{
    $id = filter_input(INPUT_GET, 'game', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        $id = filter_input(INPUT_POST, 'game', FILTER_VALIDATE_INT);
    }
    if ($id === false || $id === null || $id < 1) {
        http_response_code(404);
        forum_finish($me, '', '<h1>Game</h1><p>That game is not in the catalog.</p>');
    }
    $id = (int) $id;
    $stmt = db()->prepare(
        'SELECT id, game_name, database_name, state, opcode FROM core.catalog WHERE id = ?'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $game = $stmt->get_result()->fetch_assoc();
    if (!$game) {
        http_response_code(404);
        forum_finish($me, '', '<h1>Game</h1><p>That game is not in the catalog.</p>');
    }
    if ((int) $me['application_admin'] !== 1) {
        $uid = (int) $me['id'];
        $stmt = db()->prepare(
            'SELECT 1 FROM core.membership
             WHERE user_id = ? AND catalog_id = ? AND member_role = \'master\''
        );
        $stmt->bind_param('ii', $uid, $id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_row()) {
            http_response_code(403);
            forum_finish($me, '', '<h1>' . h($game['game_name']) . '</h1><p>The game master role is required for this game.</p>');
        }
    }
    return $game;
}

function forum_unavailable(array $me, array $game, string $title): void
{
    $inner = '<h1>' . h($title) . '</h1>';
    $inner .= '<p class="context">' . h($game['game_name']) . '</p>';
    $inner .= '<p>This game is in the catalog. Its database is not available yet.</p>';
    forum_finish($me, '', $inner);
}

function forum_scope(array $game, string $path, string $active): array
{
    return [
        'qual' => forum_qual($game['database_name']),
        'path' => $path,
        'keep' => ['game' => (int) $game['id']],
        'active' => $active,
        'game' => $game['game_name'],
    ];
}

function forum_board(array $me, array $scope): void
{
    $qual = $scope['qual'];
    $path = $scope['path'];
    $keep = $scope['keep'];
    $active = $scope['active'];
    $gameLabel = $scope['game'];
    $threads = forum_table($qual, 'board_thread');
    $posts = forum_table($qual, 'board_post');
    $users = forum_users($qual);

    $sort = ($_GET['sort'] ?? '') === 'activity' ? 'activity' : 'created';
    $showNew = isset($_GET['new']);
    $error = '';
    $title = '';
    $body = '';
    $threadId = 0;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $title = trim($_POST['title'] ?? '');
        $body = trim($_POST['body'] ?? '');
        $showNew = true;
        if (!csrf_ok()) {
            http_response_code(403);
            $error = 'The form expired. Try again.';
        } elseif ($title === '' || $body === '') {
            $error = 'A thread needs a title and a post.';
        } elseif (mb_strlen($title) > 255 || mb_strlen($body) > 4000) {
            $error = 'That thread is too long.';
        } else {
            $db = db();
            try {
                $db->begin_transaction();
                $uid = (int) $me['id'];
                $stmt = $db->prepare('INSERT INTO ' . $threads . ' (author_id, title) VALUES (?, ?)');
                $stmt->bind_param('is', $uid, $title);
                $stmt->execute();
                $threadId = (int) $db->insert_id;
                $stmt = $db->prepare('INSERT INTO ' . $posts . ' (thread_id, author_id, body) VALUES (?, ?, ?)');
                $stmt->bind_param('iis', $threadId, $uid, $body);
                $stmt->execute();
                audit($uid, $me['username'], forum_target($qual, 'thread', $threadId), 'post_thread');
                $db->commit();
            } catch (mysqli_sql_exception $e) {
                $db->rollback();
                error_log($e->getMessage());
                $error = 'The thread could not be saved.';
                $threadId = 0;
            }
            if ($error === '' && $threadId > 0) {
                $threadPath = $scope['thread_path'] ?? '';
                if ($threadPath === '') {
                    $threadPath = $path === '/board.php' ? '/thread.php' : '/game-thread.php';
                }
                $next = forum_url($threadPath, $keep, ['id' => $threadId]);
                header('Location: ' . $next, true, 303);
                if (is_hx()) {
                    header('HX-Redirect: ' . $next);
                }
                exit;
            }
        }
    }

    $order = $sort === 'activity'
        ? 'activity_at DESC, t.id DESC'
        : 't.created_at DESC, t.id DESC';
    $sql = 'SELECT t.id, t.title, t.created_at, u.username,
                   COALESCE(MAX(p.created_at), t.created_at) AS activity_at
            FROM ' . $threads . ' t
            JOIN ' . $users . ' u ON u.id = t.author_id
            LEFT JOIN ' . $posts . ' p ON p.thread_id = t.id
            GROUP BY t.id, t.title, t.created_at, u.username
            ORDER BY ' . $order;
    $rows = [];
    try {
        $result = db()->query($sql);
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
        http_response_code(500);
        $rows = null;
    }

    $otherSort = $sort === 'activity' ? 'created' : 'activity';
    $otherLabel = $sort === 'activity' ? 'Sort by creation date' : 'Sort by latest post';
    $sortHref = forum_url($path, $keep, ['sort' => $otherSort]);
    $sortLine = $sort === 'activity' ? 'Sorted by the latest post.' : 'Sorted by creation date.';
    if ($gameLabel !== '') {
        $sortLine = $gameLabel . '. ' . $sortLine;
    }

    $inner = '<h1>Message board</h1>';
    $inner .= '<p class="context">' . h($sortLine) . '</p>';
    $inner .= '<div class="choices">';
    $inner .= '<a href="' . h($sortHref) . '" hx-get="' . h($sortHref) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">' . h($otherLabel) . '</a>';
    if (!$showNew) {
        $newHref = forum_url($path, $keep, ['new' => 1]);
        $inner .= '<a href="' . h($newHref) . '" hx-get="' . h($newHref) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">New thread</a>';
    }
    $inner .= '</div>';

    if ($showNew) {
        $notice = $error === '' ? '' : '<p class="notice">' . h($error) . '</p>';
        $action = forum_url($path, $keep);
        $inner .= '<form class="composer" method="post" action="' . h($action) . '" hx-post="' . h($action) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">';
        $inner .= '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
        $inner .= forum_keep_inputs($keep);
        $inner .= $notice;
        $inner .= '<div class="field"><label for="title">Title</label><input id="title" name="title" maxlength="255" value="' . h($title) . '" required></div>';
        $inner .= '<div class="field"><label for="body">Post</label><textarea id="body" name="body" maxlength="4000" required>' . h($body) . '</textarea></div>';
        $inner .= '<button class="primary" type="submit">Post thread</button>';
        $inner .= '</form>';
    }

    if ($rows === null) {
        $inner .= '<p>The board could not be read.</p>';
    } elseif ($rows === []) {
        $inner .= '<p>No threads yet.</p>';
    } else {
        $threadPath = $scope['thread_path'] ?? ($path === '/board.php' ? '/thread.php' : '/game-thread.php');
        $inner .= '<ul class="threads">';
        foreach ($rows as $thread) {
            $href = forum_url($threadPath, $keep, ['id' => (int) $thread['id']]);
            $when = $sort === 'activity' ? $thread['activity_at'] : $thread['created_at'];
            $inner .= '<li><a href="' . h($href) . '" hx-get="' . h($href) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">'
                . h($thread['title']) . '</a>';
            $inner .= '<span class="meta">' . h($thread['username']) . ' · ' . h(stamp($when)) . '</span></li>';
        }
        $inner .= '</ul>';
    }

    forum_finish($me, $active, $inner);
}

function forum_thread(array $me, array $scope): void
{
    $qual = $scope['qual'];
    $path = $scope['path'];
    $keep = $scope['keep'];
    $active = $scope['active'];
    $gameLabel = $scope['game'];
    $postsTable = forum_table($qual, 'board_post');
    $threads = forum_table($qual, 'board_thread');
    $users = forum_users($qual);

    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id < 1) {
        http_response_code(404);
        forum_finish($me, $active, '<h1>Message board</h1><p>That thread is not on the board.</p>');
    }
    $id = (int) $id;

    $stmt = db()->prepare(
        'SELECT t.id, t.title, t.created_at, u.username
         FROM ' . $threads . ' t
         JOIN ' . $users . ' u ON u.id = t.author_id
         WHERE t.id = ?'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $thread = $stmt->get_result()->fetch_assoc();
    if (!$thread) {
        http_response_code(404);
        forum_finish($me, $active, '<h1>Message board</h1><p>That thread is not on the board.</p>');
    }

    $error = '';
    $draft = '';
    $showReply = isset($_GET['reply']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $draft = trim($_POST['body'] ?? '');
        $showReply = true;
        if (!csrf_ok()) {
            http_response_code(403);
            $error = 'The form expired. Try again.';
        } elseif ($draft === '') {
            $error = 'A reply needs text.';
        } elseif (mb_strlen($draft) > 4000) {
            $error = 'That reply is too long.';
        } else {
            $db = db();
            try {
                $db->begin_transaction();
                $uid = (int) $me['id'];
                $stmt = $db->prepare('INSERT INTO ' . $postsTable . ' (thread_id, author_id, body) VALUES (?, ?, ?)');
                $stmt->bind_param('iis', $id, $uid, $draft);
                $stmt->execute();
                audit($uid, $me['username'], forum_target($qual, 'thread', $id), 'post_reply');
                $db->commit();
                $draft = '';
                $error = '';
                $showReply = false;
            } catch (mysqli_sql_exception $e) {
                $db->rollback();
                error_log($e->getMessage());
                $error = 'The reply could not be saved.';
            }
            if ($error === '' && !is_hx()) {
                header('Location: ' . forum_url($path, $keep, ['id' => $id]), true, 303);
                exit;
            }
        }
    }

    $stmt = db()->prepare(
        'SELECT p.body, p.created_at, u.username
         FROM ' . $postsTable . ' p
         JOIN ' . $users . ' u ON u.id = p.author_id
         WHERE p.thread_id = ?
         ORDER BY p.created_at, p.id'
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $posts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $context = 'Started by ' . $thread['username'] . ' · ' . stamp($thread['created_at']);
    if ($gameLabel !== '') {
        $context = $gameLabel . '. ' . $context;
    }
    $inner = '<h1>' . h($thread['title']) . '</h1>';
    $inner .= '<p class="context">' . h($context) . '</p>';
    if ($gameLabel !== '') {
        $boardPath = $scope['board_path'] ?? '/game-board.php';
        $back = forum_url($boardPath, $keep);
        $inner .= '<div class="choices"><a href="' . h($back) . '" hx-get="' . h($back) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">Board</a></div>';
    }
    if ($posts === []) {
        $inner .= '<p>No posts yet.</p>';
    } else {
        $inner .= '<div class="chain">';
        foreach ($posts as $post) {
            $inner .= '<article class="post"><p class="meta">' . h($post['username']) . ' · ' . h(stamp($post['created_at'])) . '</p>';
            $inner .= '<div class="copy">' . nl2br(h($post['body']), false) . '</div></article>';
        }
        $inner .= '</div>';
    }

    $action = forum_url($path, $keep, ['id' => $id]);
    if ($showReply) {
        $notice = $error === '' ? '' : '<p class="notice">' . h($error) . '</p>';
        $inner .= '<form class="composer" method="post" action="' . h($action) . '" hx-post="' . h($action) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">';
        $inner .= '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
        $inner .= forum_keep_inputs($keep);
        $inner .= $notice;
        $inner .= '<div class="field"><label for="body">Reply</label><textarea id="body" name="body" maxlength="4000" required>' . h($draft) . '</textarea></div>';
        $inner .= '<button class="primary" type="submit">Post reply</button>';
        $inner .= '</form>';
    } else {
        $replyHref = forum_url($path, $keep, ['id' => $id, 'reply' => 1]);
        $inner .= '<div class="choices"><a href="' . h($replyHref) . '" hx-get="' . h($replyHref) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">Reply</a></div>';
    }

    forum_finish($me, $active, $inner);
}

function forum_messages(array $me, array $scope): void
{
    $qual = $scope['qual'];
    $path = $scope['path'];
    $keep = $scope['keep'];
    $active = $scope['active'];
    $gameLabel = $scope['game'];
    $messages = forum_table($qual, 'message');
    $users = forum_users($qual);
    $uid = (int) $me['id'];

    $error = '';
    $notice = '';
    $draft = '';
    $selected = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if ($selected === false || $selected === null || $selected < 1) {
        $selected = 0;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $actionName = $_POST['action'] ?? '';
        if (!csrf_ok()) {
            http_response_code(403);
            $error = 'The form expired. Try again.';
        } elseif ($actionName === 'delete') {
            $messageId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if ($messageId === false || $messageId === null || $messageId < 1) {
                $error = 'That message is not available.';
            } else {
                $db = db();
                try {
                    $db->begin_transaction();
                    $stmt = $db->prepare('DELETE FROM ' . $messages . ' WHERE id = ? AND recipient_id = ?');
                    $stmt->bind_param('ii', $messageId, $uid);
                    $stmt->execute();
                    if ($stmt->affected_rows === 1) {
                        audit($uid, $me['username'], forum_target($qual, 'message', (int) $messageId), 'delete_message');
                        $db->commit();
                        $notice = 'Message deleted.';
                        if ($selected === (int) $messageId) {
                            $selected = 0;
                        }
                    } else {
                        $db->rollback();
                        $error = 'That message is not available.';
                    }
                } catch (mysqli_sql_exception $e) {
                    $db->rollback();
                    error_log($e->getMessage());
                    $error = 'That message could not be deleted.';
                }
            }
        } elseif ($actionName === 'send') {
            $draft = trim($_POST['body'] ?? '');
            $recipient = filter_input(INPUT_POST, 'recipient_id', FILTER_VALIDATE_INT);
            if ($recipient === false || $recipient === null || $recipient < 1 || $recipient === $uid) {
                $error = 'Choose someone else to write to.';
            } elseif ($draft === '') {
                $error = 'A message needs text.';
            } elseif (mb_strlen($draft) > 4000) {
                $error = 'That message is too long.';
            } else {
                $stmt = db()->prepare('SELECT username FROM core.users WHERE id = ?');
                $stmt->bind_param('i', $recipient);
                $stmt->execute();
                $who = $stmt->get_result()->fetch_assoc();
                if (!$who) {
                    $error = 'Choose someone else to write to.';
                } else {
                    $db = db();
                    try {
                        $db->begin_transaction();
                        $stmt = $db->prepare('INSERT INTO ' . $messages . ' (sender_id, recipient_id, body) VALUES (?, ?, ?)');
                        $stmt->bind_param('iis', $uid, $recipient, $draft);
                        $stmt->execute();
                        $messageId = (int) $db->insert_id;
                        audit($uid, $me['username'], forum_target($qual, 'message', $messageId), 'send_message');
                        $db->commit();
                        $notice = 'Sent to ' . $who['username'] . '.';
                        $draft = '';
                    } catch (mysqli_sql_exception $e) {
                        $db->rollback();
                        error_log($e->getMessage());
                        $error = 'The message could not be sent.';
                    }
                }
            }
        }
        if ($error === '' && $notice !== '' && !is_hx()) {
            flash($notice);
            header('Location: ' . forum_url($path, $keep), true, 303);
            exit;
        }
    }

    if ($notice === '') {
        $notice = flash();
    }

    $stmt = db()->prepare(
        'SELECT m.id, m.created_at, u.username
         FROM ' . $messages . ' m
         JOIN ' . $users . ' u ON u.id = m.sender_id
         WHERE m.recipient_id = ?
         ORDER BY m.created_at DESC, m.id DESC'
    );
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $inbox = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $open = null;
    if ($selected > 0) {
        $stmt = db()->prepare(
            'SELECT m.id, m.body, m.created_at, u.username
             FROM ' . $messages . ' m
             JOIN ' . $users . ' u ON u.id = m.sender_id
             WHERE m.id = ? AND m.recipient_id = ?'
        );
        $stmt->bind_param('ii', $selected, $uid);
        $stmt->execute();
        $open = $stmt->get_result()->fetch_assoc() ?: null;
    }

    $stmt = db()->prepare('SELECT id, username FROM core.users WHERE id <> ? ORDER BY username');
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $people = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $detail = '';
    if ($open) {
        $detail .= '<h2>' . h($open['username']) . '</h2>';
        $detail .= '<p class="meta">' . h(stamp($open['created_at'])) . '</p>';
        $detail .= '<div class="copy">' . nl2br(h($open['body']), false) . '</div>';
        $action = forum_url($path, $keep);
        $detail .= '<form method="post" action="' . h($action) . '" hx-post="' . h($action) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">';
        $detail .= '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
        $detail .= forum_keep_inputs($keep);
        $detail .= '<input type="hidden" name="action" value="delete">';
        $detail .= '<input type="hidden" name="id" value="' . (int) $open['id'] . '">';
        $detail .= '<button type="submit">Delete</button></form>';
    } elseif ($selected > 0) {
        $detail .= '<p>That message is not available.</p>';
    } else {
        $detail .= '<p>No message selected.</p>';
    }

    if (is_hx() && hx_target() === 'message-detail') {
        echo $detail;
        exit;
    }

    $list = '';
    if ($inbox === []) {
        $list .= '<p>No messages.</p>';
    } else {
        $list .= '<ul class="threads">';
        foreach ($inbox as $item) {
            $href = forum_url($path, $keep, ['id' => (int) $item['id']]);
            $list .= '<li><a href="' . h($href) . '" hx-get="' . h($href) . '" hx-target="#message-detail" hx-swap="innerHTML settle:150ms">'
                . h($item['username']) . '</a>';
            $list .= '<span class="meta">' . h(stamp($item['created_at'])) . '</span></li>';
        }
        $list .= '</ul>';
    }

    $compose = '';
    if ($people === []) {
        $compose .= '<p>There is no one else to write to.</p>';
    } else {
        $action = forum_url($path, $keep);
        $compose .= '<form method="post" action="' . h($action) . '" hx-post="' . h($action) . '" hx-target="#pane" hx-swap="innerHTML settle:150ms">';
        $compose .= '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
        $compose .= forum_keep_inputs($keep);
        $compose .= '<input type="hidden" name="action" value="send">';
        $compose .= '<div class="field"><label for="recipient_id">To</label><select id="recipient_id" name="recipient_id" required>';
        $compose .= '<option value="">Choose a person</option>';
        foreach ($people as $person) {
            $compose .= '<option value="' . (int) $person['id'] . '">' . h($person['username']) . '</option>';
        }
        $compose .= '</select></div>';
        $compose .= '<div class="field"><label for="body">Message</label><textarea id="body" name="body" maxlength="4000" required>' . h($draft) . '</textarea></div>';
        $compose .= '<button class="primary" type="submit">Send</button></form>';
    }

    $lead = 'Messages sent to you.';
    if ($gameLabel !== '') {
        $lead = $gameLabel . '. Messages sent to you in this game.';
    }
    $inner = '<h1>Private messages</h1>';
    $inner .= '<p class="context">' . h($lead) . '</p>';
    if ($error !== '') {
        $inner .= '<p class="notice">' . h($error) . '</p>';
    } elseif ($notice !== '') {
        $inner .= '<p class="notice">' . h($notice) . '</p>';
    }
    $inner .= '<div class="split">';
    $inner .= '<section class="card" id="message-list"><h2>Inbox</h2>' . $list . '</section>';
    $inner .= '<section class="card" id="message-detail">' . $detail . '</section>';
    $inner .= '</div>';
    $inner .= '<section class="card composer"><h2>Write</h2>' . $compose . '</section>';

    forum_finish($me, $active, $inner);
}
