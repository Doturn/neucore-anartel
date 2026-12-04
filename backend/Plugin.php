<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL;

use Combustyan\AnarTEL\Database\PdoStorage;
use Combustyan\AnarTEL\Services\EsiMailService;
use Combustyan\AnarTEL\Services\ScanQueueService;
use Combustyan\AnarTEL\Services\TemperateSkyhookMonitor;
use Neucore\Plugin\Core\FactoryInterface;
use Neucore\Plugin\Core\OutputInterface;
use Neucore\Plugin\Data\CoreAccount;
use Neucore\Plugin\Data\CoreRole;
use Neucore\Plugin\Data\NavigationItem;
use Neucore\Plugin\Data\PluginConfiguration;
use Neucore\Plugin\GeneralInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

$anartelAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($anartelAutoload)) {
    $anartelLoader = require $anartelAutoload;
    if (is_object($anartelLoader) && method_exists($anartelLoader, 'unregister') && method_exists($anartelLoader, 'register')) {
        // Register after Neucore's autoloader so shared core dependencies
        // (such as doctrine/dbal) never split across versions.
        $anartelLoader->unregister();
        $anartelLoader->register(false);
    }
}

class Plugin implements GeneralInterface
{
    private PdoStorage $storage;
    private ScanQueueService $scanQueue;
    private TemperateSkyhookMonitor $monitor;
    private EsiMailService $mailService;

    /** @var array<string, mixed> */
    private array $pluginConfig = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly PluginConfiguration $configuration,
        private readonly FactoryInterface $factory,
    ) {
        $this->pluginConfig = $this->parseConfigurationData($this->configuration->configurationData);

        $dbDsn = $this->resolveConfigValue('db_dsn', 'ANARTEL_DB_DSN');
        $dbUser = $this->resolveConfigValue('db_user', 'ANARTEL_DB_USER');
        $dbPassword = $this->resolveConfigValue('db_password', 'ANARTEL_DB_PASSWORD');
        $dbPath = $this->resolveConfigValue('db_path', 'ANARTEL_DB_PATH', '/var/www/anartel-data/anartel.sqlite');

        $eveLoginName = $this->resolveConfigValue('eve_login_name', '', 'anartel.director');
        $compatibilityDate = $this->resolveConfigValue('compatibility_date', '', '2026-11-19');

        $this->storage = new PdoStorage($dbPath, $dbDsn, $dbUser, $dbPassword);
        $this->scanQueue = new ScanQueueService($dbPath, $dbDsn, $dbUser, $dbPassword);
        $this->monitor = new TemperateSkyhookMonitor(
            $this->storage,
            $this->factory->getData(),
            $this->factory->getEsiClient(),
            $this->logger,
            $eveLoginName,
            $compatibilityDate,
        );
        $this->mailService = new EsiMailService(
            $this->factory->getEsiClient(),
            $this->logger,
            $eveLoginName,
        );
    }

    public function onConfigurationChange(): void {}

    public function getNavigationItems(): array
    {
        $requiredGroups = $this->configuration->requiredGroups;
        $roles = empty($requiredGroups) ? [CoreRole::PLUGIN_ADMIN, CoreRole::USER_ADMIN, CoreRole::SETTINGS] : [CoreRole::USER];

        return [
            new NavigationItem(
                NavigationItem::PARENT_ROOT,
                'AnarTEL',
                '/index',
                '_self',
                $roles,
                $requiredGroups,
            ),
        ];
    }

    public function request(
        string $name,
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?CoreAccount $coreAccount,
    ): ResponseInterface {
        if (!$this->isAuthorized($coreAccount)) {
            if ($name === 'index') {
                return $response->withHeader('Location', '/')->withStatus(302);
            }
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Unauthorized'], 403);
        }

        if ($name === 'index') {
            return $response
                ->withHeader('Location', "/plugin/anartel/index.html?id={$this->configuration->id}")
                ->withStatus(302);
        }

        $query = $request->getQueryParams();

        if ($name === 'state') {
            return $this->handleState($response, $coreAccount, $query);
        }

        if ($name === 'report') {
            $reportId = (int) ($query['report_id'] ?? 0);
            $report = $reportId > 0 ? $this->storage->getReportById($reportId) : $this->storage->getLatestReport();
            if (!$report) {
                return $this->jsonResponse($response, ['success' => false, 'error' => 'Report not found.'], 404);
            }
            $stats = $this->buildStatsFromReport($report);
            $mailPreview = $this->mailService->formatEarlyWarningMailBody(
                $report['skyhooks'],
                $stats,
                (string) ($report['sender_character_name'] ?? 'Director'),
                true,
            );
            return $this->jsonResponse($response, [
                'success'     => true,
                'report'      => $report,
                'stats'       => $stats,
                'mailPreview' => $mailPreview,
            ]);
        }

        // State-changing endpoints require valid per-user CSRF token
        if (!$this->verifyCsrf($request, $coreAccount)) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Invalid or expired CSRF token. Refresh the page.'], 403);
        }

        if ($name === 'scan') {
            return $this->handleScan($response, $coreAccount, $query);
        }

        if ($name === 'scan-status') {
            return $this->jsonResponse($response, [
                'success' => true,
                'status'  => $this->storage->getLatestScanJobStatus(),
            ]);
        }

        if ($name === 'save-settings') {
            return $this->handleSaveSettings($response, $query);
        }

        if ($name === 'dispatch-mail') {
            return $this->handleDispatchMail($response, $query);
        }

        if ($name === 'update-baseline') {
            return $this->handleUpdateBaseline($response, $query);
        }

        if ($name === 'import-baselines') {
            return $this->handleImportBaselines($response, $query);
        }

        return $this->jsonResponse($response, ['success' => false, 'error' => 'Unknown plugin endpoint.'], 404);
    }

    public function command(array $arguments, array $options, OutputInterface $output): void
    {
        $subcommand = $arguments[0] ?? 'scan';

        if ($subcommand === 'import-baselines') {
            $filePath = $arguments[1] ?? ($options['file'] ?? '');
            if ($filePath === '' || !is_file($filePath)) {
                $output->writeLine('Usage: bin/console plugin <id> import-baselines /path/to/baselines.json');
                return;
            }
            $decoded = json_decode((string) file_get_contents($filePath), true);
            if (!is_array($decoded)) {
                $output->writeLine('Failed to parse JSON array from ' . $filePath);
                return;
            }
            $count = $this->storage->importBaselines($decoded);
            $output->writeLine("Imported/updated {$count} Temperate planet baselines.");
            return;
        }

        if ($subcommand === 'worker') {
            $this->runQueueWorker($output);
            return;
        }

        if ($subcommand === 'scan') {
            $senderId = $this->resolveScheduledSenderId();
            if ($senderId <= 0) {
                $output->writeLine('No valid Director character found for EVE Login: ' . ($this->pluginConfig['eve_login_name'] ?? 'anartel.director'));
                return;
            }

            $sync = array_key_exists('sync', $options);
            if ($sync) {
                $job = $this->storage->acquireScheduledScanJob($senderId);
                if ($job === null) {
                    $output->writeLine('Scheduled scan skipped: another scan job is already queued or running.');
                    return;
                }

                $jobId = (int) $job['id'];
                try {
                    $result = $this->executeScheduledScanJob($senderId);
                    $this->storage->completeScanJob($jobId, $result['report_id']);
                    $output->writeLine(sprintf(
                        'Scan #%d complete: total=%d, anarchy=%d, vulnerable=%d, mail=%s',
                        $result['report_id'],
                        $result['total'],
                        $result['anarchy'],
                        $result['vulnerable'],
                        $result['mail_status'],
                    ));
                } catch (\Throwable $e) {
                    $this->storage->failScanJob($jobId, $e->getMessage());
                    $output->writeLine('Scheduled scan failed: ' . $e->getMessage());
                }
                return;
            }

            $created = false;
            $job = $this->storage->enqueueScheduledScanJob($senderId, 600, $created);
            if (!$created) {
                $output->writeLine('Scheduled scan already queued (job #' . ($job['id'] ?? '?') . ').');
                return;
            }

            $jobId = (int) $job['id'];
            try {
                $this->scanQueue->enqueueScan([
                    'type'              => 'scheduled',
                    'sender_id'         => $senderId,
                    'player_id'         => 0,
                    'expected_override' => null,
                    'job_id'            => $jobId,
                ]);
                $output->writeLine("Enqueued scheduled scan job #{$jobId} onto queue \"" . ScanQueueService::QUEUE_NAME . '".');
            } catch (\Throwable $e) {
                $this->storage->failScanJob($jobId, 'Failed to enqueue scheduled scan: ' . $e->getMessage());
                $output->writeLine('Failed to enqueue scheduled scan: ' . $e->getMessage());
            }
            return;
        }

        $output->writeLine("Unknown subcommand '{$subcommand}'. Supported: worker, scan, import-baselines");
    }

    private function runQueueWorker(OutputInterface $output): void
    {
        $shouldStop = false;
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stopHandler = static function () use (&$shouldStop): void {
                $shouldStop = true;
            };
            pcntl_signal(SIGTERM, $stopHandler);
            pcntl_signal(SIGINT, $stopHandler);
        }

        $output->writeLine('AnarTEL worker listening on queue "' . ScanQueueService::QUEUE_NAME . '"...');
        $consumer = null;

        while (!$shouldStop) {
            $message = null;
            try {
                if ($consumer === null) {
                    $consumer = $this->scanQueue->createConsumer();
                }
                $message = $consumer->receive(5000);
            } catch (\Throwable $e) {
                $output->writeLine('Worker queue transport error: ' . $e->getMessage() . ' (reconnecting...)');
                $consumer = null;
                $this->scanQueue->reset();
                for ($i = 0; $i < 4 && !$shouldStop; $i++) {
                    usleep(500000);
                }
                continue;
            }

            if ($message === null) {
                continue;
            }

            $jobId = 0;
            try {
                $payload = json_decode($message->getBody(), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($payload)) {
                    throw new \RuntimeException('Invalid queue message payload: expected JSON object.');
                }

                $type = (string) ($payload['type'] ?? 'manual');
                $senderId = (int) ($payload['sender_id'] ?? 0);
                $playerId = (int) ($payload['player_id'] ?? 0);
                $expectedOverride = isset($payload['expected_override']) && (int) $payload['expected_override'] > 0
                    ? (int) $payload['expected_override']
                    : null;
                $jobId = (int) ($payload['job_id'] ?? 0);

                if (!in_array($type, ['manual', 'scheduled'], true)) {
                    throw new \RuntimeException("Unsupported scan job type: {$type}");
                }

                // Refresh PDO connection after long idle intervals in persistent worker mode.
                $this->storage->reconnect();

                if ($jobId > 0) {
                    $this->storage->startScanJob($jobId);
                } elseif ($type === 'scheduled') {
                    if ($senderId <= 0) {
                        throw new \RuntimeException('Invalid sender character ID for scheduled scan.');
                    }
                    $job = $this->storage->acquireScheduledScanJob($senderId);
                    $jobId = $job !== null ? (int) $job['id'] : 0;
                } else {
                    if ($senderId <= 0) {
                        throw new \RuntimeException('Invalid sender character ID.');
                    }
                    $created = false;
                    $job = $this->storage->enqueueScanJob($senderId, $playerId, $expectedOverride, 600, $created);
                    $jobId = (int) ($job['id'] ?? 0);
                    if ($jobId > 0) {
                        $this->storage->startScanJob($jobId);
                    }
                }

                if ($type === 'scheduled') {
                    $result = $this->executeScheduledScanJob($senderId);
                    if ($jobId > 0) {
                        $this->storage->completeScanJob($jobId, $result['report_id']);
                    }
                    $output->writeLine(sprintf(
                        'Scheduled scan #%d complete: total=%d, anarchy=%d, vulnerable=%d, mail=%s',
                        $result['report_id'],
                        $result['total'],
                        $result['anarchy'],
                        $result['vulnerable'],
                        $result['mail_status'],
                    ));
                } else {
                    $reportId = $this->executeManualScanJob($senderId, $playerId, $expectedOverride);
                    if ($jobId > 0) {
                        $this->storage->completeScanJob($jobId, $reportId);
                    }
                    $output->writeLine("Queued scan #{$reportId} complete" . ($jobId > 0 ? " (job #{$jobId})." : '.'));
                }

                $consumer->acknowledge($message);
            } catch (\Throwable $e) {
                if ($jobId > 0) {
                    try {
                        $this->storage->reconnect();
                        $this->storage->failScanJob($jobId, $e->getMessage());
                    } catch (\Throwable) {
                        // Best-effort status update on failure.
                    }
                }

                try {
                    $consumer?->reject($message, false);
                } catch (\Throwable) {
                    $consumer = null;
                    $this->scanQueue->reset();
                }

                $output->writeLine(($jobId > 0 ? "Scan job #{$jobId} failed: " : 'Scan job failed: ') . $e->getMessage());
            }
        }

        $this->scanQueue->reset();
        $output->writeLine('AnarTEL worker shutting down cleanly.');
    }

    private function resolveScheduledSenderId(): int
    {
        $defaultRecipients = (string) ($this->pluginConfig['default_recipients'] ?? '');
        $settings = $this->storage->getAutomationSettings($defaultRecipients);
        $directors = $this->monitor->getDirectorCharacters();

        $senderId = $settings['character_id'];
        if ($senderId <= 0 && !empty($directors)) {
            $senderId = (int) $directors[0]['id'];
        }

        return $senderId;
    }

    private function executeManualScanJob(int $senderId, int $playerId, ?int $expectedOverride): int
    {
        if ($senderId <= 0) {
            throw new \RuntimeException('Invalid sender character ID.');
        }

        $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
        if (!in_array($senderId, $allowedDirectors, true)) {
            throw new \RuntimeException('Selected character is not authorized under the Director EVE login.');
        }

        $playerName = $playerId > 0
            ? ($this->factory->getAccount()->getAccount($playerId)?->playerName ?? 'Web User')
            : 'Web User';

        $scan = $this->monitor->scanTemperateSkyhooks($senderId, $expectedOverride);
        if (empty($scan['success'])) {
            throw new \RuntimeException((string) ($scan['error'] ?? 'ESI scan failed.'));
        }

        $stats = $scan['stats'];
        $skyhooks = $scan['skyhooks'];
        $senderName = (string) ($scan['sender_name'] ?? ('Character #' . $senderId));

        return $this->storage->createReport([
            'triggered_by_player_id' => $playerId,
            'triggered_by_name'      => $playerName,
            'report_type'            => 'ESI_TEMPERATE',
            'corporation_id'         => $scan['corporation_id'] ?? null,
            'sender_character_id'    => $senderId,
            'sender_character_name'  => $senderName,
            'pilot_recipients'       => '',
            'resolved_recipients'    => [],
            'total_skyhooks'         => $stats['total'],
            'vulnerable_count'       => $stats['vulnerable'],
            'anarchy_count'          => $stats['anarchy'],
            'theft_count'            => $stats['theft'],
            'mail_dispatched'        => false,
            'mail_status'            => 'NOT_DISPATCHED',
            'mail_response'          => null,
            'diagnostics'            => $scan['diagnostics'] ?? [],
        ], $skyhooks);
    }

    /**
     * @return array{report_id: int, total: int, anarchy: int, vulnerable: int, mail_status: string}
     */
    private function executeScheduledScanJob(int $senderId): array
    {
        if ($senderId <= 0) {
            throw new \RuntimeException('Invalid sender character ID.');
        }

        $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
        if (!in_array($senderId, $allowedDirectors, true)) {
            throw new \RuntimeException('Selected character is not authorized under the Director EVE login.');
        }

        $defaultRecipients = (string) ($this->pluginConfig['default_recipients'] ?? '');
        $settings = $this->storage->getAutomationSettings($defaultRecipients);

        $scan = $this->monitor->scanTemperateSkyhooks($senderId);
        if (empty($scan['success'])) {
            throw new \RuntimeException((string) ($scan['error'] ?? 'Unknown error'));
        }

        $stats = $scan['stats'];
        $skyhooks = $scan['skyhooks'];
        $senderName = (string) ($scan['sender_name'] ?? ('Character #' . $senderId));

        $mailDispatched = false;
        $mailStatus = 'SKIPPED_OPTIMAL';
        $mailResponse = '0 Anarchy detected; silent completion.';
        $resolvedRecipients = [];

        if (!empty($scan['from_cache'])) {
            $mailStatus = 'SKIPPED_STALE_CACHE';
            $mailResponse = 'Live ESI returned no skyhooks; skipped automated mail on stale cache fallback.';
        } else {
            $shouldMail = $settings['auto_mail_enabled']
                && trim($settings['recipients']) !== ''
                && (!$settings['mail_anarchy_only'] || $stats['anarchy'] > 0);

            if ($shouldMail) {
                $inputs = preg_split('/[\r\n,]+/', $settings['recipients']) ?: [];
                $resolved = $this->mailService->resolveRecipientsWithMailingLists($inputs, $senderId);
                $resolvedRecipients = $resolved['resolved'];

                if (!empty($resolvedRecipients)) {
                    $subject = "[AnarTEL] SKYHOOK ANARCHY ALERT: {$stats['anarchy']} Deficit(s) Detected";
                    $body = $this->mailService->formatEarlyWarningMailBody(
                        $skyhooks,
                        $stats,
                        $senderName,
                        $settings['mail_anarchy_only'],
                    );
                    $mailResult = $this->mailService->sendSkyhookAlert($senderId, $resolvedRecipients, $subject, $body);
                    $mailDispatched = !empty($mailResult['success']);
                    $mailStatus = $mailDispatched ? 'DISPATCHED' : 'FAILED';
                    $mailResponse = $mailDispatched
                        ? ('Mail ID: ' . ($mailResult['mail_id'] ?? 'sent'))
                        : (string) ($mailResult['error'] ?? 'Unknown mail error');
                } else {
                    $mailStatus = 'NO_VALID_RECIPIENTS';
                    $mailResponse = 'Could not resolve any pilot or mailing list recipient.';
                }
            } elseif (!$settings['auto_mail_enabled']) {
                $mailStatus = 'AUTO_MAIL_DISABLED';
                $mailResponse = 'Automated mailing is disabled.';
            }
        }

        $reportId = $this->storage->createReport([
            'triggered_by_player_id' => 0,
            'triggered_by_name'      => 'CLI Cron',
            'report_type'            => 'ESI_TEMPERATE_AUTO',
            'corporation_id'         => $scan['corporation_id'] ?? null,
            'sender_character_id'    => $senderId,
            'sender_character_name'  => $senderName,
            'pilot_recipients'       => $settings['recipients'],
            'resolved_recipients'    => $resolvedRecipients,
            'total_skyhooks'         => $stats['total'],
            'vulnerable_count'       => $stats['vulnerable'],
            'anarchy_count'          => $stats['anarchy'],
            'theft_count'            => $stats['theft'],
            'mail_dispatched'        => $mailDispatched,
            'mail_status'            => $mailStatus,
            'mail_response'          => $mailResponse,
            'diagnostics'            => $scan['diagnostics'] ?? [],
        ], $skyhooks);

        return [
            'report_id'   => $reportId,
            'total'       => (int) $stats['total'],
            'anarchy'     => (int) $stats['anarchy'],
            'vulnerable'  => (int) $stats['vulnerable'],
            'mail_status' => $mailStatus,
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleState(ResponseInterface $response, CoreAccount $coreAccount, array $query): ResponseInterface
    {
        $defaultRecipients = (string) ($this->pluginConfig['default_recipients'] ?? '');
        $settings = $this->storage->getAutomationSettings($defaultRecipients);
        $directors = $this->monitor->getDirectorCharacters();

        $activeCharId = (int) ($query['character_id'] ?? $settings['character_id']);
        if ($activeCharId <= 0 && !empty($directors)) {
            $activeCharId = (int) $directors[0]['id'];
        }

        $mailingLists = $activeCharId > 0 ? $this->mailService->getCharacterMailingLists($activeCharId) : [];
        $baselines = $this->storage->getBaselines();
        $latestReport = $this->storage->getLatestReport();
        $history = $this->storage->listRecentReports(25);

        $latestStats = null;
        $latestPreview = '';
        if ($latestReport) {
            $latestStats = $this->buildStatsFromReport($latestReport);
            $latestPreview = $this->mailService->formatEarlyWarningMailBody(
                $latestReport['skyhooks'],
                $latestStats,
                (string) ($latestReport['sender_character_name'] ?? 'Director'),
                true,
            );
        }

        return $this->jsonResponse($response, [
            'success'      => true,
            'user'         => [
                'playerId'   => $coreAccount->playerId,
                'playerName' => $coreAccount->playerName,
                'mainName'   => $coreAccount->main?->name ?? $coreAccount->playerName,
                'mainId'     => $coreAccount->main?->id,
            ],
            'csrfToken'    => $this->generateCsrfToken($coreAccount->playerId),
            'eveLoginName' => $this->resolveConfigValue('eve_login_name', '', 'anartel.director'),
            'settings'     => $settings,
            'directors'    => $directors,
            'mailingLists' => $mailingLists,
            'baselines'    => $baselines,
            'baselineCount'=> count($baselines),
            'latestReport' => $latestReport,
            'latestStats'  => $latestStats,
            'mailPreview'  => $latestPreview,
            'history'      => $history,
            'scanStatus'   => $this->storage->getLatestScanJobStatus(),
        ]);
    }

    /**
     * Enqueue a DB-backed scan job and return immediately without blocking HTTP workers.
     *
     * @param array<string, mixed> $query
     */
    private function handleScan(ResponseInterface $response, CoreAccount $coreAccount, array $query): ResponseInterface
    {
        $senderId = (int) ($query['sender_id'] ?? 0);
        if ($senderId <= 0) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Select a valid Director character.'], 400);
        }

        $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
        if (!in_array($senderId, $allowedDirectors, true)) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Selected character is not authorized under the Director EVE login.'], 403);
        }

        $expectedOverride = isset($query['expected_workforce']) && (int) $query['expected_workforce'] > 0
            ? (int) $query['expected_workforce']
            : null;

        $created = false;
        $jobStatus = $this->storage->enqueueScanJob($senderId, (int) $coreAccount->playerId, $expectedOverride, 600, $created);
        if ($created) {
            try {
                $this->scanQueue->enqueueScan([
                    'type'              => 'manual',
                    'sender_id'         => $senderId,
                    'player_id'         => (int) $coreAccount->playerId,
                    'expected_override' => $expectedOverride,
                    'job_id'            => (int) $jobStatus['id'],
                ]);
            } catch (\Throwable $e) {
                $this->storage->failScanJob((int) $jobStatus['id'], 'Failed to queue scan: ' . $e->getMessage());
                return $this->jsonResponse($response, [
                    'success' => false,
                    'error'   => 'Failed to enqueue background scan: ' . $e->getMessage(),
                ], 500);
            }
        }

        return $this->jsonResponse($response, [
            'success' => true,
            'async'   => true,
            'status'  => $jobStatus,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleSaveSettings(ResponseInterface $response, array $query): ResponseInterface
    {
        $characterId = (int) ($query['scan_character_id'] ?? 0);
        if ($characterId > 0) {
            $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
            if (!in_array($characterId, $allowedDirectors, true)) {
                return $this->jsonResponse($response, ['success' => false, 'error' => 'Selected Director character is not authorized under the Director EVE login.'], 403);
            }
        }
        $recipients = trim((string) ($query['scan_recipients'] ?? ''));
        $autoMail = ($query['auto_mail_enabled'] ?? '0') === '1';
        $anarchyOnly = ($query['mail_anarchy_only'] ?? '1') === '1';

        $this->storage->saveAutomationSettings($characterId, $recipients, $autoMail, $anarchyOnly);

        return $this->jsonResponse($response, [
            'success'  => true,
            'settings' => $this->storage->getAutomationSettings(),
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleDispatchMail(ResponseInterface $response, array $query): ResponseInterface
    {
        $reportId = (int) ($query['report_id'] ?? 0);
        $senderId = (int) ($query['sender_id'] ?? 0);
        $recipientInput = trim((string) ($query['recipients'] ?? ''));
        $anarchyOnly = ($query['anarchy_only'] ?? '1') === '1';

        if ($reportId <= 0 || $senderId <= 0 || $recipientInput === '') {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Report ID, Director character, and recipients are required.'], 400);
        }

        $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
        if (!in_array($senderId, $allowedDirectors, true)) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Selected character is not an authorized Director token.'], 403);
        }

        $report = $this->storage->getReportById($reportId);
        if (!$report) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Snapshot report not found.'], 404);
        }

        $inputs = preg_split('/[\r\n,]+/', $recipientInput) ?: [];
        $resolved = $this->mailService->resolveRecipientsWithMailingLists($inputs, $senderId);

        if (empty($resolved['resolved'])) {
            $unresolvedMsg = !empty($resolved['unresolved']) ? ('Unresolved: ' . implode(', ', $resolved['unresolved'])) : 'No valid recipients found.';
            return $this->jsonResponse($response, ['success' => false, 'error' => $unresolvedMsg], 400);
        }

        $stats = $this->buildStatsFromReport($report);

        $senderName = (string) ($report['sender_character_name'] ?? ('Character #' . $senderId));
        $subject = $stats['anarchy'] > 0
            ? "[AnarTEL] SKYHOOK ANARCHY ALERT: {$stats['anarchy']} Deficit(s) Detected"
            : "[AnarTEL] Skyhook Telemetry Report ({$stats['total']} Temperate)";
        $body = $this->mailService->formatEarlyWarningMailBody($report['skyhooks'], $stats, $senderName, $anarchyOnly);

        $sendResult = $this->mailService->sendSkyhookAlert($senderId, $resolved['resolved'], $subject, $body);
        $ok = !empty($sendResult['success']);

        $this->storage->updateReportMailStatus(
            $reportId,
            $ok,
            $ok ? 'DISPATCHED' : 'FAILED',
            $ok ? ('Mail ID: ' . ($sendResult['mail_id'] ?? 'sent')) : (string) ($sendResult['error'] ?? 'Unknown error'),
            $resolved['resolved'],
            $recipientInput,
        );

        return $this->jsonResponse($response, [
            'success'    => $ok,
            'mailId'     => $sendResult['mail_id'] ?? null,
            'error'      => $sendResult['error'] ?? null,
            'resolved'   => $resolved['resolved'],
            'unresolved' => $resolved['unresolved'],
            'report'     => $this->storage->getReportById($reportId),
            'history'    => $this->storage->listRecentReports(25),
        ], $ok ? 200 : 502);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleUpdateBaseline(ResponseInterface $response, array $query): ResponseInterface
    {
        $planetId = (int) ($query['planet_id'] ?? 0);
        $expected = (int) ($query['expected_workforce'] ?? 0);

        if ($planetId <= 0 || $expected <= 0) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Valid planet_id and expected_workforce > 0 are required.'], 400);
        }

        $updated = $this->storage->updateBaselineExpectedWorkforce($planetId, $expected);
        if (!$updated) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Baseline planet not found.'], 404);
        }

        return $this->jsonResponse($response, [
            'success'       => true,
            'baselines'     => $this->storage->getBaselines(),
            'baselineCount' => count($this->storage->getBaselines()),
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleImportBaselines(ResponseInterface $response, array $query): ResponseInterface
    {
        $rawJson = '';
        if (!empty($query['b64'])) {
            $decoded = base64_decode((string) $query['b64'], true);
            if ($decoded !== false) {
                $rawJson = $decoded;
            }
        }

        $rows = json_decode($rawJson, true);
        if (!is_array($rows)) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Invalid baseline JSON payload.'], 400);
        }

        $count = $this->storage->importBaselines($rows);
        return $this->jsonResponse($response, [
            'success'       => true,
            'imported'      => $count,
            'baselines'     => $this->storage->getBaselines(),
            'baselineCount' => count($this->storage->getBaselines()),
        ]);
    }

    /**
     * @param array<string, mixed> $report
     * @return array{total: int, anarchy: int, vulnerable: int, optimal: int, theft: int}
     */
    private function buildStatsFromReport(array $report): array
    {
        $skyhooks = $report['skyhooks'] ?? [];
        if (is_array($skyhooks) && !empty($skyhooks)) {
            $optimal = count(array_filter(
                $skyhooks,
                static fn(array $s): bool => empty($s['is_anarchy']) && empty($s['is_vulnerable'])
            ));
        } else {
            $optimal = max(0, (int) ($report['total_skyhooks'] ?? 0) - (int) ($report['vulnerable_count'] ?? 0));
        }

        return [
            'total'      => (int) ($report['total_skyhooks'] ?? 0),
            'anarchy'    => (int) ($report['anarchy_count'] ?? 0),
            'vulnerable' => (int) ($report['vulnerable_count'] ?? 0),
            'optimal'    => $optimal,
            'theft'      => (int) ($report['theft_count'] ?? 0),
        ];
    }

    private function resolveConfigValue(string $configKey, string $envKey, string $default = ''): string
    {
        $cfgVal = trim((string) ($this->pluginConfig[$configKey] ?? ''));
        if ($cfgVal !== '') {
            return $cfgVal;
        }
        if ($envKey !== '') {
            $envVal = getenv($envKey);
            if (is_string($envVal) && trim($envVal) !== '') {
                return trim($envVal);
            }
            if (isset($_ENV[$envKey]) && trim((string) $_ENV[$envKey]) !== '') {
                return trim((string) $_ENV[$envKey]);
            }
        }
        return $default;
    }

    private function isAuthorized(?CoreAccount $coreAccount): bool
    {
        if (!$coreAccount) {
            return false;
        }

        if (!empty($this->configuration->requiredGroups)) {
            return true;
        }

        $adminRoles = [CoreRole::PLUGIN_ADMIN, CoreRole::USER_ADMIN, CoreRole::SETTINGS];
        foreach ($coreAccount->roles ?? [] as $role) {
            if (in_array($role->name, $adminRoles, true)) {
                return true;
            }
        }

        return false;
    }

    private function generateCsrfToken(int $playerId): string
    {
        $secret = $this->storage->getOrCreateCsrfSecret();
        $dayBucket = gmdate('Y-m-d');
        return hash_hmac('sha256', "{$playerId}:{$dayBucket}", $secret);
    }

    private function verifyCsrf(ServerRequestInterface $request, CoreAccount $coreAccount): bool
    {
        $provided = $request->getHeaderLine('X-AnarTEL-CSRF');
        if ($provided === '') {
            $provided = (string) ($request->getQueryParams()['_csrf'] ?? '');
        }
        if ($provided === '') {
            return false;
        }

        $secret = $this->storage->getOrCreateCsrfSecret();
        $today = hash_hmac('sha256', "{$coreAccount->playerId}:" . gmdate('Y-m-d'), $secret);
        $yesterday = hash_hmac('sha256', "{$coreAccount->playerId}:" . gmdate('Y-m-d', time() - 86400), $secret);

        return hash_equals($today, $provided) || hash_equals($yesterday, $provided);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseConfigurationData(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        try {
            $parsed = $this->factory->createSymfonyYamlParser()->parse($raw);
            return is_array($parsed) ? $parsed : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonResponse(ResponseInterface $response, array $data, int $status = 200): ResponseInterface
    {
        $json = (string) json_encode($data);
        $response->getBody()->write($json);
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Length', (string) strlen($json));
    }
}
