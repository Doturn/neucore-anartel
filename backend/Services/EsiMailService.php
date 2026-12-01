<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL\Services;

use Neucore\Plugin\Core\EsiClientInterface;
use Neucore\Plugin\Core\Exception as CoreException;
use Psr\Log\LoggerInterface;

/**
 * Resolves pilots/mailing lists and dispatches CCP ESI-compliant EVE Mail alerts via Neucore.
 */
class EsiMailService
{
    public function __construct(
        private readonly EsiClientInterface $esiClient,
        private readonly LoggerInterface $logger,
        private readonly string $eveLoginName = 'anartel.director',
    ) {}

    /**
     * Resolve pilot names via POST /latest/universe/ids/.
     *
     * @param string[] $pilotNames
     * @return array{resolved: array<int, array<string, mixed>>, unresolved: string[], error?: string}
     */
    public function resolvePilotNames(array $pilotNames): array
    {
        $cleaned = [];
        foreach ($pilotNames as $name) {
            $trimmed = trim($name);
            if ($trimmed !== '' && !in_array($trimmed, $cleaned, true)) {
                $cleaned[] = $trimmed;
            }
        }

        if (empty($cleaned)) {
            return ['resolved' => [], 'unresolved' => []];
        }

        try {
            $response = $this->esiClient->request(
                '/latest/universe/ids/',
                'POST',
                (string) json_encode(array_values($cleaned)),
            );
            if ($response->getStatusCode() !== 200) {
                return [
                    'resolved'   => [],
                    'unresolved' => $cleaned,
                    'error'      => 'ESI /universe/ids/ returned HTTP ' . $response->getStatusCode(),
                ];
            }

            $data = json_decode((string) $response->getBody(), true);
            $characters = is_array($data['characters'] ?? null) ? $data['characters'] : [];

            $resolved = [];
            $foundLower = [];
            foreach ($characters as $char) {
                $id = (int) ($char['id'] ?? 0);
                $charName = (string) ($char['name'] ?? '');
                if ($id <= 0 || $charName === '') {
                    continue;
                }
                $resolved[] = [
                    'id'             => $id,
                    'recipient_id'   => $id,
                    'name'           => $charName,
                    'recipient_type' => 'character',
                ];
                $foundLower[] = strtolower($charName);
            }

            $unresolved = [];
            foreach ($cleaned as $orig) {
                if (!in_array(strtolower($orig), $foundLower, true)) {
                    $unresolved[] = $orig;
                }
            }

            return ['resolved' => $resolved, 'unresolved' => $unresolved];
        } catch (CoreException|\Throwable $e) {
            $this->logger->error('[AnarTEL] Failed to resolve pilot names: ' . $e->getMessage());
            return [
                'resolved'   => [],
                'unresolved' => $cleaned,
                'error'      => $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch subscribed mailing lists for a character via GET /latest/characters/{id}/mail/lists/.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCharacterMailingLists(int $characterId): array
    {
        if ($characterId <= 0) {
            return [];
        }

        try {
            $response = $this->esiClient->request(
                "/latest/characters/{$characterId}/mail/lists/",
                'GET',
                null,
                $characterId,
                $this->eveLoginName,
            );
            if ($response->getStatusCode() === 200) {
                $lists = json_decode((string) $response->getBody(), true);
                return is_array($lists) ? $lists : [];
            }
        } catch (CoreException|\Throwable $e) {
            $this->logger->warning("[AnarTEL] Mailing lists fetch failed for {$characterId}: " . $e->getMessage());
        }

        return [];
    }

    /**
     * Resolve mixed recipients (pilot names, subscribed mailing list names, or ml:<id> / list:<id>).
     *
     * @param string[] $inputs
     * @return array{resolved: array<int, array<string, mixed>>, unresolved: string[]}
     */
    public function resolveRecipientsWithMailingLists(array $inputs, int $senderCharacterId): array
    {
        $subscribedLists = $this->getCharacterMailingLists($senderCharacterId);
        $listNameToId = [];
        foreach ($subscribedLists as $ml) {
            if (isset($ml['name'], $ml['mailing_list_id'])) {
                $listNameToId[strtolower(trim((string) $ml['name']))] = (int) $ml['mailing_list_id'];
            }
        }

        $resolved = [];
        $pilotNames = [];
        $seenRecipientKeys = [];

        foreach ($inputs as $rawItem) {
            $item = trim($rawItem);
            if ($item === '') {
                continue;
            }

            if (preg_match('/^(?:ml|list|mailing_list):(\d+)$/i', $item, $matches)) {
                $mlId = (int) $matches[1];
                $key = "mailing_list:{$mlId}";
                if (!isset($seenRecipientKeys[$key])) {
                    $seenRecipientKeys[$key] = true;
                    $resolved[] = [
                        'id'             => $mlId,
                        'recipient_id'   => $mlId,
                        'name'           => "Mailing List #{$mlId}",
                        'recipient_type' => 'mailing_list',
                    ];
                }
                continue;
            }

            $lower = strtolower($item);
            if (isset($listNameToId[$lower])) {
                $mlId = $listNameToId[$lower];
                $key = "mailing_list:{$mlId}";
                if (!isset($seenRecipientKeys[$key])) {
                    $seenRecipientKeys[$key] = true;
                    $resolved[] = [
                        'id'             => $mlId,
                        'recipient_id'   => $mlId,
                        'name'           => $item . ' [Mailing List]',
                        'recipient_type' => 'mailing_list',
                    ];
                }
                continue;
            }

            $pilotNames[] = $item;
        }

        $unresolved = [];
        if (!empty($pilotNames)) {
            $pilotResult = $this->resolvePilotNames($pilotNames);
            foreach ($pilotResult['resolved'] as $p) {
                $key = 'character:' . $p['recipient_id'];
                if (!isset($seenRecipientKeys[$key])) {
                    $seenRecipientKeys[$key] = true;
                    $resolved[] = $p;
                }
            }
            $unresolved = $pilotResult['unresolved'];
        }

        return ['resolved' => $resolved, 'unresolved' => $unresolved];
    }

    /**
     * Format CCP-compliant EVE Mail HTML (uses <b>, <i>, <br>, <font size="..."> only).
     *
     * @param array<int, array<string, mixed>> $skyhooks
     * @param array<string, int> $stats
     */
    public function formatEarlyWarningMailBody(
        array $skyhooks,
        array $stats,
        string $senderName,
        bool $anarchyOnly = true,
    ): string {
        $timestamp = gmdate('Y-m-d H:i:s') . ' EVE';

        $body = '<font size="14"><b>[AnarTEL Early Warning] Temperate Skyhook Anarchy &amp; Workforce Alert</b></font><br>';
        $body .= '<b>Timestamp:</b> ' . htmlspecialchars($timestamp) . '<br>';
        $body .= '<b>Monitor Scan Initiated By:</b> ' . htmlspecialchars($senderName) . '<br>';
        $body .= "<b>Temperate Skyhook Census:</b> Total: {$stats['total']} | <b>Anarchy / Deficit: {$stats['anarchy']}</b> | <b>Vulnerable: {$stats['vulnerable']}</b><br>";
        $body .= '------------------------------------------------------------<br><br>';

        $flagged = [];
        foreach ($skyhooks as $sh) {
            if ($anarchyOnly) {
                if (!empty($sh['is_anarchy'])) {
                    $flagged[] = $sh;
                }
            } elseif (!empty($sh['is_anarchy']) || !empty($sh['is_vulnerable'])) {
                $flagged[] = $sh;
            }
        }

        if (empty($flagged)) {
            $body .= '<b>[OK] ALL TEMPERATE SKYHOOKS OPTIMAL</b><br>';
            $body .= 'No active Mercenary Den workforce deficits or anarchy detected.<br>';
            return $body;
        }

        $body .= '<b>[!] ALERT: Temperate Skyhooks require attention:</b><br><br>';
        foreach ($flagged as $sh) {
            $sys = htmlspecialchars((string) ($sh['solar_system'] ?? 'Unknown'));
            $name = htmlspecialchars((string) ($sh['name'] ?? 'Orbital Skyhook'));
            $harvest = htmlspecialchars((string) ($sh['harvest'] ?? ''));
            $theft = htmlspecialchars((string) ($sh['theft'] ?? ''));
            $badge = !empty($sh['is_anarchy']) ? '[ANARCHY]' : '[VULNERABLE]';

            $entry = "<b>{$badge} {$sys}</b> — {$name}<br>";
            if ($harvest !== '') {
                $entry .= " &nbsp;&bull; <b>Output:</b> {$harvest}<br>";
            }
            if ($theft !== '' && $theft !== 'Optimal') {
                $entry .= " &nbsp;&bull; <b>Diagnosis:</b> <i>{$theft}</i><br>";
            }
            $entry .= '<br>';

            // Stay safely below CCP ESI's 8,000-character mail body limit
            if (mb_strlen($body . $entry) > 7400) {
                $body .= '<i>... additional skyhooks truncated (ESI mail size limit). Check the AnarTEL dashboard for the full list.</i><br><br>';
                break;
            }
            $body .= $entry;
        }

        $body .= '------------------------------------------------------------<br>';
        $body .= '<i>Dispatched automatically via Neucore AnarTEL Monitor</i>';

        return $body;
    }

    /**
     * Send an EVE Mail via Neucore's EsiClientInterface.
     *
     * @param array<int, array<string, mixed>> $resolvedRecipients
     * @return array{success: bool, mail_id?: string, status?: int, error?: string}
     */
    public function sendSkyhookAlert(
        int $senderCharacterId,
        array $resolvedRecipients,
        string $subject,
        string $body,
    ): array {
        if ($senderCharacterId <= 0 || empty($resolvedRecipients)) {
            return ['success' => false, 'error' => 'Missing sender character or valid recipients.'];
        }

        $recipients = [];
        foreach ($resolvedRecipients as $r) {
            $id = (int) ($r['recipient_id'] ?? $r['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $recipients[] = [
                'recipient_id'   => $id,
                'recipient_type' => (string) ($r['recipient_type'] ?? 'character'),
            ];
        }

        if (empty($recipients)) {
            return ['success' => false, 'error' => 'No valid ESI recipient IDs resolved.'];
        }

        $payload = [
            'approved_cost' => 0,
            'subject'       => mb_substr($subject, 0, 100),
            'body'          => $body,
            'recipients'    => $recipients,
        ];

        try {
            $response = $this->esiClient->request(
                "/latest/characters/{$senderCharacterId}/mail/",
                'POST',
                (string) json_encode($payload),
                $senderCharacterId,
                $this->eveLoginName,
            );

            $status = $response->getStatusCode();
            $content = (string) $response->getBody();

            if ($status === 200 || $status === 201) {
                return [
                    'success' => true,
                    'mail_id' => trim($content, "\" \n\r\t"),
                    'status'  => $status,
                ];
            }

            return [
                'success' => false,
                'status'  => $status,
                'error'   => "ESI returned HTTP {$status}: {$content}",
            ];
        } catch (CoreException|\Throwable $e) {
            $this->logger->error('[AnarTEL] EVE Mail send failed: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
