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
    $usernameOk = preg_match('/^[A-Za-z0-9]{1,20}$/', $username) === 1;
    $passwordOk = is_string($password) && $password !== '' && strlen($password) <= 20;
    if (!csrf_ok()) {
        $error = 'The form expired. Try again.';
    } elseif (!$usernameOk || !$passwordOk) {
        $error = 'Those credentials do not match.';
        $username = $usernameOk ? $username : '';
    } else {
        $stmt = db()->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $hash = $row['password_hash'] ?? DUMMY_HASH;
        $ok = password_verify($password, $hash) && $row;
        if (!$ok) {
            if (!$row) {
                audit_denial(null, $username, $username, 'login', 'unknown_user');
            } else {
                audit_denial((int) $row['id'], $username, $username, 'login', 'bad_password');
            }
            $error = 'Those credentials do not match.';
        } else {
            $uid = (int) $row['id'];
            audit($uid, $username, $username, 'login', 'ok', client_ip());
            session_regenerate_id(true);
            $_SESSION['user_id'] = $uid;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            header('Location: /home.php', true, 303);
            exit;
        }
    }
}

if ($error === '') {
    $saved = flash();
    if ($saved !== '') {
        $error = $saved;
    }
}

document_open('gate', true);
echo '<main class="stack">';
echo '<h1>Claimant</h1>';
echo '<p class="context">The lab panel.</p>';
echo '<section class="card">';
echo login_form($error, $username);
echo '</section>';
echo '</main>';
document_close(false);
