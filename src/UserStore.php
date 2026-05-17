<?php

declare(strict_types=1);

final class UserStore
{
    public const ROLES = ['Technician', 'admin', 'Manager'];

    private const DEFAULT_ADMIN_USERNAME = 'admin';
    private const DEFAULT_ADMIN_PASSWORD = '1234';

    public static function listUsers(): array
    {
        $rows = self::loadRaw();
        $users = [];
        foreach ($rows as $row) {
            $users[] = [
                'username' => (string) ($row['username'] ?? ''),
                'role' => (string) ($row['role'] ?? ''),
            ];
        }

        usort(
            $users,
            static fn(array $a, array $b): int => strcmp($a['username'], $b['username'])
        );

        return $users;
    }

    public static function verifyCredentials(string $username, string $password): ?array
    {
        $rows = self::loadRaw();
        foreach ($rows as $row) {
            if (!array_key_exists('username', $row) || !array_key_exists('password_hash', $row)) {
                continue;
            }
            if (!hash_equals((string) $row['username'], $username)) {
                continue;
            }
            if (!password_verify($password, (string) $row['password_hash'])) {
                return null;
            }

            return self::publicUserData($row);
        }

        return null;
    }

    public static function findUser(string $username): ?array
    {
        $rows = self::loadRaw();
        foreach ($rows as $row) {
            if (!hash_equals((string) ($row['username'] ?? ''), $username)) {
                continue;
            }

            return self::publicUserData($row);
        }

        return null;
    }

    public static function createUser(string $username, string $password, string $role): void
    {
        $username = self::validateUsername($username);
        self::validatePassword($password);
        $role = self::validateRole($role);

        $rows = self::loadRaw();
        foreach ($rows as $row) {
            if (hash_equals((string) ($row['username'] ?? ''), $username)) {
                throw new RuntimeException('ชื่อผู้ใช้นี้มีอยู่แล้ว');
            }
        }

        $rows[] = [
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'display_name' => '',
            'avatar_url' => '',
        ];

        self::saveRaw($rows);
    }

    public static function updateUser(string $username, ?string $newPassword, string $role): void
    {
        $username = self::validateUsername($username);
        $role = self::validateRole($role);
        $changePassword = $newPassword !== null && trim($newPassword) !== '';
        if ($changePassword) {
            self::validatePassword((string) $newPassword);
        }

        $rows = self::loadRaw();
        $found = false;
        foreach ($rows as &$row) {
            if (!hash_equals((string) ($row['username'] ?? ''), $username)) {
                continue;
            }
            $found = true;
            $row['role'] = $role;
            if ($changePassword) {
                $row['password_hash'] = password_hash((string) $newPassword, PASSWORD_DEFAULT);
            }
            break;
        }
        unset($row);

        if (!$found) {
            throw new RuntimeException('ไม่พบผู้ใช้ที่ต้องการแก้ไข');
        }

        self::saveRaw($rows);
    }

    public static function updateProfile(string $username, string $displayName, string $avatarUrl): void
    {
        $username = self::validateUsername($username);
        $displayName = self::normalizeDisplayName($displayName);
        $avatarUrl = self::normalizeAvatarUrl($avatarUrl);

        $rows = self::loadRaw();
        $found = false;
        foreach ($rows as &$row) {
            if (!hash_equals((string) ($row['username'] ?? ''), $username)) {
                continue;
            }
            $found = true;
            $row['display_name'] = $displayName;
            $row['avatar_url'] = $avatarUrl;
            break;
        }
        unset($row);

        if (!$found) {
            throw new RuntimeException('ไม่พบบัญชีผู้ใช้ที่ต้องการอัปเดต');
        }

        self::saveRaw($rows);
    }

    public static function deleteUser(string $username): void
    {
        $username = self::validateUsername($username);
        $rows = self::loadRaw();
        $kept = [];
        $deleted = false;

        foreach ($rows as $row) {
            if (hash_equals((string) ($row['username'] ?? ''), $username)) {
                $deleted = true;
                continue;
            }
            $kept[] = $row;
        }

        if (!$deleted) {
            throw new RuntimeException('ไม่พบผู้ใช้ที่ต้องการลบ');
        }
        if (count($kept) === 0) {
            throw new RuntimeException('ไม่สามารถลบผู้ใช้คนสุดท้ายในระบบได้');
        }

        self::saveRaw($kept);
    }

    private static function path(): string
    {
        return dirname(__DIR__) . '/storage/users.json';
    }

    private static function loadRaw(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            self::seedDefaultUsers();
        }

        $json = @file_get_contents($path);
        if (!is_string($json) || trim($json) === '') {
            self::seedDefaultUsers();
            $json = (string) @file_get_contents($path);
        }

        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['users']) || !is_array($data['users'])) {
            self::seedDefaultUsers();
            $data = json_decode((string) @file_get_contents($path), true);
        }

        $rows = [];
        foreach (($data['users'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $username = (string) ($row['username'] ?? '');
            $passwordHash = (string) ($row['password_hash'] ?? '');
            $role = (string) ($row['role'] ?? '');
            $displayName = self::normalizeDisplayName((string) ($row['display_name'] ?? ''));
            $avatarUrl = self::normalizeAvatarUrl((string) ($row['avatar_url'] ?? ''));

            if ($username === '' || $passwordHash === '' || !in_array($role, self::ROLES, true)) {
                continue;
            }

            $rows[] = [
                'username' => $username,
                'password_hash' => $passwordHash,
                'role' => $role,
                'display_name' => $displayName,
                'avatar_url' => $avatarUrl,
            ];
        }

        if (count($rows) === 0) {
            self::seedDefaultUsers();
            return self::loadRaw();
        }

        return $rows;
    }

    private static function saveRaw(array $rows): void
    {
        $payload = ['users' => array_values($rows)];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('ไม่สามารถแปลงข้อมูลผู้ใช้เพื่อบันทึกได้');
        }

        $result = @file_put_contents(self::path(), $json . PHP_EOL, LOCK_EX);
        if ($result === false) {
            throw new RuntimeException('ไม่สามารถบันทึกข้อมูลผู้ใช้ได้');
        }
    }

    private static function seedDefaultUsers(): void
    {
        $dir = dirname(self::path());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $rows = [[
            'username' => self::DEFAULT_ADMIN_USERNAME,
            'password_hash' => password_hash(self::DEFAULT_ADMIN_PASSWORD, PASSWORD_DEFAULT),
            'role' => 'admin',
            'display_name' => 'Admin',
            'avatar_url' => '',
        ]];

        self::saveRaw($rows);
    }

    private static function publicUserData(array $row): array
    {
        return [
            'username' => (string) ($row['username'] ?? ''),
            'role' => (string) ($row['role'] ?? 'Technician'),
            'display_name' => (string) ($row['display_name'] ?? ''),
            'avatar_url' => (string) ($row['avatar_url'] ?? ''),
        ];
    }

    private static function validateUsername(string $username): string
    {
        $username = trim($username);
        if ($username === '') {
            throw new InvalidArgumentException('กรุณาระบุชื่อผู้ใช้');
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            throw new InvalidArgumentException('ชื่อผู้ใช้ต้องยาว 3-32 ตัวอักษร และใช้ได้เฉพาะ a-z, A-Z, 0-9, _ . -');
        }
        return $username;
    }

    private static function validatePassword(string $password): void
    {
        if (strlen($password) < 4) {
            throw new InvalidArgumentException('รหัสผ่านต้องมีอย่างน้อย 4 ตัวอักษร');
        }
    }

    private static function validateRole(string $role): string
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException('สิทธิ์ผู้ใช้ไม่ถูกต้อง');
        }
        return $role;
    }

    private static function normalizeDisplayName(string $displayName): string
    {
        $displayName = trim($displayName);
        if (mb_strlen($displayName) > 100) {
            throw new InvalidArgumentException('ชื่อที่แสดงต้องยาวไม่เกิน 100 ตัวอักษร');
        }
        return $displayName;
    }

    private static function normalizeAvatarUrl(string $avatarUrl): string
    {
        $avatarUrl = trim($avatarUrl);
        if ($avatarUrl === '') {
            return '';
        }
        if (strlen($avatarUrl) > 500) {
            throw new InvalidArgumentException('ลิงก์รูปโปรไฟล์ยาวเกินไป');
        }
        if (filter_var($avatarUrl, FILTER_VALIDATE_URL) !== false) {
            return $avatarUrl;
        }
        if (preg_match('#^uploads/avatars/[A-Za-z0-9_.-]+$#', $avatarUrl) === 1) {
            return $avatarUrl;
        }

        throw new InvalidArgumentException('ลิงก์รูปโปรไฟล์ไม่ถูกต้อง');
    }
}
