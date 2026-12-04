<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL\Database;

use PDO;
use RuntimeException;

/**
 * Isolated PDO persistence layer supporting both MariaDB/MySQL and SQLite.
 */
class PdoStorage
{
    private ?PDO $pdo = null;
    private string $driver = 'sqlite';

    public function __construct(
        private readonly string $dbPath = '/var/www/anartel-data/anartel.sqlite',
        private readonly string $dsn = '',
        private readonly string $user = '',
        private readonly string $password = '',
    ) {}

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = trim($this->dsn);
        if ($dsn !== '') {
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ];

            if (str_starts_with($dsn, 'mysql:')) {
                if (!str_contains(strtolower($dsn), 'charset=')) {
                    $dsn .= ';charset=utf8mb4';
                }
                if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
                    $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES utf8mb4';
                }
            }

            $pdo = new PDO($dsn, $this->user !== '' ? $this->user : null, $this->password !== '' ? $this->password : null, $options);
        } else {
            $dir = dirname($this->dbPath);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create SQLite data directory: {$dir}");
            }

            $pdo = new PDO('sqlite:' . $this->dbPath, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        $this->driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($this->driver === 'sqlite') {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }

        $this->pdo = $pdo;
        $this->ensureSchema();

        return $this->pdo;
    }

    public function reconnect(): void
    {
        $this->pdo = null;
    }

    public function getDriver(): string
    {
        $this->pdo();
        return $this->driver;
    }

    private function isMysql(): bool
    {
        return $this->driver === 'mysql';
    }

    private function ensureSchema(): void
    {
        $statements = $this->isMysql() ? $this->getMysqlStatements() : $this->getSqliteStatements();
        foreach ($statements as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /**
     * @return string[]
     */
    private function getMysqlStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS anartel_settings (
                `key` VARCHAR(191) NOT NULL PRIMARY KEY,
                value LONGTEXT NULL,
                updated_at VARCHAR(32) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS anartel_planet_cache (
                planet_id BIGINT NOT NULL PRIMARY KEY,
                planet_name VARCHAR(255) NOT NULL,
                planet_roman VARCHAR(16) NOT NULL DEFAULT \'\',
                solar_system_id BIGINT NOT NULL DEFAULT 0,
                solar_system VARCHAR(255) NOT NULL DEFAULT \'Unknown\',
                security DOUBLE NOT NULL DEFAULT 0.0,
                type_id INT NOT NULL DEFAULT 0,
                is_temperate TINYINT(1) NOT NULL DEFAULT 0,
                cached_at VARCHAR(32) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS anartel_temperate_baselines (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                corporation_id BIGINT NULL,
                planet_id BIGINT NOT NULL,
                skyhook_id BIGINT NULL,
                solar_system VARCHAR(255) NOT NULL,
                solar_system_id BIGINT NULL,
                planet_name VARCHAR(255) NULL,
                planet_roman VARCHAR(16) NOT NULL DEFAULT \'\',
                name VARCHAR(255) NOT NULL,
                expected_workforce INT NOT NULL DEFAULT 0,
                last_actual_workforce INT NULL,
                last_state VARCHAR(64) NOT NULL DEFAULT \'ONLINE\',
                last_theft VARCHAR(255) NOT NULL DEFAULT \'Optimal\',
                siphon_percent DOUBLE NOT NULL DEFAULT 0.0,
                is_anarchy TINYINT(1) NOT NULL DEFAULT 0,
                is_vulnerable TINYINT(1) NOT NULL DEFAULT 0,
                security DOUBLE NOT NULL DEFAULT 0.0,
                last_scanned_at VARCHAR(32) NULL,
                updated_at VARCHAR(32) NOT NULL,
                UNIQUE KEY uniq_anartel_planet_id (planet_id),
                INDEX idx_baselines_corp (corporation_id),
                INDEX idx_baselines_skyhook (skyhook_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS anartel_reports (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                triggered_by_player_id BIGINT NULL,
                triggered_by_name VARCHAR(255) NULL,
                report_type VARCHAR(64) NOT NULL DEFAULT \'ESI_TEMPERATE\',
                corporation_id BIGINT NULL,
                sender_character_id BIGINT NULL,
                sender_character_name VARCHAR(255) NULL,
                pilot_recipients TEXT NULL,
                resolved_recipients_json LONGTEXT NULL,
                total_skyhooks INT NOT NULL DEFAULT 0,
                vulnerable_count INT NOT NULL DEFAULT 0,
                anarchy_count INT NOT NULL DEFAULT 0,
                theft_count INT NOT NULL DEFAULT 0,
                mail_dispatched TINYINT(1) NOT NULL DEFAULT 0,
                mail_status VARCHAR(64) NOT NULL DEFAULT \'NOT_DISPATCHED\',
                mail_response TEXT NULL,
                diagnostics_json LONGTEXT NULL,
                created_at VARCHAR(32) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS anartel_skyhooks (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                report_id BIGINT NOT NULL,
                solar_system VARCHAR(255) NOT NULL,
                solar_system_id BIGINT NULL,
                planet_id BIGINT NULL,
                skyhook_id BIGINT NULL,
                name VARCHAR(255) NOT NULL,
                security DOUBLE NOT NULL DEFAULT 0.0,
                state VARCHAR(64) NOT NULL DEFAULT \'ONLINE\',
                harvest VARCHAR(255) NULL,
                actual_workforce INT NULL,
                expected_workforce INT NULL,
                theft VARCHAR(255) NULL,
                is_anarchy TINYINT(1) NOT NULL DEFAULT 0,
                is_vulnerable TINYINT(1) NOT NULL DEFAULT 0,
                INDEX idx_skyhooks_report (report_id),
                CONSTRAINT fk_anartel_skyhooks_report FOREIGN KEY (report_id) REFERENCES anartel_reports (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS anartel_scan_jobs (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                job_type VARCHAR(32) NOT NULL DEFAULT \'ui\',
                sender_id BIGINT NOT NULL,
                player_id BIGINT NOT NULL DEFAULT 0,
                expected_override INT NULL,
                status VARCHAR(32) NOT NULL DEFAULT \'queued\',
                report_id BIGINT NULL,
                error TEXT NULL,
                queued_at VARCHAR(32) NOT NULL,
                started_at VARCHAR(32) NULL,
                finished_at VARCHAR(32) NULL,
                INDEX idx_scan_jobs_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /**
     * @return string[]
     */
    private function getSqliteStatements(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS anartel_settings (
                `key` TEXT PRIMARY KEY,
                value TEXT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS anartel_planet_cache (
                planet_id INTEGER PRIMARY KEY,
                planet_name TEXT NOT NULL,
                planet_roman TEXT NOT NULL DEFAULT \'\',
                solar_system_id INTEGER NOT NULL DEFAULT 0,
                solar_system TEXT NOT NULL DEFAULT \'Unknown\',
                security REAL NOT NULL DEFAULT 0.0,
                type_id INTEGER NOT NULL DEFAULT 0,
                is_temperate INTEGER NOT NULL DEFAULT 0,
                cached_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS anartel_temperate_baselines (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                corporation_id INTEGER NULL,
                planet_id INTEGER NOT NULL UNIQUE,
                skyhook_id INTEGER NULL,
                solar_system TEXT NOT NULL,
                solar_system_id INTEGER NULL,
                planet_name TEXT NULL,
                planet_roman TEXT NOT NULL DEFAULT \'\',
                name TEXT NOT NULL,
                expected_workforce INTEGER NOT NULL DEFAULT 0,
                last_actual_workforce INTEGER NULL,
                last_state TEXT NOT NULL DEFAULT \'ONLINE\',
                last_theft TEXT NOT NULL DEFAULT \'Optimal\',
                siphon_percent REAL NOT NULL DEFAULT 0.0,
                is_anarchy INTEGER NOT NULL DEFAULT 0,
                is_vulnerable INTEGER NOT NULL DEFAULT 0,
                security REAL NOT NULL DEFAULT 0.0,
                last_scanned_at TEXT NULL,
                updated_at TEXT NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_baselines_corp ON anartel_temperate_baselines (corporation_id)',
            'CREATE INDEX IF NOT EXISTS idx_baselines_skyhook ON anartel_temperate_baselines (skyhook_id)',
            'CREATE TABLE IF NOT EXISTS anartel_reports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                triggered_by_player_id INTEGER NULL,
                triggered_by_name TEXT NULL,
                report_type TEXT NOT NULL DEFAULT \'ESI_TEMPERATE\',
                corporation_id INTEGER NULL,
                sender_character_id INTEGER NULL,
                sender_character_name TEXT NULL,
                pilot_recipients TEXT NULL,
                resolved_recipients_json TEXT NULL,
                total_skyhooks INTEGER NOT NULL DEFAULT 0,
                vulnerable_count INTEGER NOT NULL DEFAULT 0,
                anarchy_count INTEGER NOT NULL DEFAULT 0,
                theft_count INTEGER NOT NULL DEFAULT 0,
                mail_dispatched INTEGER NOT NULL DEFAULT 0,
                mail_status TEXT NOT NULL DEFAULT \'NOT_DISPATCHED\',
                mail_response TEXT NULL,
                diagnostics_json TEXT NULL,
                created_at TEXT NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS anartel_skyhooks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                report_id INTEGER NOT NULL,
                solar_system TEXT NOT NULL,
                solar_system_id INTEGER NULL,
                planet_id INTEGER NULL,
                skyhook_id INTEGER NULL,
                name TEXT NOT NULL,
                security REAL NOT NULL DEFAULT 0.0,
                state TEXT NOT NULL DEFAULT \'ONLINE\',
                harvest TEXT NULL,
                actual_workforce INTEGER NULL,
                expected_workforce INTEGER NULL,
                theft TEXT NULL,
                is_anarchy INTEGER NOT NULL DEFAULT 0,
                is_vulnerable INTEGER NOT NULL DEFAULT 0,
                FOREIGN KEY (report_id) REFERENCES anartel_reports (id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_skyhooks_report ON anartel_skyhooks (report_id)',
            'CREATE TABLE IF NOT EXISTS anartel_scan_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_type TEXT NOT NULL DEFAULT \'ui\',
                sender_id INTEGER NOT NULL,
                player_id INTEGER NOT NULL DEFAULT 0,
                expected_override INTEGER NULL,
                status TEXT NOT NULL DEFAULT \'queued\',
                report_id INTEGER NULL,
                error TEXT NULL,
                queued_at TEXT NOT NULL,
                started_at TEXT NULL,
                finished_at TEXT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_scan_jobs_status ON anartel_scan_jobs (status)',
        ];
    }

    public function getSetting(string $key, mixed $default = null): mixed
    {
        $stmt = $this->pdo()->prepare('SELECT value FROM anartel_settings WHERE `key` = :key LIMIT 1');
        $stmt->execute([':key' => $key]);
        $row = $stmt->fetch();
        if (!$row || $row['value'] === null) {
            return $default;
        }

        $decoded = json_decode((string) $row['value'], true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $row['value'];
    }

    public function setSetting(string $key, mixed $value): void
    {
        $encoded = is_string($value) ? $value : (string) json_encode($value);
        $pdo = $this->pdo();

        if ($this->isMysql()) {
            $sql = 'INSERT INTO anartel_settings (`key`, value, updated_at)
                    VALUES (:key, :value, :updated_at)
                    ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO anartel_settings (`key`, value, updated_at)
                    VALUES (:key, :value, :updated_at)
                    ON CONFLICT(`key`) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':key'        => $key,
            ':value'      => $encoded,
            ':updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function getOrCreateCsrfSecret(): string
    {
        $secret = $this->getSetting('csrf_secret');
        if (is_string($secret) && strlen($secret) >= 32) {
            return $secret;
        }
        $secret = bin2hex(random_bytes(32));
        $this->setSetting('csrf_secret', $secret);
        return $secret;
    }

    /**
     * @return array{character_id: int, recipients: string, auto_mail_enabled: bool, mail_anarchy_only: bool, cron: string}
     */
    public function getAutomationSettings(string $defaultRecipients = ''): array
    {
        return [
            'character_id'      => (int) $this->getSetting('scan_character_id', 0),
            'recipients'        => (string) $this->getSetting('scan_recipients', $defaultRecipients),
            'auto_mail_enabled' => filter_var($this->getSetting('auto_mail_enabled', true), FILTER_VALIDATE_BOOL),
            'mail_anarchy_only' => filter_var($this->getSetting('mail_anarchy_only', true), FILTER_VALIDATE_BOOL),
            'cron'              => (string) $this->getSetting('scan_cron', '0 2,10,18 * * *'),
        ];
    }

    public function saveAutomationSettings(int $characterId, string $recipients, bool $autoMail, bool $anarchyOnly): void
    {
        $this->setSetting('scan_character_id', (string) $characterId);
        $this->setSetting('scan_recipients', trim($recipients));
        $this->setSetting('auto_mail_enabled', $autoMail ? '1' : '0');
        $this->setSetting('mail_anarchy_only', $anarchyOnly ? '1' : '0');
    }

    /**
     * Enqueue a UI scan job or return the active non-stale queued/running job.
     *
     * @return array<string, mixed>
     */
    public function enqueueScanJob(
        int $senderId,
        int $playerId,
        ?int $expectedOverride,
        int $staleSeconds = 600,
        ?bool &$created = null,
    ): array {
        $created = false;
        $pdo = $this->pdo();
        $this->beginWriteTransaction($pdo);
        try {
            $this->expireStaleJobs($pdo, $staleSeconds);

            $active = $this->findActiveJob($pdo);
            if ($active !== null) {
                $pdo->commit();
                return $active;
            }

            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO anartel_scan_jobs (
                    job_type, sender_id, player_id, expected_override, status, queued_at
                ) VALUES (
                    \'ui\', :sender_id, :player_id, :expected_override, \'queued\', :queued_at
                )'
            );
            $stmt->execute([
                ':sender_id'         => $senderId,
                ':player_id'         => $playerId,
                ':expected_override' => $expectedOverride,
                ':queued_at'         => $now,
            ]);
            $jobId = (int) $pdo->lastInsertId();
            $pdo->commit();
            $created = true;

            return $this->getScanJobById($jobId) ?? [
                'id'        => $jobId,
                'status'    => 'queued',
                'running'   => true,
                'queued_at' => $now,
                'report_id' => null,
                'error'     => null,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Queue a scheduled cron scan job so the persistent worker serializes it cleanly.
     *
     * @return array<string, mixed>
     */
    public function enqueueScheduledScanJob(int $senderId, int $staleSeconds = 600, ?bool &$created = null): array
    {
        $created = false;
        $pdo = $this->pdo();
        $this->beginWriteTransaction($pdo);
        try {
            $this->expireStaleJobs($pdo, $staleSeconds);

            $sql = $this->isMysql()
                ? "SELECT * FROM anartel_scan_jobs WHERE job_type = 'cron' AND status = 'queued' ORDER BY id DESC LIMIT 1 FOR UPDATE"
                : "SELECT * FROM anartel_scan_jobs WHERE job_type = 'cron' AND status = 'queued' ORDER BY id DESC LIMIT 1";
            $existing = $pdo->query($sql)->fetch();
            if ($existing) {
                $pdo->commit();
                return $this->formatScanJob($existing);
            }

            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO anartel_scan_jobs (
                    job_type, sender_id, player_id, expected_override, status, queued_at
                ) VALUES (
                    \'cron\', :sender_id, 0, NULL, \'queued\', :queued_at
                )'
            );
            $stmt->execute([
                ':sender_id' => $senderId,
                ':queued_at' => $now,
            ]);
            $jobId = (int) $pdo->lastInsertId();
            $pdo->commit();
            $created = true;

            return $this->getScanJobById($jobId) ?? [
                'id'        => $jobId,
                'job_type'  => 'cron',
                'sender_id' => $senderId,
                'player_id' => 0,
                'status'    => 'queued',
                'running'   => true,
                'queued_at' => $now,
                'report_id' => null,
                'error'     => null,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function startScanJob(int $jobId): void
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE anartel_scan_jobs
             SET status = 'running', started_at = :started_at
             WHERE id = :id AND status = 'queued'"
        );
        $stmt->execute([
            ':started_at' => gmdate('Y-m-d H:i:s'),
            ':id'         => $jobId,
        ]);
    }

    /**
     * Atomically claim the oldest queued scan job for CLI worker execution.
     *
     * @return array<string, mixed>|null
     */
    public function claimNextQueuedScanJob(int $staleSeconds = 600): ?array
    {
        $pdo = $this->pdo();
        $this->beginWriteTransaction($pdo);
        try {
            $this->expireStaleJobs($pdo, $staleSeconds);

            // Do not overlap with an already running job
            $runningSql = $this->isMysql()
                ? "SELECT id FROM anartel_scan_jobs WHERE status = 'running' LIMIT 1 FOR UPDATE"
                : "SELECT id FROM anartel_scan_jobs WHERE status = 'running' LIMIT 1";
            if ($pdo->query($runningSql)->fetch()) {
                $pdo->commit();
                return null;
            }

            $selectSql = $this->isMysql()
                ? "SELECT * FROM anartel_scan_jobs WHERE status = 'queued' ORDER BY id ASC LIMIT 1 FOR UPDATE"
                : "SELECT * FROM anartel_scan_jobs WHERE status = 'queued' ORDER BY id ASC LIMIT 1";
            $job = $pdo->query($selectSql)->fetch();
            if (!$job) {
                $pdo->commit();
                return null;
            }

            $now = gmdate('Y-m-d H:i:s');
            $upd = $pdo->prepare(
                "UPDATE anartel_scan_jobs
                 SET status = 'running', started_at = :started_at
                 WHERE id = :id AND status = 'queued'"
            );
            $upd->execute([
                ':started_at' => $now,
                ':id'         => (int) $job['id'],
            ]);

            if ($upd->rowCount() !== 1) {
                $pdo->commit();
                return null;
            }

            $pdo->commit();
            return $this->getScanJobById((int) $job['id']);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Acquire a running job slot for the scheduled 3x daily cron scan.
     * Returns null if another scan job is currently queued or running.
     *
     * @return array<string, mixed>|null
     */
    public function acquireScheduledScanJob(int $senderId, int $staleSeconds = 600): ?array
    {
        $pdo = $this->pdo();
        $this->beginWriteTransaction($pdo);
        try {
            $this->expireStaleJobs($pdo, $staleSeconds);

            if ($this->findActiveJob($pdo) !== null) {
                $pdo->commit();
                return null;
            }

            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO anartel_scan_jobs (
                    job_type, sender_id, player_id, expected_override, status, queued_at, started_at
                ) VALUES (
                    \'cron\', :sender_id, 0, NULL, \'running\', :queued_at, :started_at
                )'
            );
            $stmt->execute([
                ':sender_id'  => $senderId,
                ':queued_at'  => $now,
                ':started_at' => $now,
            ]);
            $jobId = (int) $pdo->lastInsertId();
            $pdo->commit();

            return $this->getScanJobById($jobId);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function completeScanJob(int $jobId, int $reportId): void
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE anartel_scan_jobs
             SET status = 'completed', report_id = :report_id, error = NULL, finished_at = :finished_at
             WHERE id = :id"
        );
        $stmt->execute([
            ':report_id'   => $reportId,
            ':finished_at' => gmdate('Y-m-d H:i:s'),
            ':id'          => $jobId,
        ]);
    }

    public function failScanJob(int $jobId, string $error): void
    {
        $stmt = $this->pdo()->prepare(
            "UPDATE anartel_scan_jobs
             SET status = 'failed', error = :error, finished_at = :finished_at
             WHERE id = :id"
        );
        $stmt->execute([
            ':error'       => $error,
            ':finished_at' => gmdate('Y-m-d H:i:s'),
            ':id'          => $jobId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getLatestScanJobStatus(int $staleSeconds = 600): array
    {
        $pdo = $this->pdo();
        $stmt = $pdo->query('SELECT * FROM anartel_scan_jobs ORDER BY id DESC LIMIT 1');
        $row = $stmt->fetch();
        if (!$row) {
            return [
                'id'        => null,
                'status'    => 'idle',
                'running'   => false,
                'report_id' => null,
                'error'     => null,
            ];
        }

        $job = $this->formatScanJob($row);
        if (in_array($job['status'], ['queued', 'running'], true)) {
            $refTs = $this->jobReferenceTimestamp($job);
            if ($refTs > 0 && $refTs <= (time() - $staleSeconds)) {
                $this->failScanJob((int) $job['id'], 'Scan job timed out after 10 minutes (worker may not be running).');
                return $this->getScanJobById((int) $job['id']) ?? $job;
            }
        }

        return $job;
    }

    public function getScanJobById(int $jobId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM anartel_scan_jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch();
        return $row ? $this->formatScanJob($row) : null;
    }

    private function beginWriteTransaction(PDO $pdo): void
    {
        if ($this->isMysql()) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('BEGIN IMMEDIATE');
        }
    }

    private function expireStaleJobs(PDO $pdo, int $staleSeconds): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $staleSeconds);
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            "UPDATE anartel_scan_jobs
             SET status = 'failed',
                 error = 'Scan job timed out (stale lock > 10 minutes).',
                 finished_at = :finished_at
             WHERE status IN ('queued', 'running')
               AND COALESCE(started_at, queued_at) <= :cutoff"
        );
        $stmt->execute([
            ':finished_at' => $now,
            ':cutoff'      => $cutoff,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findActiveJob(PDO $pdo): ?array
    {
        $sql = $this->isMysql()
            ? "SELECT * FROM anartel_scan_jobs WHERE status IN ('queued', 'running') ORDER BY id DESC LIMIT 1 FOR UPDATE"
            : "SELECT * FROM anartel_scan_jobs WHERE status IN ('queued', 'running') ORDER BY id DESC LIMIT 1";
        $row = $pdo->query($sql)->fetch();
        return $row ? $this->formatScanJob($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatScanJob(array $row): array
    {
        $status = (string) ($row['status'] ?? 'idle');
        return [
            'id'                => (int) $row['id'],
            'job_type'          => (string) ($row['job_type'] ?? 'ui'),
            'sender_id'         => (int) $row['sender_id'],
            'player_id'         => (int) $row['player_id'],
            'expected_override' => $row['expected_override'] !== null ? (int) $row['expected_override'] : null,
            'status'            => $status,
            'running'           => in_array($status, ['queued', 'running'], true),
            'report_id'         => $row['report_id'] !== null ? (int) $row['report_id'] : null,
            'error'             => $row['error'] !== null ? (string) $row['error'] : null,
            'queued_at'         => $row['queued_at'] ?? null,
            'started_at'        => $row['started_at'] ?? null,
            'finished_at'       => $row['finished_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $job
     */
    private function jobReferenceTimestamp(array $job): int
    {
        $tsStr = (string) ($job['started_at'] ?? $job['queued_at'] ?? '');
        if ($tsStr === '') {
            return 0;
        }
        $ts = strtotime($tsStr . ' UTC');
        return $ts !== false ? $ts : 0;
    }

    /**
     * @param int[] $planetIds
     * @return array<int, array<string, mixed>>
     */
    public function getCachedPlanetsBulk(array $planetIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $planetIds), static fn(int $id): bool => $id > 0)));
        if (empty($ids)) {
            return [];
        }

        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo()->prepare("SELECT * FROM anartel_planet_cache WHERE planet_id IN ({$placeholders})");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $row) {
                $pid = (int) $row['planet_id'];
                $row['planet_id'] = $pid;
                $row['solar_system_id'] = (int) $row['solar_system_id'];
                $row['security'] = (float) $row['security'];
                $row['type_id'] = (int) $row['type_id'];
                $row['is_temperate'] = (bool) $row['is_temperate'];
                $row['structure_name'] = 'Orbital Skyhook - ' . $row['planet_name'];
                $result[$pid] = $row;
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $planets
     */
    public function saveCachedPlanetsBulk(array $planets): void
    {
        if (empty($planets)) {
            return;
        }
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            if ($this->isMysql()) {
                $sql = 'INSERT INTO anartel_planet_cache (
                            planet_id, planet_name, planet_roman, solar_system_id, solar_system, security, type_id, is_temperate, cached_at
                        ) VALUES (
                            :planet_id, :planet_name, :planet_roman, :solar_system_id, :solar_system, :security, :type_id, :is_temperate, :cached_at
                        )
                        ON DUPLICATE KEY UPDATE
                            planet_name = VALUES(planet_name),
                            planet_roman = VALUES(planet_roman),
                            solar_system_id = VALUES(solar_system_id),
                            solar_system = VALUES(solar_system),
                            security = VALUES(security),
                            type_id = VALUES(type_id),
                            is_temperate = VALUES(is_temperate),
                            cached_at = VALUES(cached_at)';
            } else {
                $sql = 'INSERT INTO anartel_planet_cache (
                            planet_id, planet_name, planet_roman, solar_system_id, solar_system, security, type_id, is_temperate, cached_at
                        ) VALUES (
                            :planet_id, :planet_name, :planet_roman, :solar_system_id, :solar_system, :security, :type_id, :is_temperate, :cached_at
                        )
                        ON CONFLICT(planet_id) DO UPDATE SET
                            planet_name = excluded.planet_name,
                            planet_roman = excluded.planet_roman,
                            solar_system_id = excluded.solar_system_id,
                            solar_system = excluded.solar_system,
                            security = excluded.security,
                            type_id = excluded.type_id,
                            is_temperate = excluded.is_temperate,
                            cached_at = excluded.cached_at';
            }

            $stmt = $pdo->prepare($sql);
            foreach ($planets as $info) {
                $stmt->execute([
                    ':planet_id'       => (int) $info['planet_id'],
                    ':planet_name'     => (string) $info['planet_name'],
                    ':planet_roman'    => (string) ($info['planet_roman'] ?? ''),
                    ':solar_system_id' => (int) ($info['solar_system_id'] ?? 0),
                    ':solar_system'    => (string) ($info['solar_system'] ?? 'Unknown'),
                    ':security'        => (float) ($info['security'] ?? 0.0),
                    ':type_id'         => (int) ($info['type_id'] ?? 0),
                    ':is_temperate'    => !empty($info['is_temperate']) ? 1 : 0,
                    ':cached_at'       => $now,
                ]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCachedPlanet(int $planetId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM anartel_planet_cache WHERE planet_id = :pid LIMIT 1');
        $stmt->execute([':pid' => $planetId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['planet_id'] = (int) $row['planet_id'];
        $row['solar_system_id'] = (int) $row['solar_system_id'];
        $row['security'] = (float) $row['security'];
        $row['type_id'] = (int) $row['type_id'];
        $row['is_temperate'] = (bool) $row['is_temperate'];
        $row['structure_name'] = 'Orbital Skyhook - ' . $row['planet_name'];
        return $row;
    }

    /**
     * @param array<string, mixed> $info
     */
    public function saveCachedPlanet(array $info): void
    {
        $this->saveCachedPlanetsBulk([$info]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getBaselines(?int $corporationId = null): array
    {
        if ($corporationId !== null && $corporationId > 0) {
            $stmt = $this->pdo()->prepare(
                'SELECT * FROM anartel_temperate_baselines
                 WHERE corporation_id = :corp OR corporation_id IS NULL
                 ORDER BY solar_system ASC, name ASC'
            );
            $stmt->execute([':corp' => $corporationId]);
        } else {
            $stmt = $this->pdo()->query(
                'SELECT * FROM anartel_temperate_baselines ORDER BY solar_system ASC, name ASC'
            );
        }

        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['corporation_id'] = $row['corporation_id'] !== null ? (int) $row['corporation_id'] : null;
            $row['planet_id'] = (int) $row['planet_id'];
            $row['skyhook_id'] = $row['skyhook_id'] !== null ? (int) $row['skyhook_id'] : null;
            $row['solar_system_id'] = $row['solar_system_id'] !== null ? (int) $row['solar_system_id'] : null;
            $row['expected_workforce'] = (int) $row['expected_workforce'];
            $row['last_actual_workforce'] = $row['last_actual_workforce'] !== null ? (int) $row['last_actual_workforce'] : null;
            $row['siphon_percent'] = (float) $row['siphon_percent'];
            $row['security'] = (float) $row['security'];
            $row['is_anarchy'] = (bool) $row['is_anarchy'];
            $row['is_vulnerable'] = (bool) $row['is_vulnerable'];
        }
        return $rows;
    }

    /**
     * Upsert live scan telemetry while never lowering an already established expected_workforce.
     *
     * @param array<string, mixed> $data
     */
    public function upsertBaselineFromScan(array $data): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $pdo = $this->pdo();

        if ($this->isMysql()) {
            $sql = 'INSERT INTO anartel_temperate_baselines (
                        corporation_id, planet_id, skyhook_id, solar_system, solar_system_id,
                        planet_name, planet_roman, name, expected_workforce, last_actual_workforce,
                        last_state, last_theft, siphon_percent, is_anarchy, is_vulnerable,
                        security, last_scanned_at, updated_at
                    ) VALUES (
                        :corporation_id, :planet_id, :skyhook_id, :solar_system, :solar_system_id,
                        :planet_name, :planet_roman, :name, :expected_workforce, :last_actual_workforce,
                        :last_state, :last_theft, :siphon_percent, :is_anarchy, :is_vulnerable,
                        :security, :last_scanned_at, :updated_at
                    )
                    ON DUPLICATE KEY UPDATE
                        corporation_id = COALESCE(VALUES(corporation_id), corporation_id),
                        skyhook_id = COALESCE(VALUES(skyhook_id), skyhook_id),
                        solar_system = VALUES(solar_system),
                        solar_system_id = COALESCE(VALUES(solar_system_id), solar_system_id),
                        planet_name = VALUES(planet_name),
                        planet_roman = VALUES(planet_roman),
                        name = VALUES(name),
                        expected_workforce = GREATEST(expected_workforce, VALUES(expected_workforce)),
                        last_actual_workforce = VALUES(last_actual_workforce),
                        last_state = VALUES(last_state),
                        last_theft = VALUES(last_theft),
                        siphon_percent = VALUES(siphon_percent),
                        is_anarchy = VALUES(is_anarchy),
                        is_vulnerable = VALUES(is_vulnerable),
                        security = VALUES(security),
                        last_scanned_at = VALUES(last_scanned_at),
                        updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO anartel_temperate_baselines (
                        corporation_id, planet_id, skyhook_id, solar_system, solar_system_id,
                        planet_name, planet_roman, name, expected_workforce, last_actual_workforce,
                        last_state, last_theft, siphon_percent, is_anarchy, is_vulnerable,
                        security, last_scanned_at, updated_at
                    ) VALUES (
                        :corporation_id, :planet_id, :skyhook_id, :solar_system, :solar_system_id,
                        :planet_name, :planet_roman, :name, :expected_workforce, :last_actual_workforce,
                        :last_state, :last_theft, :siphon_percent, :is_anarchy, :is_vulnerable,
                        :security, :last_scanned_at, :updated_at
                    )
                    ON CONFLICT(planet_id) DO UPDATE SET
                        corporation_id = COALESCE(excluded.corporation_id, anartel_temperate_baselines.corporation_id),
                        skyhook_id = COALESCE(excluded.skyhook_id, anartel_temperate_baselines.skyhook_id),
                        solar_system = excluded.solar_system,
                        solar_system_id = COALESCE(excluded.solar_system_id, anartel_temperate_baselines.solar_system_id),
                        planet_name = excluded.planet_name,
                        planet_roman = excluded.planet_roman,
                        name = excluded.name,
                        expected_workforce = MAX(anartel_temperate_baselines.expected_workforce, excluded.expected_workforce),
                        last_actual_workforce = excluded.last_actual_workforce,
                        last_state = excluded.last_state,
                        last_theft = excluded.last_theft,
                        siphon_percent = excluded.siphon_percent,
                        is_anarchy = excluded.is_anarchy,
                        is_vulnerable = excluded.is_vulnerable,
                        security = excluded.security,
                        last_scanned_at = excluded.last_scanned_at,
                        updated_at = excluded.updated_at';
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':corporation_id'        => $data['corporation_id'] ?? null,
            ':planet_id'             => (int) $data['planet_id'],
            ':skyhook_id'            => $data['skyhook_id'] ?? null,
            ':solar_system'          => (string) ($data['solar_system'] ?? 'Unknown'),
            ':solar_system_id'       => $data['solar_system_id'] ?? null,
            ':planet_name'           => (string) ($data['planet_name'] ?? $data['name'] ?? ''),
            ':planet_roman'          => (string) ($data['planet_roman'] ?? ''),
            ':name'                  => (string) ($data['name'] ?? 'Orbital Skyhook'),
            ':expected_workforce'    => (int) ($data['expected_workforce'] ?? 0),
            ':last_actual_workforce' => $data['last_actual_workforce'] ?? null,
            ':last_state'            => (string) ($data['last_state'] ?? 'ONLINE'),
            ':last_theft'            => (string) ($data['last_theft'] ?? 'Optimal'),
            ':siphon_percent'        => (float) ($data['siphon_percent'] ?? 0.0),
            ':is_anarchy'            => !empty($data['is_anarchy']) ? 1 : 0,
            ':is_vulnerable'         => !empty($data['is_vulnerable']) ? 1 : 0,
            ':security'              => (float) ($data['security'] ?? 0.0),
            ':last_scanned_at'       => $now,
            ':updated_at'            => $now,
        ]);
    }

    public function updateBaselineExpectedWorkforce(int $planetId, int $expectedWorkforce): bool
    {
        $stmt = $this->pdo()->prepare(
            'UPDATE anartel_temperate_baselines
             SET expected_workforce = :expected, updated_at = :updated_at
             WHERE planet_id = :planet_id'
        );
        $stmt->execute([
            ':expected'   => max(1, $expectedWorkforce),
            ':updated_at' => gmdate('Y-m-d H:i:s'),
            ':planet_id'  => $planetId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Bulk import baselines exported from SeAT anartel_temperate_baselines.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function importBaselines(array $rows): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        $imported = 0;

        try {
            if ($this->isMysql()) {
                $sql = 'INSERT INTO anartel_temperate_baselines (
                            corporation_id, planet_id, skyhook_id, solar_system, solar_system_id,
                            planet_name, planet_roman, name, expected_workforce, last_actual_workforce,
                            last_state, last_theft, siphon_percent, is_anarchy, is_vulnerable,
                            security, last_scanned_at, updated_at
                        ) VALUES (
                            :corporation_id, :planet_id, :skyhook_id, :solar_system, :solar_system_id,
                            :planet_name, :planet_roman, :name, :expected_workforce, :last_actual_workforce,
                            :last_state, :last_theft, :siphon_percent, :is_anarchy, :is_vulnerable,
                            :security, :last_scanned_at, :updated_at
                        )
                        ON DUPLICATE KEY UPDATE
                            corporation_id = COALESCE(VALUES(corporation_id), corporation_id),
                            skyhook_id = COALESCE(VALUES(skyhook_id), skyhook_id),
                            solar_system = VALUES(solar_system),
                            solar_system_id = COALESCE(VALUES(solar_system_id), solar_system_id),
                            planet_name = COALESCE(VALUES(planet_name), planet_name),
                            planet_roman = COALESCE(VALUES(planet_roman), planet_roman),
                            name = VALUES(name),
                            expected_workforce = VALUES(expected_workforce),
                            security = VALUES(security),
                            updated_at = VALUES(updated_at)';
            } else {
                $sql = 'INSERT INTO anartel_temperate_baselines (
                            corporation_id, planet_id, skyhook_id, solar_system, solar_system_id,
                            planet_name, planet_roman, name, expected_workforce, last_actual_workforce,
                            last_state, last_theft, siphon_percent, is_anarchy, is_vulnerable,
                            security, last_scanned_at, updated_at
                        ) VALUES (
                            :corporation_id, :planet_id, :skyhook_id, :solar_system, :solar_system_id,
                            :planet_name, :planet_roman, :name, :expected_workforce, :last_actual_workforce,
                            :last_state, :last_theft, :siphon_percent, :is_anarchy, :is_vulnerable,
                            :security, :last_scanned_at, :updated_at
                        )
                        ON CONFLICT(planet_id) DO UPDATE SET
                            corporation_id = COALESCE(excluded.corporation_id, anartel_temperate_baselines.corporation_id),
                            skyhook_id = COALESCE(excluded.skyhook_id, anartel_temperate_baselines.skyhook_id),
                            solar_system = excluded.solar_system,
                            solar_system_id = COALESCE(excluded.solar_system_id, anartel_temperate_baselines.solar_system_id),
                            planet_name = COALESCE(excluded.planet_name, anartel_temperate_baselines.planet_name),
                            planet_roman = COALESCE(excluded.planet_roman, anartel_temperate_baselines.planet_roman),
                            name = excluded.name,
                            expected_workforce = excluded.expected_workforce,
                            security = excluded.security,
                            updated_at = excluded.updated_at';
            }

            $stmt = $pdo->prepare($sql);
            foreach ($rows as $row) {
                $planetId = (int) ($row['planet_id'] ?? 0);
                $expected = (int) ($row['expected_workforce'] ?? 0);
                if ($planetId <= 0 || $expected <= 0) {
                    continue;
                }

                $skyhookId = (int) ($row['real_structure_id'] ?? $row['skyhook_id'] ?? 0);
                $planetName = (string) ($row['planet_name'] ?? $row['name'] ?? ('Planet #' . $planetId));
                $name = (string) ($row['name'] ?? ('Orbital Skyhook - ' . $planetName));

                $stmt->execute([
                    ':corporation_id'        => !empty($row['corporation_id']) ? (int) $row['corporation_id'] : null,
                    ':planet_id'             => $planetId,
                    ':skyhook_id'            => $skyhookId > 0 ? $skyhookId : null,
                    ':solar_system'          => (string) ($row['solar_system'] ?? 'Unknown'),
                    ':solar_system_id'       => !empty($row['solar_system_id']) ? (int) $row['solar_system_id'] : null,
                    ':planet_name'           => $planetName,
                    ':planet_roman'          => (string) ($row['planet_roman'] ?? ''),
                    ':name'                  => $name,
                    ':expected_workforce'    => $expected,
                    ':last_actual_workforce' => isset($row['last_actual_workforce']) ? (int) $row['last_actual_workforce'] : $expected,
                    ':last_state'            => (string) ($row['last_state'] ?? 'ONLINE'),
                    ':last_theft'            => (string) ($row['last_theft'] ?? 'Optimal'),
                    ':siphon_percent'        => (float) ($row['siphon_percent'] ?? 0.0),
                    ':is_anarchy'            => !empty($row['is_anarchy']) ? 1 : 0,
                    ':is_vulnerable'         => !empty($row['is_vulnerable']) ? 1 : 0,
                    ':security'              => (float) ($row['security'] ?? 0.0),
                    ':last_scanned_at'       => $row['last_scanned_at'] ?? null,
                    ':updated_at'            => $now,
                ]);
                $imported++;
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $imported;
    }

    /**
     * @param array<string, mixed> $report
     * @param array<int, array<string, mixed>> $skyhooks
     */
    public function createReport(array $report, array $skyhooks): int
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();

        try {
            $now = gmdate('Y-m-d H:i:s');
            $stmt = $pdo->prepare(
                'INSERT INTO anartel_reports (
                    triggered_by_player_id, triggered_by_name, report_type, corporation_id,
                    sender_character_id, sender_character_name, pilot_recipients, resolved_recipients_json,
                    total_skyhooks, vulnerable_count, anarchy_count, theft_count,
                    mail_dispatched, mail_status, mail_response, diagnostics_json, created_at
                ) VALUES (
                    :player_id, :player_name, :report_type, :corporation_id,
                    :sender_id, :sender_name, :pilot_recipients, :resolved_recipients_json,
                    :total, :vulnerable, :anarchy, :theft,
                    :mail_dispatched, :mail_status, :mail_response, :diagnostics_json, :created_at
                )'
            );

            $stmt->execute([
                ':player_id'                => $report['triggered_by_player_id'] ?? null,
                ':player_name'              => $report['triggered_by_name'] ?? null,
                ':report_type'              => (string) ($report['report_type'] ?? 'ESI_TEMPERATE'),
                ':corporation_id'           => $report['corporation_id'] ?? null,
                ':sender_id'                => $report['sender_character_id'] ?? null,
                ':sender_name'              => $report['sender_character_name'] ?? null,
                ':pilot_recipients'         => $report['pilot_recipients'] ?? null,
                ':resolved_recipients_json' => json_encode($report['resolved_recipients'] ?? []),
                ':total'                    => (int) ($report['total_skyhooks'] ?? count($skyhooks)),
                ':vulnerable'               => (int) ($report['vulnerable_count'] ?? 0),
                ':anarchy'                  => (int) ($report['anarchy_count'] ?? 0),
                ':theft'                    => (int) ($report['theft_count'] ?? 0),
                ':mail_dispatched'          => !empty($report['mail_dispatched']) ? 1 : 0,
                ':mail_status'              => (string) ($report['mail_status'] ?? 'NOT_DISPATCHED'),
                ':mail_response'            => $report['mail_response'] ?? null,
                ':diagnostics_json'         => json_encode($report['diagnostics'] ?? []),
                ':created_at'               => $now,
            ]);

            $reportId = (int) $pdo->lastInsertId();

            $shStmt = $pdo->prepare(
                'INSERT INTO anartel_skyhooks (
                    report_id, solar_system, solar_system_id, planet_id, skyhook_id, name,
                    security, state, harvest, actual_workforce, expected_workforce, theft,
                    is_anarchy, is_vulnerable
                ) VALUES (
                    :report_id, :solar_system, :solar_system_id, :planet_id, :skyhook_id, :name,
                    :security, :state, :harvest, :actual_workforce, :expected_workforce, :theft,
                    :is_anarchy, :is_vulnerable
                )'
            );

            foreach ($skyhooks as $sh) {
                $shStmt->execute([
                    ':report_id'          => $reportId,
                    ':solar_system'       => (string) ($sh['solar_system'] ?? 'Unknown'),
                    ':solar_system_id'    => $sh['solar_system_id'] ?? null,
                    ':planet_id'          => $sh['planet_id'] ?? null,
                    ':skyhook_id'         => $sh['skyhook_id'] ?? null,
                    ':name'               => (string) ($sh['name'] ?? 'Orbital Skyhook'),
                    ':security'           => (float) ($sh['security'] ?? 0.0),
                    ':state'              => (string) ($sh['state'] ?? 'ONLINE'),
                    ':harvest'            => (string) ($sh['harvest'] ?? ''),
                    ':actual_workforce'   => $sh['actual_workforce'] ?? null,
                    ':expected_workforce' => $sh['expected_workforce'] ?? null,
                    ':theft'              => (string) ($sh['theft'] ?? 'Optimal'),
                    ':is_anarchy'         => !empty($sh['is_anarchy']) ? 1 : 0,
                    ':is_vulnerable'      => !empty($sh['is_vulnerable']) ? 1 : 0,
                ]);
            }

            $pdo->commit();
            return $reportId;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $resolvedRecipients
     */
    public function updateReportMailStatus(
        int $reportId,
        bool $dispatched,
        string $status,
        ?string $response,
        array $resolvedRecipients,
        string $pilotRecipients,
    ): void {
        $stmt = $this->pdo()->prepare(
            'UPDATE anartel_reports
             SET mail_dispatched = :dispatched,
                 mail_status = :status,
                 mail_response = :response,
                 resolved_recipients_json = :resolved_json,
                 pilot_recipients = :pilot_recipients
             WHERE id = :id'
        );
        $stmt->execute([
            ':dispatched'       => $dispatched ? 1 : 0,
            ':status'           => $status,
            ':response'         => $response,
            ':resolved_json'    => json_encode($resolvedRecipients),
            ':pilot_recipients' => $pilotRecipients,
            ':id'               => $reportId,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLatestReport(): ?array
    {
        $stmt = $this->pdo()->query('SELECT id FROM anartel_reports ORDER BY id DESC LIMIT 1');
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return $this->getReportById((int) $row['id']);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getReportById(int $reportId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM anartel_reports WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $reportId]);
        $report = $stmt->fetch();
        if (!$report) {
            return null;
        }

        $shStmt = $this->pdo()->prepare('SELECT * FROM anartel_skyhooks WHERE report_id = :id ORDER BY is_anarchy DESC, is_vulnerable DESC, solar_system ASC, name ASC');
        $shStmt->execute([':id' => $reportId]);
        $skyhooks = $shStmt->fetchAll();

        foreach ($skyhooks as &$sh) {
            $sh['id'] = (int) $sh['id'];
            $sh['report_id'] = (int) $sh['report_id'];
            $sh['solar_system_id'] = $sh['solar_system_id'] !== null ? (int) $sh['solar_system_id'] : 0;
            $sh['planet_id'] = $sh['planet_id'] !== null ? (int) $sh['planet_id'] : 0;
            $sh['skyhook_id'] = $sh['skyhook_id'] !== null ? (int) $sh['skyhook_id'] : 0;
            $sh['security'] = (float) $sh['security'];
            $sh['actual_workforce'] = $sh['actual_workforce'] !== null ? (int) $sh['actual_workforce'] : null;
            $sh['expected_workforce'] = $sh['expected_workforce'] !== null ? (int) $sh['expected_workforce'] : null;
            $sh['is_anarchy'] = (bool) $sh['is_anarchy'];
            $sh['is_vulnerable'] = (bool) $sh['is_vulnerable'];
        }

        $report['id'] = (int) $report['id'];
        $report['corporation_id'] = $report['corporation_id'] !== null ? (int) $report['corporation_id'] : null;
        $report['sender_character_id'] = $report['sender_character_id'] !== null ? (int) $report['sender_character_id'] : null;
        $report['total_skyhooks'] = (int) $report['total_skyhooks'];
        $report['vulnerable_count'] = (int) $report['vulnerable_count'];
        $report['anarchy_count'] = (int) $report['anarchy_count'];
        $report['theft_count'] = (int) $report['theft_count'];
        $report['mail_dispatched'] = (bool) $report['mail_dispatched'];
        $report['resolved_recipients'] = json_decode((string) ($report['resolved_recipients_json'] ?? '[]'), true) ?: [];
        $report['diagnostics'] = json_decode((string) ($report['diagnostics_json'] ?? '[]'), true) ?: [];
        $report['skyhooks'] = $skyhooks;
        unset($report['resolved_recipients_json'], $report['diagnostics_json']);

        return $report;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecentReports(int $limit = 30): array
    {
        $stmt = $this->pdo()->prepare(
            'SELECT id, triggered_by_name, report_type, corporation_id, sender_character_id,
                    sender_character_name, pilot_recipients, total_skyhooks, vulnerable_count,
                    anarchy_count, theft_count, mail_dispatched, mail_status, created_at
             FROM anartel_reports
             ORDER BY id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['corporation_id'] = $row['corporation_id'] !== null ? (int) $row['corporation_id'] : null;
            $row['sender_character_id'] = $row['sender_character_id'] !== null ? (int) $row['sender_character_id'] : null;
            $row['total_skyhooks'] = (int) $row['total_skyhooks'];
            $row['vulnerable_count'] = (int) $row['vulnerable_count'];
            $row['anarchy_count'] = (int) $row['anarchy_count'];
            $row['theft_count'] = (int) $row['theft_count'];
            $row['mail_dispatched'] = (bool) $row['mail_dispatched'];
        }

        return $rows;
    }
}
