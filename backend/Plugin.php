<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL;

use Combustyan\AnarTEL\Database\SqliteStorage;
use Combustyan\AnarTEL\Services\EsiMailService;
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

class Plugin implements GeneralInterface
{
    private SqliteStorage $storage;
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

        $dbPath = (string) ($this->pluginConfig['db_path'] ?? '/var/www/anartel-data/anartel.sqlite');
        $eveLoginName = (string) ($this->pluginConfig['eve_login_name'] ?? 'anartel.director');
        $compatibilityDate = (string) ($this->pluginConfig['compatibility_date'] ?? '2026-11-19');

        $this->storage = new SqliteStorage($dbPath);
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
            $stats = [
                'total'      => $report['total_skyhooks'],
                'anarchy'    => $report['anarchy_count'],
                'vulnerable' => $report['vulnerable_count'],
                'optimal'    => max(0, $report['total_skyhooks'] - $report['vulnerable_count']),
                'theft'      => $report['theft_count'],
            ];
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
                'status'  => $this->storage->getScanJobStatus(),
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

        if ($subcommand === 'scan') {
            $defaultRecipients = (string) ($this->pluginConfig['default_recipients'] ?? '');
            $settings = $this->storage->getAutomationSettings($defaultRecipients);
            $directors = $this->monitor->getDirectorCharacters();

            $senderId = $settings['character_id'];
            if ($senderId <= 0 && !empty($directors)) {
                $senderId = (int) $directors[0]['id'];
            }

            if ($senderId <= 0) {
                $output->writeLine('No valid Director character found for EVE Login: ' . ($this->pluginConfig['eve_login_name'] ?? 'anartel.director'));
                return;
            }

            $scan = $this->monitor->scanTemperateSkyhooks($senderId);
            if (empty($scan['success'])) {
                $output->writeLine('Scan failed: ' . ($scan['error'] ?? 'Unknown error'));
                return;
            }

            $stats = $scan['stats'];
            $skyhooks = $scan['skyhooks'];
            $senderName = (string) ($scan['sender_name'] ?? ('Character #' . $senderId));

            $mailDispatched = false;
            $mailStatus = 'SKIPPED_OPTIMAL';
            $mailResponse = '0 Anarchy detected; silent completion.';
            $resolvedRecipients = [];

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

            $output->writeLine("Scan #{$reportId} complete: total={$stats['total']}, anarchy={$stats['anarchy']}, vulnerable={$stats['vulnerable']}, mail={$mailStatus}");
            return;
        }

        if ($subcommand === 'scan-once') {
            $senderId = (int) ($options['sender'] ?? 0);
            $expectedOverride = isset($options['expected']) && (int) $options['expected'] > 0
                ? (int) $options['expected']
                : null;
            $playerId = (int) ($options['player'] ?? 0);
            $playerName = $playerId > 0
                ? ($this->factory->getAccount()->getAccount($playerId)?->playerName ?? 'Web User')
                : 'Web User';

            try {
                if ($senderId <= 0) {
                    throw new \RuntimeException('Invalid sender character ID.');
                }

                $scan = $this->monitor->scanTemperateSkyhooks($senderId, $expectedOverride);
                if (empty($scan['success'])) {
                    throw new \RuntimeException((string) ($scan['error'] ?? 'ESI scan failed.'));
                }

                $stats = $scan['stats'];
                $skyhooks = $scan['skyhooks'];
                $senderName = (string) ($scan['sender_name'] ?? ('Character #' . $senderId));

                $reportId = $this->storage->createReport([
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

                $this->storage->setScanJobStatus([
                    'running'     => false,
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                    'report_id'   => $reportId,
                    'error'       => null,
                ]);
                $output->writeLine("UI scan #{$reportId} complete.");
            } catch (\Throwable $e) {
                $this->storage->setScanJobStatus([
                    'running'     => false,
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                    'report_id'   => null,
                    'error'       => $e->getMessage(),
                ]);
                $output->writeLine('UI scan failed: ' . $e->getMessage());
            }
            return;
        }

        $output->writeLine("Unknown subcommand '{$subcommand}'. Supported: scan, scan-once, import-baselines");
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
            $latestStats = [
                'total'      => $latestReport['total_skyhooks'],
                'anarchy'    => $latestReport['anarchy_count'],
                'vulnerable' => $latestReport['vulnerable_count'],
                'optimal'    => max(0, $latestReport['total_skyhooks'] - $latestReport['vulnerable_count']),
                'theft'      => $latestReport['theft_count'],
            ];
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
            'eveLoginName' => (string) ($this->pluginConfig['eve_login_name'] ?? 'anartel.director'),
            'settings'     => $settings,
            'directors'    => $directors,
            'mailingLists' => $mailingLists,
            'baselines'    => $baselines,
            'baselineCount'=> count($baselines),
            'latestReport' => $latestReport,
            'latestStats'  => $latestStats,
            'mailPreview'  => $latestPreview,
            'history'      => $history,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function handleScan(ResponseInterface $response, CoreAccount $coreAccount, array $query): ResponseInterface
    {
        @set_time_limit(120);

        $senderId = (int) ($query['sender_id'] ?? 0);
        if ($senderId <= 0) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Select a valid Director character.'], 400);
        }

        // Confirm selected character is actually an authorized Director login character
        $allowedDirectors = array_column($this->monitor->getDirectorCharacters(), 'id');
        if (!in_array($senderId, $allowedDirectors, true)) {
            return $this->jsonResponse($response, ['success' => false, 'error' => 'Selected character is not authorized under the Director EVE login.'], 403);
        }

        $expectedOverride = isset($query['expected_workforce']) && (int) $query['expected_workforce'] > 0
            ? (int) $query['expected_workforce']
            : null;

        // Spawn background CLI scan so Cloudflare's 100s HTTP 524 proxy timeout never interrupts large scans
        $phpCli = is_executable('/usr/local/bin/php')
            ? '/usr/local/bin/php'
            : (is_executable('/usr/bin/php') ? '/usr/bin/php' : null);
        $consolePath = '/var/www/backend/bin/console';

        if ($phpCli !== null && is_file($consolePath) && function_exists('exec')) {
            $currentJob = $this->storage->getScanJobStatus();
            $startedTs = !empty($currentJob['started_at']) ? strtotime((string) $currentJob['started_at'] . ' UTC') : 0;
            if (!empty($currentJob['running']) && $startedTs > (time() - 180)) {
                return $this->jsonResponse($response, [
                    'success' => true,
                    'async'   => true,
                    'status'  => $currentJob,
                ]);
            }

            $jobStatus = [
                'running'    => true,
                'started_at' => gmdate('Y-m-d H:i:s'),
                'report_id'  => null,
                'error'      => null,
            ];
            $this->storage->setScanJobStatus($jobStatus);

            $cmd = escapeshellarg($phpCli)
                . ' ' . escapeshellarg($consolePath)
                . ' plugin ' . (int) $this->configuration->id
                . ' scan-once'
                . ' --sender ' . $senderId
                . ' --player ' . (int) $coreAccount->playerId;
            if ($expectedOverride !== null) {
                $cmd .= ' --expected ' . $expectedOverride;
            }
            $cmd .= ' > /dev/null 2>&1 &';

            @exec($cmd);

            return $this->jsonResponse($response, [
                'success' => true,
                'async'   => true,
                'status'  => $jobStatus,
            ]);
        }

        $scan = $this->monitor->scanTemperateSkyhooks($senderId, $expectedOverride);
        if (empty($scan['success'])) {
            return $this->jsonResponse($response, [
                'success'     => false,
                'error'       => $scan['error'] ?? 'ESI scan failed.',
                'diagnostics' => $scan['diagnostics'] ?? [],
            ], 500);
        }

        $stats = $scan['stats'];
        $skyhooks = $scan['skyhooks'];
        $senderName = (string) ($scan['sender_name'] ?? ('Character #' . $senderId));

        $reportId = $this->storage->createReport([
            'triggered_by_player_id' => $coreAccount->playerId,
            'triggered_by_name'      => $coreAccount->main?->name ?? $coreAccount->playerName,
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

        $report = $this->storage->getReportById($reportId);
        $mailingLists = $this->mailService->getCharacterMailingLists($senderId);
        $mailPreview = $this->mailService->formatEarlyWarningMailBody($skyhooks, $stats, $senderName, true);

        return $this->jsonResponse($response, [
            'success'       => true,
            'report'        => $report,
            'stats'         => $stats,
            'diagnostics'   => $scan['diagnostics'] ?? [],
            'mailingLists'  => $mailingLists,
            'mailPreview'   => $mailPreview,
            'baselines'     => $this->storage->getBaselines(),
            'baselineCount' => count($this->storage->getBaselines()),
            'history'       => $this->storage->listRecentReports(25),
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

        $stats = [
            'total'      => $report['total_skyhooks'],
            'anarchy'    => $report['anarchy_count'],
            'vulnerable' => $report['vulnerable_count'],
            'optimal'    => max(0, $report['total_skyhooks'] - $report['vulnerable_count']),
            'theft'      => $report['theft_count'],
        ];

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
     * Import baselines from a base64-encoded JSON query param (for small exports) or server file path.
     *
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

    private function isAuthorized(?CoreAccount $coreAccount): bool
    {
        if (!$coreAccount) {
            return false;
        }

        // When Required Groups are configured in Plugin Admin, Neucore's PluginController already
        // verifies membership (and respects groupsDeactivated). If empty, restrict to admins only.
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
