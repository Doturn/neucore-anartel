<?php

declare(strict_types=1);

namespace Combustyan\AnarTEL\Services;

use Combustyan\AnarTEL\Database\PdoStorage;
use Neucore\Plugin\Core\DataInterface;
use Neucore\Plugin\Core\EsiClientInterface;
use Neucore\Plugin\Core\Exception as CoreException;
use Psr\Log\LoggerInterface;

/**
 * Polls CCP Equinox Skyhook ESI endpoints for Temperate planets (type_id = 11)
 * and evaluates Mercenary Den Anarchy / workforce deficits against cached baselines.
 */
class TemperateSkyhookMonitor
{
    public function __construct(
        private readonly PdoStorage $storage,
        private readonly DataInterface $data,
        private readonly EsiClientInterface $esiClient,
        private readonly LoggerInterface $logger,
        private readonly string $eveLoginName = 'anartel.director',
        private readonly string $compatibilityDate = '2026-11-19',
    ) {}

    /**
     * List characters authorized under the configured Neucore EVE Login (e.g. anartel.director).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDirectorCharacters(): array
    {
        $tokens = $this->data->getLoginTokens($this->eveLoginName) ?? [];
        $result = [];

        foreach ($tokens as $token) {
            $char = $token->character;
            if (!$char || $char->id <= 0) {
                continue;
            }
            $result[] = [
                'id'               => $char->id,
                'name'             => $char->name ?: ('Character #' . $char->id),
                'corporation_id'   => $char->corporationId,
                'corporation_name' => $char->corporationName,
                'valid'            => (bool) $token->valid,
                'has_roles'        => $token->hasRoles,
                'scopes'           => $token->esiScopes ?? [],
            ];
        }

        usort($result, static function (array $a, array $b): int {
            if ($a['valid'] !== $b['valid']) {
                return $a['valid'] ? -1 : 1;
            }
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        return $result;
    }

    /**
     * Resolve planet type & system metadata via SQLite cache + public ESI fallback.
     *
     * @return array<string, mixed>|null
     */
    public function resolvePlanetInfo(int $planetId): ?array
    {
        if ($planetId <= 0) {
            return null;
        }

        $cached = $this->storage->getCachedPlanet($planetId);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $planetResp = $this->esiClient->request("/latest/universe/planets/{$planetId}/");
            if ($planetResp->getStatusCode() !== 200) {
                return null;
            }
            $planetData = json_decode((string) $planetResp->getBody(), true);
            if (!is_array($planetData)) {
                return null;
            }

            $planetName = (string) ($planetData['name'] ?? ("Planet #{$planetId}"));
            $typeId = (int) ($planetData['type_id'] ?? 0);
            $systemId = (int) ($planetData['system_id'] ?? 0);

            $systemName = '';
            $security = 0.0;
            if ($systemId > 0) {
                $sysResp = $this->esiClient->request("/latest/universe/systems/{$systemId}/");
                if ($sysResp->getStatusCode() === 200) {
                    $sysData = json_decode((string) $sysResp->getBody(), true);
                    if (is_array($sysData)) {
                        $systemName = (string) ($sysData['name'] ?? '');
                        $security = (float) ($sysData['security_status'] ?? 0.0);
                    }
                }
            }

            if ($systemName === '' && preg_match('/^(.*?)\s+([IVXLCDM]+)$/i', $planetName, $m)) {
                $systemName = trim($m[1]);
            }

            $roman = '';
            if (preg_match('/\b([IVXLCDM]+)$/i', $planetName, $rm)) {
                $roman = strtoupper($rm[1]);
            }

            $info = [
                'planet_id'       => $planetId,
                'planet_name'     => $planetName,
                'planet_roman'    => $roman,
                'solar_system_id' => $systemId,
                'solar_system'    => $systemName !== '' ? $systemName : 'Unknown',
                'security'        => round($security, 1),
                'type_id'         => $typeId,
                'is_temperate'    => ($typeId === 11),
                'structure_name'  => "Orbital Skyhook - {$planetName}",
            ];

            $this->storage->saveCachedPlanet($info);
            return $info;
        } catch (CoreException|\Throwable $e) {
            $this->logger->warning("[AnarTEL] Failed to resolve planet {$planetId}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Run a live Temperate Skyhook scan for the selected director character.
     *
     * @return array<string, mixed>
     */
    public function scanTemperateSkyhooks(int $characterId, ?int $customExpected = null): array
    {
        $diagnostics = [
            'character_id'        => $characterId,
            'character_name'      => 'Character #' . $characterId,
            'corporation_id'      => null,
            'token_valid'         => false,
            'has_structure_scope' => false,
            'has_skyhook_scope'   => false,
            'structures_status'   => null,
            'structures_count'    => 0,
            'skyhooks_identified' => 0,
            'skyhooks_polled'     => 0,
            'skyhooks_successful' => 0,
            'anarchy_detected'    => 0,
            'errors'              => [],
        ];

        $char = $this->data->getCharacter($characterId);
        if ($char) {
            $diagnostics['character_name'] = $char->name ?: $diagnostics['character_name'];
            $diagnostics['corporation_id'] = $char->corporationId;
        }

        $tokens = $this->data->getCharacterTokens($characterId) ?? [];
        foreach ($tokens as $tok) {
            if ($tok->eveLoginName === $this->eveLoginName) {
                $diagnostics['token_valid'] = (bool) $tok->valid;
                $scopes = $tok->esiScopes ?? [];
                $diagnostics['has_skyhook_scope'] = in_array('esi-structures.read_corporation.v1', $scopes, true);
                $diagnostics['has_structure_scope'] = $diagnostics['has_skyhook_scope']
                    || in_array('esi-corporations.read_structures.v1', $scopes, true);
                break;
            }
        }

        $corporationId = (int) ($diagnostics['corporation_id'] ?? 0);
        if ($corporationId <= 0) {
            $corporationId = $this->resolveCorporationIdFromEsi($characterId);
            $diagnostics['corporation_id'] = $corporationId > 0 ? $corporationId : null;
        }

        if ($corporationId <= 0) {
            $diagnostics['errors'][] = "Unable to resolve Corporation ID for character {$characterId}.";
            return [
                'success'        => false,
                'error'          => 'Unable to resolve Corporation ID for the selected Director character.',
                'corporation_id' => null,
                'skyhooks'       => [],
                'stats'          => $this->emptyStats(),
                'diagnostics'    => $diagnostics,
            ];
        }

        if (!$diagnostics['token_valid']) {
            $diagnostics['errors'][] = "Character {$diagnostics['character_name']} does not have a valid '{$this->eveLoginName}' token in Neucore.";
        }
        if (!$diagnostics['has_skyhook_scope']) {
            $diagnostics['errors'][] = "EVE Login '{$this->eveLoginName}' should include scope 'esi-structures.read_corporation.v1'.";
        }

        $baselines = $this->storage->getBaselines($corporationId);
        $baselineByPlanet = [];
        $baselineBySkyhook = [];
        foreach ($baselines as $b) {
            $baselineByPlanet[(int) $b['planet_id']] = $b;
            if (!empty($b['skyhook_id'])) {
                $baselineBySkyhook[(int) $b['skyhook_id']] = $b;
            }
        }

        $liveMap = $this->fetchLiveSkyhooksMap($corporationId, $characterId, $diagnostics);
        $skyhooks = [];
        $fromCache = false;

        if (!empty($liveMap)) {
            foreach ($liveMap as $liveId => $live) {
                $planetId = (int) ($live['planet_id'] ?? 0);
                $base = $baselineByPlanet[$planetId] ?? ($baselineBySkyhook[$liveId] ?? null);

                $liveWorkforce = $live['effective_workforce'] !== null ? (int) $live['effective_workforce'] : null;
                $lockedExpected = ($base && (int) $base['expected_workforce'] > 0)
                    ? (int) $base['expected_workforce']
                    : null;

                if ($customExpected !== null && $customExpected > 0) {
                    $expectedWorkforce = $customExpected;
                } elseif ($lockedExpected !== null) {
                    $expectedWorkforce = $lockedExpected;
                } elseif ($liveWorkforce !== null && $liveWorkforce > 0) {
                    $expectedWorkforce = $liveWorkforce;
                } else {
                    $expectedWorkforce = 1870;
                }

                $isAnarchy = false;
                $theftDiagnosis = 'Optimal';
                $state = strtoupper((string) ($live['state'] ?? 'ONLINE'));

                if ($liveWorkforce !== null) {
                    $actualWorkforce = $liveWorkforce;
                    if ($liveWorkforce < $expectedWorkforce && $expectedWorkforce > 0) {
                        $deficit = $expectedWorkforce - $liveWorkforce;
                        $lossPercent = round(($deficit / $expectedWorkforce) * 100, 1);
                        $isAnarchy = true;
                        $state = 'VULNERABLE';
                        $theftDiagnosis = "Mercenary Den Siphon (-{$lossPercent}%): -{$deficit} Workforce";
                        $diagnostics['anarchy_detected']++;
                    } else {
                        $state = 'ONLINE';
                    }
                } else {
                    $actualWorkforce = (int) ($base['last_actual_workforce'] ?? $expectedWorkforce);
                    $isAnarchy = (bool) ($base['is_anarchy'] ?? false);
                    $theftDiagnosis = (string) ($base['last_theft'] ?? 'Optimal');
                    $state = $isAnarchy ? 'VULNERABLE' : $state;
                }

                $isRaidable = !empty($live['is_raidable']);
                $isVulnerable = $isAnarchy || $isRaidable;
                if ($isRaidable) {
                    $state = 'VULNERABLE';
                }

                $harvestLabel = "Workforce ({$actualWorkforce}/{$expectedWorkforce})";
                if ($isAnarchy && $actualWorkforce < $expectedWorkforce && $expectedWorkforce > 0) {
                    $calcPercent = round((($expectedWorkforce - $actualWorkforce) / $expectedWorkforce) * 100, 1);
                    $harvestLabel .= " (-{$calcPercent}%)";
                }

                $row = [
                    'security'           => round((float) ($live['security'] ?? 0.0), 1),
                    'solar_system'       => (string) ($live['solar_system'] ?? 'Unknown'),
                    'solar_system_id'    => (int) ($live['solar_system_id'] ?? 0),
                    'planet_id'          => $planetId,
                    'planet_name'        => (string) ($live['planet_name'] ?? $live['name']),
                    'planet_roman'       => (string) ($live['planet_roman'] ?? ''),
                    'name'               => (string) $live['name'],
                    'state'              => $state,
                    'harvest'            => $harvestLabel,
                    'actual_workforce'   => $actualWorkforce,
                    'expected_workforce' => $expectedWorkforce,
                    'theft'              => $theftDiagnosis,
                    'vulnerability'      => $isVulnerable ? 'Vulnerable' : 'None',
                    'is_anarchy'         => $isAnarchy,
                    'is_vulnerable'      => $isVulnerable,
                    'is_theft'           => $isAnarchy,
                    'skyhook_id'         => (int) $liveId,
                ];
                $skyhooks[] = $row;

                // Persist baseline (when temporary override is not active)
                if ($planetId > 0 && $customExpected === null) {
                    $calcSiphon = ($isAnarchy && $expectedWorkforce > 0)
                        ? -round((($expectedWorkforce - $actualWorkforce) / $expectedWorkforce) * 100, 1)
                        : 0.0;

                    $this->storage->upsertBaselineFromScan([
                        'corporation_id'        => $corporationId,
                        'planet_id'             => $planetId,
                        'skyhook_id'            => (int) $liveId,
                        'solar_system'          => $row['solar_system'],
                        'solar_system_id'       => $row['solar_system_id'],
                        'planet_name'           => $row['planet_name'],
                        'planet_roman'          => $row['planet_roman'],
                        'name'                  => $row['name'],
                        'expected_workforce'    => $expectedWorkforce,
                        'last_actual_workforce' => $actualWorkforce,
                        'last_state'            => $state,
                        'last_theft'            => $theftDiagnosis,
                        'siphon_percent'        => $calcSiphon,
                        'is_anarchy'            => $isAnarchy,
                        'is_vulnerable'         => $isVulnerable,
                        'security'              => $row['security'],
                    ]);
                }
            }
        } elseif (!empty($baselines)) {
            $fromCache = true;
            $diagnostics['errors'][] = 'Live ESI returned no skyhooks; showing cached baselines as fallback.';
            foreach ($baselines as $base) {
                $expectedWorkforce = ($customExpected !== null && $customExpected > 0)
                    ? $customExpected
                    : (int) ($base['expected_workforce'] ?? 1870);
                $actualWorkforce = (int) ($base['last_actual_workforce'] ?? $expectedWorkforce);
                $isAnarchy = (bool) ($base['is_anarchy'] ?? false);
                $isVulnerable = (bool) ($base['is_vulnerable'] ?? false) || $isAnarchy;
                if ($isAnarchy) {
                    $diagnostics['anarchy_detected']++;
                }

                $harvestLabel = "Workforce ({$actualWorkforce}/{$expectedWorkforce})";
                if ($actualWorkforce < $expectedWorkforce && $expectedWorkforce > 0) {
                    $calcPercent = round((($expectedWorkforce - $actualWorkforce) / $expectedWorkforce) * 100, 1);
                    $harvestLabel .= " (-{$calcPercent}%)";
                }

                $skyhooks[] = [
                    'security'           => round((float) ($base['security'] ?? 0.0), 1),
                    'solar_system'       => (string) ($base['solar_system'] ?? 'Unknown'),
                    'solar_system_id'    => (int) ($base['solar_system_id'] ?? 0),
                    'planet_id'          => (int) $base['planet_id'],
                    'planet_name'        => (string) ($base['planet_name'] ?? $base['name']),
                    'planet_roman'       => (string) ($base['planet_roman'] ?? ''),
                    'name'               => (string) $base['name'],
                    'state'              => (string) ($base['last_state'] ?? 'ONLINE'),
                    'harvest'            => $harvestLabel,
                    'actual_workforce'   => $actualWorkforce,
                    'expected_workforce' => $expectedWorkforce,
                    'theft'              => (string) ($base['last_theft'] ?? 'Optimal (Cached)'),
                    'vulnerability'      => $isVulnerable ? 'Vulnerable' : 'None',
                    'is_anarchy'         => $isAnarchy,
                    'is_vulnerable'      => $isVulnerable,
                    'is_theft'           => $isAnarchy,
                    'skyhook_id'         => (int) ($base['skyhook_id'] ?? 0),
                ];
            }
        }

        usort($skyhooks, static function (array $a, array $b): int {
            if ($a['is_anarchy'] !== $b['is_anarchy']) {
                return $a['is_anarchy'] ? -1 : 1;
            }
            if ($a['is_vulnerable'] !== $b['is_vulnerable']) {
                return $a['is_vulnerable'] ? -1 : 1;
            }
            $sysCmp = strcasecmp((string) $a['solar_system'], (string) $b['solar_system']);
            return $sysCmp !== 0 ? $sysCmp : strcasecmp((string) $a['name'], (string) $b['name']);
        });

        $stats = [
            'total'      => count($skyhooks),
            'anarchy'    => count(array_filter($skyhooks, static fn(array $s): bool => !empty($s['is_anarchy']))),
            'vulnerable' => count(array_filter($skyhooks, static fn(array $s): bool => !empty($s['is_vulnerable']))),
            'optimal'    => count(array_filter($skyhooks, static fn(array $s): bool => empty($s['is_anarchy']) && empty($s['is_vulnerable']))),
            'theft'      => count(array_filter($skyhooks, static fn(array $s): bool => !empty($s['is_anarchy']))),
        ];

        return [
            'success'        => true,
            'from_cache'     => $fromCache,
            'corporation_id' => $corporationId,
            'sender_name'    => $diagnostics['character_name'],
            'skyhooks'       => $skyhooks,
            'stats'          => $stats,
            'diagnostics'    => $diagnostics,
        ];
    }

    /**
     * Fetch live skyhooks + per-skyhook workforce details + public raidable status.
     *
     * @param array<string, mixed> $diagnostics
     * @return array<int, array<string, mixed>>
     */
    private function fetchLiveSkyhooksMap(int $corporationId, int $characterId, array &$diagnostics): array
    {
        $map = [];

        try {
            $basePath = "/corporations/{$corporationId}/structures/skyhooks";
            $listResp = $this->esiClient->request(
                $basePath,
                'GET',
                null,
                $characterId,
                $this->eveLoginName,
                false,
                $this->compatibilityDate,
            );

            $status = $listResp->getStatusCode();
            $diagnostics['structures_status'] = $status;

            if ($status !== 200) {
                $diagnostics['errors'][] = "ESI {$basePath} returned HTTP {$status}: " . trim((string) $listResp->getBody());
                return [];
            }

            $payload = json_decode((string) $listResp->getBody(), true);
            $skyhooksList = $this->extractSkyhookItems($payload);

            // Handle X-Pages pagination if present
            $totalPages = (int) $listResp->getHeaderLine('X-Pages');
            if ($totalPages > 1) {
                $maxPages = min($totalPages, 50);
                for ($page = 2; $page <= $maxPages; $page++) {
                    $pageResp = $this->esiClient->request(
                        "{$basePath}?page={$page}",
                        'GET',
                        null,
                        $characterId,
                        $this->eveLoginName,
                        false,
                        $this->compatibilityDate,
                    );
                    if ($pageResp->getStatusCode() !== 200) {
                        $diagnostics['errors'][] = "ESI {$basePath}?page={$page} returned HTTP " . $pageResp->getStatusCode();
                        break;
                    }
                    $pagePayload = json_decode((string) $pageResp->getBody(), true);
                    $pageItems = $this->extractSkyhookItems($pagePayload);
                    if (empty($pageItems)) {
                        break;
                    }
                    $skyhooksList = array_merge($skyhooksList, $pageItems);
                }
            } else {
                // Handle cursor-based pagination (after / next token) if present in Equinox payload
                $seenCursors = [];
                $cursor = $this->extractNextCursor($payload);
                $pageGuard = 0;
                while ($cursor !== null && !isset($seenCursors[$cursor]) && $pageGuard < 50) {
                    $seenCursors[$cursor] = true;
                    $pageGuard++;
                    $nextPath = str_starts_with($cursor, '/')
                        ? $cursor
                        : "{$basePath}?after=" . rawurlencode($cursor);
                    $pageResp = $this->esiClient->request(
                        $nextPath,
                        'GET',
                        null,
                        $characterId,
                        $this->eveLoginName,
                        false,
                        $this->compatibilityDate,
                    );
                    if ($pageResp->getStatusCode() !== 200) {
                        $diagnostics['errors'][] = "ESI {$nextPath} returned HTTP " . $pageResp->getStatusCode();
                        break;
                    }
                    $pagePayload = json_decode((string) $pageResp->getBody(), true);
                    $pageItems = $this->extractSkyhookItems($pagePayload);
                    if (empty($pageItems)) {
                        break;
                    }
                    $skyhooksList = array_merge($skyhooksList, $pageItems);
                    $cursor = $this->extractNextCursor($pagePayload);
                }
            }

            $diagnostics['structures_count'] = count($skyhooksList);

            // Warm planet & solar system cache concurrently so cold starts don't make 600+ serial requests
            $planetIds = [];
            foreach ($skyhooksList as $sh) {
                $pid = (int) ($sh['planet_id'] ?? 0);
                if ($pid > 0) {
                    $planetIds[] = $pid;
                }
            }
            $planetCacheMap = $this->warmPlanetCache($planetIds);

            foreach ($skyhooksList as $sh) {
                $skyhookId = (int) ($sh['id'] ?? $sh['skyhook_id'] ?? $sh['structure_id'] ?? 0);
                $planetId = (int) ($sh['planet_id'] ?? 0);
                if ($skyhookId <= 0 || $planetId <= 0) {
                    continue;
                }

                $planetInfo = $planetCacheMap[$planetId] ?? $this->resolvePlanetInfo($planetId);
                if (!$planetInfo || empty($planetInfo['is_temperate'])) {
                    continue;
                }

                $map[$skyhookId] = [
                    'structure_id'        => $skyhookId,
                    'planet_id'           => $planetId,
                    'name'                => $planetInfo['structure_name'],
                    'planet_name'         => $planetInfo['planet_name'],
                    'planet_roman'        => $planetInfo['planet_roman'],
                    'solar_system'        => $planetInfo['solar_system'],
                    'solar_system_id'     => $planetInfo['solar_system_id'],
                    'security'            => $planetInfo['security'],
                    'state'               => 'online',
                    'is_raidable'         => false,
                    'effective_workforce' => null,
                ];
            }
        } catch (CoreException|\Throwable $e) {
            $diagnostics['structures_status'] = $diagnostics['structures_status'] ?? 500;
            $diagnostics['errors'][] = 'ESI skyhooks list error: ' . $e->getMessage();
            $this->logger->warning('[AnarTEL] Skyhooks list ESI fetch error: ' . $e->getMessage());
            return [];
        }

        $diagnostics['skyhooks_identified'] = count($map);

        foreach (array_keys($map) as $skyhookId) {
            $diagnostics['skyhooks_polled']++;
            try {
                $detailResp = $this->esiClient->request(
                    "/corporations/{$corporationId}/structures/skyhooks/{$skyhookId}",
                    'GET',
                    null,
                    $characterId,
                    $this->eveLoginName,
                    false,
                    $this->compatibilityDate,
                );
                if ($detailResp->getStatusCode() === 200) {
                    $diagnostics['skyhooks_successful']++;
                    $detail = json_decode((string) $detailResp->getBody(), true);
                    if (is_array($detail)) {
                        if (isset($detail['effective_workforce']) && is_numeric($detail['effective_workforce'])) {
                            $map[$skyhookId]['effective_workforce'] = (int) $detail['effective_workforce'];
                        }
                        if (!empty($detail['state'])) {
                            $map[$skyhookId]['state'] = (string) $detail['state'];
                        }
                        if (!empty($detail['theft_vulnerability'])) {
                            $map[$skyhookId]['is_raidable'] = true;
                        }
                    }
                }
            } catch (CoreException|\Throwable $e) {
                $this->logger->info("[AnarTEL] Skyhook {$skyhookId} detail fetch failed: " . $e->getMessage());
            }
        }

        try {
            $raidResp = $this->esiClient->request('/latest/skyhooks/raidable/');
            if ($raidResp->getStatusCode() === 200) {
                $raidables = json_decode((string) $raidResp->getBody(), true);
                if (is_array($raidables)) {
                    foreach ($raidables as $rb) {
                        $rbId = (int) ($rb['structure_id'] ?? 0);
                        if ($rbId > 0 && isset($map[$rbId])) {
                            $map[$rbId]['is_raidable'] = true;
                        }
                    }
                }
            }
        } catch (CoreException|\Throwable) {
            // Public raidable cross-reference is best-effort
        }

        return $map;
    }

    /**
     * Warm planet & system metadata cache concurrently using curl_multi for uncached planets.
     *
     * @param int[] $planetIds
     * @return array<int, array<string, mixed>>
     */
    private function warmPlanetCache(array $planetIds): array
    {
        $cached = $this->storage->getCachedPlanetsBulk($planetIds);
        $missingPlanetIds = [];
        foreach ($planetIds as $pid) {
            $pid = (int) $pid;
            if ($pid > 0 && !isset($cached[$pid])) {
                $missingPlanetIds[$pid] = true;
            }
        }

        if (empty($missingPlanetIds) || !function_exists('curl_multi_init')) {
            return $cached;
        }

        $planetUrls = [];
        foreach (array_keys($missingPlanetIds) as $pid) {
            $planetUrls[$pid] = "https://esi.evetech.net/latest/universe/planets/{$pid}/";
        }
        $planetBodies = $this->fetchUrlsConcurrent($planetUrls, 20);

        $rawPlanets = [];
        $systemIds = [];
        foreach ($planetBodies as $pid => $json) {
            $data = json_decode($json, true);
            if (!is_array($data)) {
                continue;
            }
            $rawPlanets[(int) $pid] = $data;
            $sysId = (int) ($data['system_id'] ?? 0);
            if ($sysId > 0) {
                $systemIds[$sysId] = true;
            }
        }

        $systemUrls = [];
        foreach (array_keys($systemIds) as $sysId) {
            $systemUrls[$sysId] = "https://esi.evetech.net/latest/universe/systems/{$sysId}/";
        }
        $systemBodies = $this->fetchUrlsConcurrent($systemUrls, 20);
        $systemsMap = [];
        foreach ($systemBodies as $sysId => $json) {
            $data = json_decode($json, true);
            if (is_array($data)) {
                $systemsMap[(int) $sysId] = $data;
            }
        }

        $toSave = [];
        foreach ($rawPlanets as $pid => $pData) {
            $planetName = (string) ($pData['name'] ?? ("Planet #{$pid}"));
            $typeId = (int) ($pData['type_id'] ?? 0);
            $sysId = (int) ($pData['system_id'] ?? 0);
            $sysData = $systemsMap[$sysId] ?? [];

            $systemName = (string) ($sysData['name'] ?? '');
            if ($systemName === '' && preg_match('/^(.*?)\s+([IVXLCDM]+)$/i', $planetName, $m)) {
                $systemName = trim($m[1]);
            }
            $security = (float) ($sysData['security_status'] ?? 0.0);

            $roman = '';
            if (preg_match('/\b([IVXLCDM]+)$/i', $planetName, $rm)) {
                $roman = strtoupper($rm[1]);
            }

            $info = [
                'planet_id'       => $pid,
                'planet_name'     => $planetName,
                'planet_roman'    => $roman,
                'solar_system_id' => $sysId,
                'solar_system'    => $systemName !== '' ? $systemName : 'Unknown',
                'security'        => round($security, 1),
                'type_id'         => $typeId,
                'is_temperate'    => ($typeId === 11),
                'structure_name'  => "Orbital Skyhook - {$planetName}",
            ];

            $toSave[] = $info;
            $cached[$pid] = $info;
        }

        $this->storage->saveCachedPlanetsBulk($toSave);
        return $cached;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractSkyhookItems(mixed $payload): array
    {
        if (!is_array($payload)) {
            return [];
        }
        if (is_array($payload['skyhooks'] ?? null)) {
            return $payload['skyhooks'];
        }
        if (array_is_list($payload)) {
            return $payload;
        }
        return [];
    }

    private function extractNextCursor(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }
        $candidates = [
            $payload['cursor']['after'] ?? null,
            $payload['pagination']['after'] ?? null,
            $payload['next_cursor'] ?? null,
            $payload['after'] ?? null,
            $payload['next'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $val = trim($candidate);
                if (str_starts_with($val, 'https://esi.evetech.net/')) {
                    $val = substr($val, strlen('https://esi.evetech.net'));
                }
                return $val;
            }
        }
        return null;
    }

    /**
     * Fetch public ESI JSON endpoints concurrently in bounded batches.
     *
     * @param array<int, string> $urlsById
     * @return array<int, string>
     */
    private function fetchUrlsConcurrent(array $urlsById, int $batchSize = 20): array
    {
        $results = [];
        foreach (array_chunk($urlsById, $batchSize, true) as $chunk) {
            $mh = curl_multi_init();
            $handles = [];
            $errorRemainById = [];

            foreach ($chunk as $id => $url) {
                $errorRemainById[$id] = null;
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 10,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_USERAGENT      => 'Neucore-AnarTEL/1.1 (+https://github.com/Doturn/neucore-anartel)',
                    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                    CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$errorRemainById, $id): int {
                        $len = strlen($headerLine);
                        $parts = explode(':', $headerLine, 2);
                        if (count($parts) === 2 && strcasecmp(trim($parts[0]), 'X-ESI-Error-Limit-Remain') === 0) {
                            $val = trim($parts[1]);
                            if (is_numeric($val)) {
                                $errorRemainById[$id] = (int) $val;
                            }
                        }
                        return $len;
                    },
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$id] = $ch;
            }

            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    curl_multi_select($mh, 0.5);
                }
            } while ($active && $status === CURLM_OK);

            $abortRemaining = false;
            foreach ($handles as $id => $ch) {
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $body = curl_multi_getcontent($ch);
                if ($code === 420) {
                    $abortRemaining = true;
                    $this->logger->warning('[AnarTEL] ESI HTTP 420 error limit reached during planet cache warm; aborting remaining batches.');
                } elseif ($errorRemainById[$id] !== null && $errorRemainById[$id] < 20) {
                    $abortRemaining = true;
                    $this->logger->warning("[AnarTEL] ESI error limit remaining dropped to {$errorRemainById[$id]}; aborting remaining batches.");
                }

                if ($code === 200 && is_string($body) && $body !== '') {
                    $results[$id] = $body;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);

            if ($abortRemaining) {
                break;
            }
        }

        return $results;
    }

    private function resolveCorporationIdFromEsi(int $characterId): int
    {
        try {
            $resp = $this->esiClient->request("/latest/characters/{$characterId}/");
            if ($resp->getStatusCode() === 200) {
                $data = json_decode((string) $resp->getBody(), true);
                return (int) ($data['corporation_id'] ?? 0);
            }
        } catch (CoreException|\Throwable) {
        }
        return 0;
    }

    /**
     * @return array<string, int>
     */
    private function emptyStats(): array
    {
        return [
            'total'      => 0,
            'anarchy'    => 0,
            'vulnerable' => 0,
            'optimal'    => 0,
            'theft'      => 0,
        ];
    }
}
