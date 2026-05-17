<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/../src/UserStore.php';

$sessionRole = trim((string) ($_SESSION['role'] ?? ''));
if ($sessionRole === '') {
    $sessionUser = UserStore::findUser((string) ($_SESSION['username'] ?? ''));
    $sessionRole = $sessionUser['role'] ?? 'Technician';
    $_SESSION['role'] = $sessionRole;
}
if ($sessionRole !== 'admin') {
    header('Location: dashboard.php');
    exit;
}

$accountName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'ผู้ใช้งาน'));
$accountPhoto = trim((string) ($_SESSION['avatar_url'] ?? ''));
$accountRole = $sessionRole;
$accountInitial = 'U';
if (preg_match('/[\p{L}\p{N}]/u', $accountName, $m) === 1) {
    $accountInitial = strtoupper((string) $m[0]);
}

$message = null;
$error = null;
$roles = UserStore::ROLES;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create') {
            $username = (string) ($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $role = (string) ($_POST['role'] ?? '');

            UserStore::createUser($username, $password, $role);
            $message = 'เพิ่มผู้ใช้งานเรียบร้อยแล้ว';
        } elseif ($action === 'update') {
            $username = (string) ($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $role = (string) ($_POST['role'] ?? '');
            $newPassword = trim($password) === '' ? null : $password;

            UserStore::updateUser($username, $newPassword, $role);
            if (hash_equals((string) ($_SESSION['username'] ?? ''), trim($username))) {
                $_SESSION['role'] = $role;
            }
            $message = 'อัปเดตข้อมูลผู้ใช้งานเรียบร้อยแล้ว';
        } elseif ($action === 'delete') {
            $username = trim((string) ($_POST['username'] ?? ''));
            if (hash_equals((string) ($_SESSION['username'] ?? ''), $username)) {
                throw new RuntimeException('ไม่สามารถลบบัญชีที่กำลังใช้งานอยู่ได้');
            }

            UserStore::deleteUser($username);
            $message = 'ลบผู้ใช้งานเรียบร้อยแล้ว';
        } else {
            $error = 'คำสั่งไม่ถูกต้อง';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$users = UserStore::listUsers();

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$sidebarCurrentNav = 'user_management';
$sidebarAccountName = $accountName;
$sidebarAccountPhoto = $accountPhoto;
$sidebarAccountRole = $accountRole;
$sidebarAccountInitial = $accountInitial;
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>USER MANAGEMENT</title>
    <link rel="stylesheet" href="assets/css/user_management.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/user_management.css') ?>">
</head>
<body>
<div class="bg-shape shape-a"></div>
<div class="bg-shape shape-b"></div>

<main class="page">
    <div class="page-shell">
        <?php require __DIR__ . '/includes/sidebar.php'; ?>

        <section class="content-area">
            <header class="hero">
                <div class="hero-main">
                    <p class="eyebrow">ADMIN CONSOLE</p>
                    <h1>USER MANAGEMENT</h1>
                    <p class="sub">เพิ่มบัญชีใหม่ ปรับสิทธิ์การใช้งาน และดูแลความปลอดภัยของทีม PM</p>
                </div>
            </header>

            <?php if ($message !== null): ?>
                <section class="panel msg"><?= h($message) ?></section>
            <?php endif; ?>
            <?php if ($error !== null): ?>
                <section class="panel err"><?= h($error) ?></section>
            <?php endif; ?>

            <section class="grid">
                <article class="panel">
                    <h2>เพิ่มผู้ใช้งานใหม่</h2>
                    <p class="note">กำหนดสิทธิ์ได้ 3 ระดับ: <strong>Technician</strong>, <strong>admin</strong>, <strong>Manager</strong></p>
                    <form method="post" class="create-form">
                        <input type="hidden" name="action" value="create">
                        <label for="create_username">ชื่อผู้ใช้งาน</label>
                        <input id="create_username" name="username" type="text" required placeholder="เช่น tech01">

                        <label for="create_password">รหัสผ่าน</label>
                        <input id="create_password" name="password" type="password" required>

                        <label for="create_role">สิทธิ์การใช้งาน</label>
                        <select id="create_role" name="role" required>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?= h($role) ?>"<?= $role === 'Technician' ? ' selected' : '' ?>><?= h($role) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <button type="submit">เพิ่มผู้ใช้งาน</button>
                    </form>
                </article>

                <article class="panel">
                    <h2>รายการผู้ใช้งาน</h2>
                    <p class="note">ช่องรหัสผ่านเว้นว่างได้ ถ้าไม่ต้องการเปลี่ยนรหัสผ่าน</p>
                    <div class="table-wrap">
                        <table>
                            <thead>
                            <tr>
                                <th>ผู้ใช้งาน</th>
                                <th>สิทธิ์</th>
                                <th>แก้ไข</th>
                                <th>ลบ</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($users as $user): ?>
                                <tr>
                                    <td>
                                        <strong><?= h($user['username']) ?></strong>
                                        <?php if (hash_equals((string) ($_SESSION['username'] ?? ''), $user['username'])): ?>
                                            <div class="small">(บัญชีที่กำลังใช้งาน)</div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="role-chip"><?= h($user['role']) ?></span></td>
                                    <td>
                                        <form method="post" class="inline-form">
                                            <input type="hidden" name="action" value="update">
                                            <input type="hidden" name="username" value="<?= h($user['username']) ?>">
                                            <input name="password" type="password" placeholder="รหัสผ่านใหม่ (ถ้ามี)">
                                            <select name="role">
                                                <?php foreach ($roles as $role): ?>
                                                    <option value="<?= h($role) ?>"<?= $user['role'] === $role ? ' selected' : '' ?>><?= h($role) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit">บันทึก</button>
                                        </form>
                                    </td>
                                    <td>
                                        <form method="post">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="username" value="<?= h($user['username']) ?>">
                                            <button class="danger" type="submit" <?= hash_equals((string) ($_SESSION['username'] ?? ''), $user['username']) ? 'disabled' : '' ?>>ลบผู้ใช้</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </article>
            </section>
        </section>
    </div>
</main>
</body>
</html>


