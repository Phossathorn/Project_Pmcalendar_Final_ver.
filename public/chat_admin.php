<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/../src/UserStore.php';

$accountName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
$accountPhoto = trim((string) ($_SESSION['avatar_url'] ?? ''));
$accountRole = trim((string) ($_SESSION['role'] ?? ''));
if ($accountRole === '') {
    $user = UserStore::findUser((string) ($_SESSION['username'] ?? ''));
    $accountRole = $user['role'] ?? 'Technician';
    $_SESSION['role'] = $accountRole;
}
$accountInitial = 'U';
if (preg_match('/[\p{L}\p{N}]/u', $accountName, $m) === 1) {
    $accountInitial = strtoupper((string) $m[0]);
}

header('Content-Type: text/html; charset=UTF-8');

$dsn = 'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4';
$dbUser = 'root';
$dbPass = '';

$error = null;
$cancelRequestCount = 0;
$rows = [];
$q = trim((string) ($_GET['q'] ?? ''));
$message = null;

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function dtLabel(?string $value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return '-';
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw);
    if (!$dt instanceof DateTimeImmutable) {
        return $raw;
    }
    return $dt->format('d/m/Y H:i');
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS pm_task_messages (
    message_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    schedule_id BIGINT UNSIGNED NOT NULL,
    sender_username VARCHAR(120) NOT NULL,
    sender_display_name VARCHAR(180) NOT NULL DEFAULT '',
    sender_role VARCHAR(60) NOT NULL DEFAULT '',
    message_text TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_task_messages_schedule (schedule_id),
    KEY idx_task_messages_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
    );

    $cancelRequestCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM pm_records_v2 WHERE action_status = 'CANCEL_REQUESTED'"
    )->fetchColumn();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['form_action'] ?? '') === 'send_chat_admin') {
        $scheduleId = (int) ($_POST['schedule_id'] ?? 0);
        $chatText = trim((string) ($_POST['chat_text'] ?? ''));
        if ($scheduleId <= 0) {
            throw new RuntimeException('Invalid schedule id.');
        }
        if ($chatText === '') {
            throw new RuntimeException('Please enter a message before sending.');
        }
        if (mb_strlen($chatText) > 1000) {
            throw new RuntimeException('Message too long (max 1000 characters).');
        }

        $insertMessage = $pdo->prepare(
            'INSERT INTO pm_task_messages
                (schedule_id, sender_username, sender_display_name, sender_role, message_text)
             VALUES
                (:schedule_id, :sender_username, :sender_display_name, :sender_role, :message_text)'
        );
        $insertMessage->execute([
            'schedule_id' => $scheduleId,
            'sender_username' => (string) ($_SESSION['username'] ?? 'unknown'),
            'sender_display_name' => $accountName,
            'sender_role' => $accountRole,
            'message_text' => $chatText,
        ]);
        $message = 'Message sent.';
    }

    $sql = 'SELECT
                latest.schedule_id,
                latest.total_messages,
                latest.last_created_at,
                msg.message_text,
                msg.sender_username,
                msg.sender_display_name,
                msg.sender_role,
                s.plan_year,
                s.plan_month,
                m.machine_code,
                m.machine_name
            FROM (
                SELECT schedule_id, MAX(message_id) AS last_message_id, COUNT(*) AS total_messages, MAX(created_at) AS last_created_at
                FROM pm_task_messages
                GROUP BY schedule_id
            ) latest
            JOIN pm_task_messages msg ON msg.message_id = latest.last_message_id
            LEFT JOIN pm_schedules s ON s.schedule_id = latest.schedule_id
            LEFT JOIN pm_programs pg ON pg.program_id = s.program_id
            LEFT JOIN machines m ON m.machine_id = pg.machine_id
            WHERE 1=1';
    $params = [];

    if ($q !== '') {
        $sql .= ' AND (
            m.machine_code LIKE :q
            OR m.machine_name LIKE :q
            OR msg.sender_username LIKE :q
            OR msg.sender_display_name LIKE :q
            OR msg.message_text LIKE :q
        )';
        $params['q'] = '%' . $q . '%';
    }

    $sql .= ' ORDER BY latest.last_created_at DESC LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$sidebarCurrentNav = 'chat_admin';
$sidebarAccountName = $accountName;
$sidebarAccountPhoto = $accountPhoto;
$sidebarAccountRole = $accountRole;
$sidebarAccountInitial = $accountInitial;
$sidebarCancelRequestCount = $cancelRequestCount;
?>
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CHAT ADMIN</title>
    <link rel="stylesheet" href="assets/css/calenda.css?v=<?= (int) filemtime(__DIR__ . '/assets/css/calenda.css') ?>">
</head>
<body>
    <div class="bg-orb orb-a"></div>
    <div class="bg-orb orb-b"></div>
    <main class="page">
        <div class="page-shell">
            <?php require __DIR__ . '/includes/sidebar.php'; ?>
            <section class="content-area">
                <header class="hero">
                    <div class="hero-main">
                        <p class="eyebrow">PM TEAM</p>
                        <h1>CHAT ADMIN</h1>
                        <p class="sub">Open a task conversation and continue chat with admin in PM Task.</p>
                    </div>
                </header>

                <?php if ($error !== null): ?>
                    <section class="alert error">
                        <h2>Unable to load chat list</h2>
                        <p><?= h($error) ?></p>
                    </section>
                <?php else: ?>
                    <section class="filters">
                        <form method="get" class="filter-form">
                            <div class="filter-grid">
                                <label>
                                    <span>Search</span>
                                    <input type="text" name="q" value="<?= h($q) ?>" placeholder="Machine / User / Message">
                                </label>
                            </div>
                            <div class="filter-actions">
                                <button type="submit">Show</button>
                                <a href="chat_admin.php">Reset</a>
                            </div>
                        </form>
                    </section>

                    <section class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Machine</th>
                                    <th>Plan</th>
                                    <th>Last Sender</th>
                                    <th>Last Message</th>
                                    <th>Last Time</th>
                                    <th>Total</th>
                                    <th>Quick Chat</th>
                                    <th>Open</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($rows) === 0): ?>
                                    <tr><td colspan="9" class="empty">No chat history yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $idx => $row): ?>
                                        <?php
                                        $senderName = trim((string) ($row['sender_display_name'] ?? ''));
                                        if ($senderName === '') {
                                            $senderName = (string) ($row['sender_username'] ?? '-');
                                        }
                                        $machine = trim((string) ($row['machine_code'] ?? ''));
                                        $machineName = trim((string) ($row['machine_name'] ?? ''));
                                        if ($machineName !== '') {
                                            $machine .= ' - ' . $machineName;
                                        }
                                        if ($machine === '') {
                                            $machine = '-';
                                        }
                                        ?>
                                        <tr>
                                            <td><?= $idx + 1 ?></td>
                                            <td><?= h($machine) ?></td>
                                            <td><?= h((string) ($row['plan_year'] ?? '-')) ?>/<?= h((string) ($row['plan_month'] ?? '-')) ?></td>
                                            <td><?= h($senderName) ?> (<?= h((string) ($row['sender_role'] ?? '-')) ?>)</td>
                                            <td><?= h(mb_strimwidth((string) ($row['message_text'] ?? ''), 0, 120, '...')) ?></td>
                                            <td><?= h(dtLabel((string) ($row['last_created_at'] ?? ''))) ?></td>
                                            <td><?= (int) ($row['total_messages'] ?? 0) ?></td>
                                            <td>
                                                <form method="post" style="display:flex; gap:6px; align-items:center;">
                                                    <input type="hidden" name="form_action" value="send_chat_admin">
                                                    <input type="hidden" name="schedule_id" value="<?= (int) $row['schedule_id'] ?>">
                                                    <input type="text" name="chat_text" maxlength="1000" placeholder="Type message..." style="min-width:180px;">
                                                    <button type="submit">Send</button>
                                                </form>
                                            </td>
                                            <td><a class="chip chip-area" href="pm_task.php?schedule_id=<?= (int) $row['schedule_id'] ?>#chat-box">Open Chat</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>
            </section>
        </div>
    </main>
</body>
</html>
