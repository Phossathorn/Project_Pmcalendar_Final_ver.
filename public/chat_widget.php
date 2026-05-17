<?php

declare(strict_types=1);

session_start();
if (($_SESSION['authenticated'] ?? false) !== true) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/../src/UserStore.php';

$dsn = 'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4';
$dbUser = 'root';
$dbPass = '';

$username = trim((string) ($_SESSION['username'] ?? ''));
$displayName = trim((string) ($_SESSION['full_name'] ?? $username));
$role = trim((string) ($_SESSION['role'] ?? 'Technician'));
$isAdmin = $role === 'admin';
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'messages'));

if ($username === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_user']);
    exit;
}

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec(
        <<<'SQL'
CREATE TABLE IF NOT EXISTS pm_live_chat_messages (
    message_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    room_key VARCHAR(160) NOT NULL,
    sender_username VARCHAR(120) NOT NULL,
    sender_display_name VARCHAR(180) NOT NULL DEFAULT '',
    sender_role VARCHAR(60) NOT NULL DEFAULT '',
    message_text TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_live_chat_room_created (room_key, created_at),
    KEY idx_live_chat_sender (sender_username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
    );

    // Backward-compatible migration for old table without room_key.
    $colStmt = $pdo->query("SHOW COLUMNS FROM pm_live_chat_messages LIKE 'room_key'");
    if ($colStmt->fetch() === false) {
        $pdo->exec("ALTER TABLE pm_live_chat_messages ADD COLUMN room_key VARCHAR(160) NOT NULL DEFAULT '' AFTER message_id");
        $pdo->exec("UPDATE pm_live_chat_messages SET room_key = CONCAT('user:', sender_username) WHERE room_key = ''");
        $pdo->exec("ALTER TABLE pm_live_chat_messages ADD KEY idx_live_chat_room_created (room_key, created_at)");
    }

    $resolveRoomKey = static function (string $requestedRoomKey) use ($isAdmin, $username): string {
        if ($isAdmin) {
            // Allow any non-empty user room key after "user:" to support diverse usernames.
            if (preg_match('/^user:.+$/u', $requestedRoomKey) === 1) {
                return $requestedRoomKey;
            }
            return '';
        }
        return 'user:' . $username;
    };

    if ($action === 'rooms') {
        if (!$isAdmin) {
            echo json_encode([
                'ok' => true,
                'me' => $username,
                'is_admin' => false,
                'rooms' => [[
                    'room_key' => 'user:' . $username,
                    'title' => 'Admin',
                    'last_message' => '',
                    'last_created_at' => null,
                ]],
                'active_room' => 'user:' . $username,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $stmt = $pdo->query(
            "SELECT
                room_key,
                MAX(message_id) AS last_message_id,
                MAX(created_at) AS last_created_at
             FROM pm_live_chat_messages
             WHERE room_key LIKE 'user:%'
             GROUP BY room_key
             ORDER BY last_created_at DESC
             LIMIT 200"
        );
        $rooms = [];
        $roomMap = [];
        foreach ($stmt->fetchAll() as $row) {
            $roomKey = (string) $row['room_key'];
            $userSlug = substr($roomKey, 5);
            $lastStmt = $pdo->prepare('SELECT message_text FROM pm_live_chat_messages WHERE message_id = :id');
            $lastStmt->execute(['id' => (int) $row['last_message_id']]);
            $lastText = (string) ($lastStmt->fetchColumn() ?: '');
            $item = [
                'room_key' => $roomKey,
                'title' => $userSlug,
                'last_message' => $lastText,
                'last_created_at' => $row['last_created_at'],
            ];
            $rooms[] = $item;
            $roomMap[$roomKey] = true;
        }

        // Ensure admin can always open chat for every user account (e.g., manager) even if no messages yet.
        foreach (UserStore::listUsers() as $user) {
            $u = trim((string) ($user['username'] ?? ''));
            if ($u === '' || $u === 'admin') {
                continue;
            }
            $roomKey = 'user:' . $u;
            if (isset($roomMap[$roomKey])) {
                continue;
            }
            $rooms[] = [
                'room_key' => $roomKey,
                'title' => $u,
                'last_message' => '',
                'last_created_at' => null,
            ];
        }
        echo json_encode([
            'ok' => true,
            'me' => $username,
            'is_admin' => true,
            'rooms' => $rooms,
            'active_room' => count($rooms) > 0 ? $rooms[0]['room_key'] : '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send') {
        $text = trim((string) ($_POST['text'] ?? ''));
        $requestedRoom = trim((string) ($_POST['room_key'] ?? ''));
        $roomKey = $resolveRoomKey($requestedRoom);
        if ($roomKey === '') {
            throw new RuntimeException('invalid_room');
        }
        if ($text === '') {
            throw new RuntimeException('empty_message');
        }
        if (mb_strlen($text) > 1000) {
            throw new RuntimeException('message_too_long');
        }

        $insert = $pdo->prepare(
            'INSERT INTO pm_live_chat_messages
                (room_key, sender_username, sender_display_name, sender_role, message_text)
             VALUES
                (:room_key, :sender_username, :sender_display_name, :sender_role, :message_text)'
        );
        $insert->execute([
            'room_key' => $roomKey,
            'sender_username' => $username,
            'sender_display_name' => $displayName,
            'sender_role' => $role,
            'message_text' => $text,
        ]);

        echo json_encode(['ok' => true]);
        exit;
    }

    $sinceId = max(0, (int) ($_GET['since_id'] ?? 0));
    $requestedRoom = trim((string) ($_GET['room_key'] ?? ''));
    $roomKey = $resolveRoomKey($requestedRoom);
    if ($roomKey === '') {
        throw new RuntimeException('invalid_room');
    }
    $sql = 'SELECT message_id, sender_username, sender_display_name, sender_role, message_text, created_at
            FROM pm_live_chat_messages
            WHERE room_key = :room_key
              AND message_id > :since_id';
    $sql .= ' ORDER BY message_id ASC LIMIT 200';

    $stmt = $pdo->prepare($sql);
    $params = ['since_id' => $sinceId, 'room_key' => $roomKey];
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    echo json_encode([
        'ok' => true,
        'messages' => $rows,
        'me' => $username,
        'is_admin' => $isAdmin,
        'room_key' => $roomKey,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
