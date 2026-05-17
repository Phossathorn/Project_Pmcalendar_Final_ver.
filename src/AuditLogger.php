<?php

declare(strict_types=1);

final class AuditLogger
{
    private const DSN = 'mysql:host=127.0.0.1;port=3306;dbname=db_pmmachine;charset=utf8mb4';
    private const DB_USER = 'root';
    private const DB_PASS = '';

    public static function logAuth(string $status, string $username, string $displayName = ''): void
    {
        self::logEvent([
            'event_type' => 'AUTH',
            'status' => strtoupper(trim($status)),
            'action_title' => strtoupper(trim($status)) === 'LOGIN' ? 'เข้าสู่ระบบ' : 'ออกจากระบบ',
            'username' => $username,
            'display_name' => $displayName,
            'detail_summary' => '',
        ]);
    }

    public static function logPmRecord(
        string $status,
        string $username,
        string $displayName,
        string $machineCode,
        string $machineName,
        int $scheduleId,
        int $recordId,
        string $detailSummary
    ): void {
        $normalizedStatus = strtoupper(trim($status));
        self::logEvent([
            'event_type' => 'PM_RECORD',
            'status' => $normalizedStatus,
            'action_title' => $normalizedStatus === 'UPDATE' ? 'แก้ไขบันทึกงาน' : 'บันทึกงาน',
            'username' => $username,
            'display_name' => $displayName,
            'machine_code' => $machineCode,
            'machine_name' => $machineName,
            'schedule_id' => $scheduleId,
            'record_id' => $recordId,
            'detail_summary' => $detailSummary,
        ]);
    }

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            <<<'SQL'
CREATE TABLE IF NOT EXISTS activity_logs (
    log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(40) NOT NULL,
    status VARCHAR(40) NOT NULL,
    action_title VARCHAR(120) NOT NULL,
    username VARCHAR(120) NOT NULL,
    display_name VARCHAR(180) NOT NULL DEFAULT '',
    machine_code VARCHAR(120) NOT NULL DEFAULT '',
    machine_name VARCHAR(255) NOT NULL DEFAULT '',
    schedule_id BIGINT UNSIGNED NULL,
    record_id BIGINT UNSIGNED NULL,
    detail_summary TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_activity_created_at (created_at),
    KEY idx_activity_event_type (event_type),
    KEY idx_activity_username (username),
    KEY idx_activity_machine_code (machine_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
        );
    }

    /**
     * @param array{
     *   event_type:string,
     *   status:string,
     *   action_title:string,
     *   username:string,
     *   display_name?:string,
     *   machine_code?:string,
     *   machine_name?:string,
     *   schedule_id?:int|null,
     *   record_id?:int|null,
     *   detail_summary?:string
     * } $payload
     */
    private static function logEvent(array $payload): void
    {
        $username = trim((string) ($payload['username'] ?? ''));
        if ($username === '') {
            return;
        }

        try {
            $pdo = new PDO(self::DSN, self::DB_USER, self::DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::ensureTable($pdo);

            $stmt = $pdo->prepare(
                'INSERT INTO activity_logs
                    (event_type, status, action_title, username, display_name, machine_code, machine_name, schedule_id, record_id, detail_summary)
                 VALUES
                    (:event_type, :status, :action_title, :username, :display_name, :machine_code, :machine_name, :schedule_id, :record_id, :detail_summary)'
            );
            $stmt->execute([
                'event_type' => strtoupper(trim((string) ($payload['event_type'] ?? 'SYSTEM'))),
                'status' => strtoupper(trim((string) ($payload['status'] ?? 'INFO'))),
                'action_title' => trim((string) ($payload['action_title'] ?? 'บันทึกกิจกรรม')),
                'username' => $username,
                'display_name' => trim((string) ($payload['display_name'] ?? '')),
                'machine_code' => trim((string) ($payload['machine_code'] ?? '')),
                'machine_name' => trim((string) ($payload['machine_name'] ?? '')),
                'schedule_id' => isset($payload['schedule_id']) ? (int) $payload['schedule_id'] : null,
                'record_id' => isset($payload['record_id']) ? (int) $payload['record_id'] : null,
                'detail_summary' => trim((string) ($payload['detail_summary'] ?? '')),
            ]);
        } catch (Throwable) {
            // Keep app flow alive even if audit logging fails.
        }
    }
}

