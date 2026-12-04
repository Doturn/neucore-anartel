<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL\Services;

use Enqueue\Dbal\DbalConnectionFactory;
use Enqueue\Dbal\DbalContext;
use Interop\Queue\Consumer;
use RuntimeException;

/**
 * Enqueue DBAL wrapper for AnarTEL background scan queuing.
 *
 * Reuses the plugin's existing isolated PDO connection configuration (`db_dsn`,
 * `db_user`, `db_password`, or SQLite `db_path`) to provision and operate the
 * `anartel_scans` queue inside the `enqueue` table.
 */
class ScanQueueService
{
    public const QUEUE_NAME = 'anartel_scans';

    private ?DbalConnectionFactory $connectionFactory = null;
    private ?DbalContext $context = null;
    private bool $tableEnsured = false;

    public function __construct(
        private readonly string $dbPath = '/var/www/anartel-data/anartel.sqlite',
        private readonly string $dbDsn = '',
        private readonly string $dbUser = '',
        private readonly string $dbPassword = '',
    ) {
    }

    /**
     * Enqueues a scan job JSON payload onto the `anartel_scans` queue.
     *
     * Expected keys:
     * - `type`: `'manual'` or `'scheduled'`
     * - `sender_id`: int
     * - `player_id`: int
     * - `expected_override`: ?int
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueScan(array $payload): void
    {
        $normalized = [
            'type'              => ($payload['type'] ?? 'manual') === 'scheduled' ? 'scheduled' : 'manual',
            'sender_id'         => (int) ($payload['sender_id'] ?? 0),
            'player_id'         => (int) ($payload['player_id'] ?? 0),
            'expected_override' => isset($payload['expected_override']) && (int) $payload['expected_override'] > 0
                ? (int) $payload['expected_override']
                : null,
        ];
        if (isset($payload['job_id']) && (int) $payload['job_id'] > 0) {
            $normalized['job_id'] = (int) $payload['job_id'];
        }

        $body = json_encode($normalized, JSON_THROW_ON_ERROR);
        $context = $this->getContext();
        $queue = $context->createQueue(self::QUEUE_NAME);
        $message = $context->createMessage($body);

        $context->createProducer()->send($queue, $message);
    }

    /**
     * Returns the Interop Queue Consumer for the `anartel_scans` queue.
     */
    public function createConsumer(): Consumer
    {
        $context = $this->getContext();
        $queue = $context->createQueue(self::QUEUE_NAME);

        return $context->createConsumer($queue);
    }

    /**
     * Closes and clears cached DBAL connection/context instances (useful after transient DB errors).
     */
    public function reset(): void
    {
        if ($this->connectionFactory !== null) {
            try {
                $this->connectionFactory->close();
            } catch (\Throwable) {
                // Ignore close failures on already-dropped connections.
            }
        }

        $this->connectionFactory = null;
        $this->context = null;
        $this->tableEnsured = false;
    }

    private function getContext(): DbalContext
    {
        if ($this->context === null) {
            if ($this->connectionFactory === null) {
                $this->connectionFactory = new DbalConnectionFactory([
                    'connection'       => $this->buildDbalConnectionConfig(),
                    'table_name'       => 'enqueue',
                    'polling_interval' => 1000,
                    'lazy'             => true,
                ]);
            }

            $this->context = $this->connectionFactory->createContext();
        }

        if (!$this->tableEnsured) {
            $this->context->createDataBaseTable();
            $this->tableEnsured = true;
        }

        return $this->context;
    }

    /**
     * Converts the plugin's PDO DSN / SQLite path settings into a Doctrine DBAL connection array.
     *
     * @return array<string, mixed>
     */
    private function buildDbalConnectionConfig(): array
    {
        $dsn = trim($this->dbDsn);
        if ($dsn === '') {
            $this->ensureSqliteDirectory($this->dbPath);

            return [
                'driver' => 'pdo_sqlite',
                'path'   => $this->dbPath,
            ];
        }

        $colonPos = strpos($dsn, ':');
        if ($colonPos === false) {
            throw new RuntimeException('Invalid db_dsn format: missing driver prefix.');
        }

        $driver = strtolower(substr($dsn, 0, $colonPos));
        $rest = substr($dsn, $colonPos + 1);

        if ($driver === 'sqlite') {
            $sqlitePath = trim($rest);
            if ($sqlitePath === '') {
                $sqlitePath = $this->dbPath;
            }
            if ($sqlitePath !== ':memory:') {
                $this->ensureSqliteDirectory($sqlitePath);
            }

            return [
                'driver' => 'pdo_sqlite',
                'path'   => $sqlitePath,
            ];
        }

        if ($driver !== 'mysql') {
            throw new RuntimeException(sprintf('Unsupported db_dsn driver "%s" for ScanQueueService (supported: mysql, sqlite).', $driver));
        }

        $params = $this->parsePdoDsnKeyValues($rest);
        $config = [
            'driver'   => 'pdo_mysql',
            'user'     => $this->dbUser,
            'password' => $this->dbPassword,
            'charset'  => $params['charset'] ?? 'utf8mb4',
        ];

        if (!empty($params['unix_socket'])) {
            $config['unix_socket'] = $params['unix_socket'];
        } else {
            $config['host'] = $params['host'] ?? '127.0.0.1';
            if (isset($params['port']) && $params['port'] !== '') {
                $config['port'] = (int) $params['port'];
            }
        }

        if (isset($params['dbname']) && $params['dbname'] !== '') {
            $config['dbname'] = $params['dbname'];
        }

        return $config;
    }

    /**
     * @return array<string, string>
     */
    private function parsePdoDsnKeyValues(string $body): array
    {
        $parsed = [];
        foreach (explode(';', $body) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || !str_contains($segment, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $segment, 2);
            $parsed[strtolower(trim($key))] = trim($value);
        }

        return $parsed;
    }

    private function ensureSqliteDirectory(string $path): void
    {
        $dir = dirname($path);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
}
