<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';

app_session();

if (current_user()) {
    header('Location: /home.php', true, 303);
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';
    $pair = password_pair_error(is_string($password) ? $password : '', is_string($confirm) ? $confirm : '');
    if (!csrf_ok()) {
        $error = 'The form expired. Try again.';
    } elseif (!username_ok($username)) {
        $error = 'Usernames are letters and digits, at most 20 characters.';
        $username = '';
    } elseif ($pair !== '') {
        $error = $pair;
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $db = db();
        try {
            $db->begin_transaction();
            $stmt = $db->prepare('INSERT INTO core.users (username, password_hash) VALUES (?, ?)');
            $stmt->bind_param('ss', $username, $hash);
            $stmt->execute();
            $uid = (int) $db->insert_id;
            audit($uid, $username, $username, 'signup');
            $db->commit();
            flash('Account created. Sign in.');
            header('Location: /enter.php', true, 303);
            exit;
        } catch (mysqli_sql_exception $e) {
            $db->rollback();
            if ((int) $e->getCode() === 1062) {
                $error = 'That username is already in use.';
            } else {
                error_log($e->getMessage());
                $error = 'The account could not be created.';
            }
        }
    }
}

$notice = $error === '' ? '' : '<p class="notice">' . h($error) . '</p>';
document_open('gate', true);
echo '<main class="stack">';
echo '<h1>Claimant</h1>';
echo '<p class="context">The lab panel.</p>';
echo '<section class="card">';
echo '<h2>Sign up</h2>';
echo '<p class="context">Create a panel account.</p>';
echo $notice;
echo '<form method="post" action="/signup.php">';
echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
echo '<div class="field"><label for="username">Username</label>';
echo '<input id="username" name="username" maxlength="20" autocomplete="username" value="' . h($username) . '" required></div>';
echo '<div class="field"><label for="password">Password</label>';
echo '<input id="password" name="password" type="password" maxlength="20" autocomplete="new-password" required></div>';
echo '<div class="field"><label for="confirm">Password again</label>';
echo '<input id="confirm" name="confirm" type="password" maxlength="20" autocomplete="new-password" required></div>';
echo '<div class="choices"><button class="primary" type="submit">Create account</button>';
echo '<a href="/enter.php">Sign in</a></div>';
echo '</form></section>';
echo running_games_section();
echo '</main>';
document_close(false);
