<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/../src/UserStore.php';
require_once __DIR__ . '/../src/AuditLogger.php';

$error = null;

if (isset($_GET['logout'])) {
    $logoutUsername = trim((string) ($_SESSION['username'] ?? ''));
    $logoutDisplayName = trim((string) ($_SESSION['full_name'] ?? ''));
    if (($logoutUsername !== '') && (($_SESSION['authenticated'] ?? false) === true)) {
        AuditLogger::logAuth('LOGOUT', $logoutUsername, $logoutDisplayName);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: index.php');
    exit;
}

if (($_SESSION['authenticated'] ?? false) === true) {
    header('Location: dashboard.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    $user = UserStore::verifyCredentials($username, $password);
    if ($user !== null) {
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['full_name'] = $user['display_name'] ?? '';
        $_SESSION['avatar_url'] = $user['avatar_url'] ?? '';
        AuditLogger::logAuth(
            'LOGIN',
            (string) $user['username'],
            (string) ($user['display_name'] ?? '')
        );
        header('Location: dashboard.php');
        exit;
    }

    $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง';
}

$title = 'ระบบ PM Project';
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body>
    <div class="bg-orb orb-a"></div>
    <div class="bg-orb orb-b"></div>

    <main class="page">
        <section class="hero">
            <p class="eyebrow">ระบบงาน PM TEAM</p>
            <h1>เข้าสู่ระบบ</h1>
            <p class="sub">เข้าใช้งานแดชบอร์ดและรายการเครื่องจักร TEAM PM ได้จากจุดเดียว</p>
        </section>

        <section class="container">
            <?php if ($error !== null): ?>
                <p class="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <form method="post" class="login-form">
                <label for="username">ชื่อผู้ใช้</label>
                <input id="username" name="username" type="text" autocomplete="username" required>

                <label for="password">รหัสผ่าน</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>

                <button class="btn" type="submit">เข้าสู่ระบบ</button>
            </form>

        </section>
    </main>
    <script src="assets/js/app.js"></script>
</body>
</html>
