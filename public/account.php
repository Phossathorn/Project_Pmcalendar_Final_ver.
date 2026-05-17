<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../src/UserStore.php';

header('Content-Type: text/html; charset=UTF-8');

$username = trim((string) ($_SESSION['username'] ?? ''));
$user = UserStore::findUser($username);

if ($user === null) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

$accountRole = trim((string) ($user['role'] ?? 'Technician'));
$fullName = trim((string) ($user['display_name'] ?? ''));
$avatarUrl = trim((string) ($user['avatar_url'] ?? ''));
$displayName = $fullName !== '' ? $fullName : $username;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $avatarUrl = trim((string) ($user['avatar_url'] ?? ''));
    $formAction = (string) ($_POST['form_action'] ?? 'save');

    try {
        if ($formAction === 'remove_avatar' && $avatarUrl !== '') {
            deleteAvatarFile($avatarUrl);
            $avatarUrl = '';
        }

        if ($formAction === 'save' && isset($_FILES['avatar_file']) && is_array($_FILES['avatar_file'])) {
            $uploadedAvatar = saveUploadedAvatar($_FILES['avatar_file'], $username, $avatarUrl);
            if ($uploadedAvatar !== null) {
                if ($avatarUrl !== '' && $avatarUrl !== $uploadedAvatar) {
                    deleteAvatarFile($avatarUrl);
                }
                $avatarUrl = $uploadedAvatar;
            }
        }

        UserStore::updateProfile($username, $fullName, $avatarUrl);
        $_SESSION['full_name'] = $fullName;
        $_SESSION['avatar_url'] = $avatarUrl;
        header('Location: account.php?saved=1');
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$_SESSION['role'] = $accountRole;
$_SESSION['full_name'] = $fullName;
$_SESSION['avatar_url'] = $avatarUrl;

$displayName = $fullName !== '' ? $fullName : $username;
$initial = 'U';
if (preg_match('/[\p{L}\p{N}]/u', $displayName, $m) === 1) {
    $initial = strtoupper((string) $m[0]);
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function deleteAvatarFile(string $avatarPath): void
{
    if (preg_match('#^uploads/avatars/[A-Za-z0-9_.-]+$#', $avatarPath) !== 1) {
        return;
    }

    $fullPath = __DIR__ . '/' . str_replace('/', DIRECTORY_SEPARATOR, $avatarPath);
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function saveUploadedAvatar(array $file, string $username, string $currentAvatar): ?string
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException('อัปโหลดรูปโปรไฟล์ไม่สำเร็จ');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('ไม่พบไฟล์อัปโหลดที่ถูกต้อง');
    }

    $fileSize = (int) ($file['size'] ?? 0);
    if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
        throw new RuntimeException('รูปโปรไฟล์ต้องมีขนาดไม่เกิน 5 MB');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = (string) $finfo->file($tmpName);
    $extension = match ($mimeType) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => '',
    };

    if ($extension === '') {
        throw new RuntimeException('รองรับเฉพาะไฟล์ JPG, PNG, GIF และ WEBP');
    }

    $uploadDir = __DIR__ . '/uploads/avatars';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์เก็บรูปโปรไฟล์ได้');
    }

    $safeUsername = preg_replace('/[^A-Za-z0-9_.-]/', '_', $username);
    if (!is_string($safeUsername) || $safeUsername === '') {
        $safeUsername = 'user';
    }

    $newFileName = sprintf('%s_%s.%s', $safeUsername, bin2hex(random_bytes(8)), $extension);
    $targetPath = $uploadDir . '/' . $newFileName;
    if (!move_uploaded_file($tmpName, $targetPath)) {
        throw new RuntimeException('ไม่สามารถบันทึกไฟล์รูปโปรไฟล์ได้');
    }

    return 'uploads/avatars/' . $newFileName;
}

$sidebarCurrentNav = 'account';
$sidebarAccountName = $displayName;
$sidebarAccountPhoto = $avatarUrl;
$sidebarAccountRole = $accountRole;
$sidebarAccountInitial = $initial;
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>จัดการบัญชีผู้ใช้</title>
    <link rel="stylesheet" href="assets/css/account.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/account.css') ?>">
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
                    <p class="eyebrow">ACCOUNT SETTINGS</p>
                    <h1>จัดการบัญชีผู้ใช้</h1>
                    <p class="sub">เปลี่ยนชื่อที่ใช้แสดงในระบบและแนบไฟล์รูปโปรไฟล์ โดย username จะยังใช้สำหรับเข้าสู่ระบบเหมือนเดิม</p>
                </div>
            </header>

            <?php if (isset($_GET['saved'])): ?>
                <section class="panel ok">บันทึกข้อมูลบัญชีเรียบร้อยแล้ว</section>
            <?php endif; ?>

            <?php if ($error !== null): ?>
                <section class="panel" style="border-color:#fecaca;background:#fff1f2;color:#991b1b;"><?= h($error) ?></section>
            <?php endif; ?>

            <section class="panel form-panel">
                <div class="profile-head">
                    <div class="profile-avatar<?= $avatarUrl !== '' ? ' has-image' : '' ?>">
                        <?php if ($avatarUrl !== ''): ?>
                            <img src="<?= h($avatarUrl) ?>" alt="รูปโปรไฟล์">
                        <?php else: ?>
                            <?= h($initial) ?>
                        <?php endif; ?>
                    </div>
                    <div class="profile-meta">
                        <strong><?= h($displayName) ?></strong>
                        <span>@<?= h($username) ?></span>
                    </div>
                </div>

                <form method="post" enctype="multipart/form-data" class="form-grid">
                    <input type="hidden" name="form_action" value="save">
                    <label>
                        <span>Username สำหรับเข้าสู่ระบบ</span>
                        <input type="text" value="<?= h($username) ?>" readonly>
                    </label>

                    <label>
                        <span>ชื่อที่แสดงในระบบ</span>
                        <input id="full_name" name="full_name" type="text" value="<?= h($fullName) ?>" placeholder="เช่น สมชาย ทีม PM">
                    </label>

                    <div class="avatar-upload-row">
                        <label>
                            <span>แนบไฟล์รูปโปรไฟล์</span>
                            <input id="avatar_file" name="avatar_file" type="file" accept=".jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp">
                        </label>
                        <?php if ($avatarUrl !== ''): ?>
                            <button class="avatar-remove-btn" type="submit" name="form_action" value="remove_avatar">ลบรูปโปรไฟล์</button>
                        <?php endif; ?>
                    </div>

                    <div class="actions">
                        <button type="submit">บันทึกข้อมูล</button>
                        <a href="dashboard.php">กลับหน้าแดชบอร์ด</a>
                    </div>
                </form>
            </section>
        </section>
    </div>
</main>
</body>
</html>
