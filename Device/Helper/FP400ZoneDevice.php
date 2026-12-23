<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

require_once dirname(__DIR__, 2) . '/libs/FP400Zone.php';

/**
 * Serializes commands for the FP400 and associates them with its reported zone state.
 */
trait FP400ZoneDevice
{
    private const FP400_ZONE_BUFFER = 'FP400ZoneState';
    private const FP400_ZONE_BOUNDARY = 'FP400ZoneReportBoundary';
    private const FP400_CONTEXT_RECHECK = 'FP400ContextRecheck';
    private const FP400_ZONE_TIMEOUT = 15;
    private const FP400_ZONE_READ_BACK_DELAY = 5;
    private const FP400_ZONE_READ_PAYLOAD = ['native_zones' => ''];

    public function GetFP400ZoneState(): array
    {
        $state = $this->WithFP400ZoneLock(fn (): array => $this->ReadFP400ZoneState()) ?? [];
        if ($state === []) {
            return [];
        }
        unset($state['listState']);
        $payload = $this->lastPayload;
        $firmware = $payload['update']['installed_version'] ?? $payload['update__installed_version'] ?? null;
        $state['firmware'] = \is_int($firmware) || \is_string($firmware) ? $firmware : null;
        $mode = $payload['installation_mode'] ?? null;
        $side = $payload['side_installation'] ?? null;
        $height = $payload['installation_height'] ?? null;
        $state['mounting'] = [
            'mode'   => \in_array($mode, ['wall', 'ceiling'], true) ? $mode : null,
            'side'   => \in_array($side, ['wall', 'left_corner', 'right_corner'], true) ? $side : null,
            'height' => \is_int($height) && $height > 0 && $height <= 65535 ? $height : null
        ];
        $state['software'] = $this->ReadFP400SoftwareZoneState($state['scope']);
        return $state;
    }

    public function RequestFP400ZoneCommand(string $action, array $request): string
    {
        if (!\in_array($action, ['read', 'read_direct', 'write', 'remove', 'write_area'], true)) {
            return 'invalid';
        }

        $operation = $this->WithFP400ZoneLock(function () use ($action, $request): array|string
        {
            $state = $this->ReadFP400ZoneState();
            if ($state === [] || !$state['native'] || ($request['scope'] ?? null) !== $state['scope']) {
                return 'unavailable';
            }
            if ($state['pending'] !== null) {
                return 'busy';
            }
            // An intervening command can leave the revision unchanged. Check the chain under the same lock as reservation.
            if (isset($request['previousCommand']) && $request['previousCommand'] !== ($state['result']['id'] ?? null)) {
                return 'refresh';
            }
            if (!$this->HasActiveParent()) {
                return 'offline';
            }

            $zone = null;
            $zoneId = null;
            $extended = $action === 'write_area' || ($action === 'read_direct' && ($request['areas'] ?? false) === true);
            if (($extended && !$state['areaSupported']) || ($action === 'read_direct' && $this->GetConfiguredIEEE() === '')) {
                return 'unavailable';
            }
            if ($action === 'write' || $action === 'remove') {
                if ($state['revision'] === null || ($request['revision'] ?? null) !== $state['revision']) {
                    return 'refresh';
                }
                $zoneId = $request['zone_id'] ?? null;
                if (!\is_int($zoneId) || $zoneId < 1 || $zoneId > 8) {
                    return 'invalid';
                }
                $currentZone = $this->FindFP400Zone($state['zones'], $zoneId);
                if ($action === 'write') {
                    $zone = FP400Zone::Normalize($request);
                    if ($zone === null) {
                        return 'invalid';
                    }
                    if ($zone === $currentZone) {
                        return 'unchanged';
                    }
                } elseif ($currentZone === null) {
                    return 'unchanged';
                }
            }

            $pending = [
                'id'       => bin2hex(random_bytes(12)),
                'action'   => $action,
                'zone_id'  => $zoneId,
                'zone'     => $zone,
                'deadline' => microtime(true) + self::FP400_ZONE_TIMEOUT
            ];
            if ($extended) {
                $pending['areas'] = true;
            }
            if ($action === 'write_area') {
                $area = $request['area'] ?? null;
                $mask = $request['mask_hex'] ?? null;
                if (!\in_array($area, FP400Zone::AREA_KEYS, true) || !\is_string($mask) || !preg_match('/\A[0-9a-f]{80}\z/i', $mask)) {
                    return 'invalid';
                }
                $snapshot = $state['result'];
                if (!isset($request['previousCommand'], $snapshot['areas']) || $snapshot['status'] !== 'direct'
                    || $snapshot['revision'] !== $state['revision'] || $snapshot['areas'] !== ($state['areas'] ?? null)) {
                    return 'refresh';
                }
                if ($snapshot['areas'][$area] === strtolower($mask)) {
                    return 'unchanged';
                }
                $pending['area'] = $area;
                $pending['expected'] = $snapshot['areas'];
                $pending['expected'][$area] = strtolower($mask);
                $pending['zoneRevision'] = $snapshot['revision'];
                $state['areaRevision'] = null;
            }
            $state['pending'] = $pending;
            $this->SetBuffer(self::FP400_ZONE_BOUNDARY, json_encode(hrtime(true), JSON_THROW_ON_ERROR));
            $this->StoreFP400ZoneState($state);
            return $pending;
        });
        if (!\is_array($operation)) {
            return $operation ?? 'busy';
        }

        $context = $this->GetFP400ZoneContext();
        try {
            if (($context['native'] ?? false) && ($context['scope'] ?? '') === ($request['scope'] ?? null)
                && (empty($operation['areas']) || $context['areaSupported'])
                && $this->SendFP400ZoneCommand($operation)) {
                return $operation['id'];
            }
        } catch (\Throwable $error) {
            $this->SendDebug('FP400 zone command failed', $error::class, 0);
        }

        $this->WithFP400ZoneLock(function () use ($operation): void
        {
            $state = $this->ReadFP400ZoneState();
            if (($state['pending']['id'] ?? null) === $operation['id']) {
                $state['pending'] = null;
                if (!empty($operation['areas'])) {
                    $state['areaRevision'] = null;
                }
                if (\in_array($operation['action'], ['write', 'remove'], true)) {
                    $state['revision'] = null;
                }
                $state['result'] = ['id' => $operation['id'], 'status' => 'send_failed'];
                $this->StoreFP400ZoneState($state);
            }
        });
        return 'send_failed';
    }

    /**
     * Verify each area write directly. Numbered zones retain their delayed MQTT fallback.
     */
    public function VerifyPendingFP400ZoneCommand(string $scope, string $commandID): bool
    {
        $read = $this->WithFP400ZoneLock(function () use ($scope, $commandID): bool|string
        {
            $state = $this->ReadFP400ZoneState();
            $pending = $state['pending'] ?? null;
            if (($state['scope'] ?? null) !== $scope || !($state['native'] ?? false)
                || $pending === null || $pending['id'] !== $commandID || !\in_array($pending['action'], ['write', 'remove', 'write_area'], true)
                || ($pending['readBackRequested'] ?? false)
                || ($pending['action'] !== 'write_area' && $pending['deadline'] - microtime(true) > self::FP400_ZONE_TIMEOUT - self::FP400_ZONE_READ_BACK_DELAY)
                || !$this->HasActiveParent()
            ) {
                return false;
            }
            $state['pending']['readBackRequested'] = true;
            $this->StoreFP400ZoneState($state);
            return $pending['action'];
        });
        if (!\is_string($read)) {
            return false;
        }
        $context = $this->GetFP400ZoneContext();
        if (!($context['native'] ?? false) || $context['scope'] !== $scope) {
            return false;
        }
        if ($read === 'write_area') {
            return $context['areaSupported'] && $this->SendFP400ZoneCommand(['action' => 'read_direct', 'areas' => true, 'id' => $commandID]);
        }
        return $this->Command('get', json_encode(self::FP400_ZONE_READ_PAYLOAD, JSON_THROW_ON_ERROR));
    }

    /**
     * Only explicitly supported complete lists have membership semantics.
     * IDs describe the latest accepted list. Only a verified list proves presence
     * or absence. MQTT slots describe the positional variables, even after a
     * direct read, which never writes those variables.
     */
    protected function GetNativeZoneListState(): ?array
    {
        $state = $this->WithFP400ZoneLock(fn (): array => $this->ReadFP400ZoneState());
        return $this->FP400ListState($state ?? []);
    }

    /** A direct read confirms the length. Only matching MQTT reports establish slot order. */
    protected function GetNativeZoneMaintenanceData(?array $payload = null): array
    {
        if ($this->ReadAttributeString('Model') !== 'FP400') {
            return [];
        }
        $ids = $payload === null ? [] : $this->ReadAttributeArray(self::FP400_STATUS_IDS);
        $status = $ids === [] ? [] : ['statusIDs' => $ids];
        $list = $payload === null ? null : $this->GetNativeZoneListState();
        if (!($list['valid'] ?? false)) {
            return ['native_zones' => $status];
        }

        $fields = [];
        if ($list['mqttMatches']) {
            foreach ($list['mqttSlots'] ?? [] as $index => $slot) {
                $entry = $payload['native_zones'][$index] ?? [];
                if (($entry['zone_id'] ?? null) !== $slot['id'] || ($list['presence'][$slot['id']] ?? null) !== 'present') {
                    continue;
                }
                // Null fields are skipped by the payload processor and leave the previous value in place.
                $fields[$index] = array_values(array_filter($slot['fields'], static fn ($field): bool => isset($entry[$field])));
            }
        }
        return ['native_zones' => $status + ['count' => \count($list['ids']), 'fields' => $fields]];
    }

    protected function AcceptNativeZonesReport(string $rawPayload, bool $retained, int|float $received): bool
    {
        if ($this->ReadAttributeString('Model') !== 'FP400') {
            return true;
        }
        // Associative JSON decoding loses the distinction between [] and {} (also {"0": ...}).
        $entries = $retained ? null : (json_decode($rawPayload)->native_zones ?? null);
        $zones = $this->NormalizeFP400Zones($entries);
        if ($zones === null) {
            return false;
        }
        return $this->WithFP400ZoneLock(function () use ($zones, $entries, $received): bool
        {
            // Ein bereits eingetroffener Report darf weder einen späteren Auftrag bestätigen
            // noch das zwischenzeitlich direkt gelesene Ergebnis ersetzen.
            if ($received < ($this->GetBuffer(self::FP400_ZONE_BOUNDARY) ?: '0')) {
                return false;
            }
            $state = $this->ReadFP400ZoneState();
            if ($state === [] || !$state['native']) {
                return true;
            }

            $pending = $state['pending'];
            if (\in_array($pending['action'] ?? null, ['read_direct', 'write_area'], true)) {
                return false;
            }
            $previous = $state;
            if ($pending === null && $state['revision'] === null && \in_array($state['result']['status'], ['unconfirmed', 'send_failed'], true)) {
                // Cached MQTT fields can reappear with unrelated device reports after a timeout.
                // Require a new explicit read before permitting another edit in this case.
                return false;
            }
            if ($pending !== null && $pending['action'] !== 'read') {
                // Keep the pre-command list intact until the complete expected state arrives.
                $expected = array_column($state['zones'], null, 'zone_id');
                if ($pending['action'] === 'remove') {
                    unset($expected[$pending['zone_id']]);
                } else {
                    $expected[$pending['zone_id']] = $pending['zone'];
                }
                ksort($expected);
                if (array_values($expected) !== $zones) {
                    return false;
                }
            }
            $this->UpdateFP400ZoneList($state, $zones, $entries);

            if ($pending !== null) {
                $state['pending'] = null;
                $state['result'] = ['id' => $pending['id'], 'status' => 'reported'];
            }
            if ($state !== $previous) {
                $this->StoreFP400ZoneState($state);
            }
            return true;
        }) === true;
    }

    private function FP400ListState(array $state): ?array
    {
        if (!($state['native'] ?? false)) {
            return null;
        }

        $list = $state['listState'] ?? [];
        $valid = ($list['valid'] ?? false) && isset($list['confirmedAt'], $state['revision']);
        $ids = array_column($state['zones'] ?? [], 'zone_id');
        $presence = array_fill(1, 8, $valid ? 'absent' : 'unknown');
        if ($valid) {
            foreach ($ids as $id) {
                $presence[$id] = 'present';
            }
        }
        return [
            'path'        => 'native_zones',
            'scope'       => $state['scope'],
            'source'      => $list['source'] ?? null,
            'valid'       => $valid,
            'confirmedAt' => $list['confirmedAt'] ?? null,
            'ids'         => $ids,
            'presence'    => $presence,
            'mqttSlots'   => $list['mqttSlots'] ?? null,
            'mqttMatches' => $valid && ($list['mqttRevision'] ?? null) === $state['revision']
        ];
    }

    /** Called under the zone lock. Keep metadata in the same volatile buffer as the list. */
    private function UpdateFP400ZoneList(array &$state, array $zones, ?array $mqttEntries): void
    {
        $revision = hash('sha256', json_encode($zones, JSON_THROW_ON_ERROR));
        $list = $state['listState'] ?? [];
        if ($mqttEntries === null) {
            $list['source'] = 'direct';
            $list['valid'] = true;
            $list['confirmedAt'] = time();
        } else {
            $list['source'] = 'mqtt';
            // Once contradicted, even a replay of the original report cannot restore trust.
            $list['valid'] = ($list['valid'] ?? false) && $revision === $state['revision'];
            $list['mqttRevision'] = $revision;
            $list['mqttSlots'] = array_map(static fn (\stdClass $entry): array => [
                'id'     => $entry->zone_id,
                'fields' => array_keys((array) $entry)
            ], $mqttEntries);
        }
        $state['listState'] = $list;
        $state['zones'] = $zones;
        $state['revision'] = $revision;
    }

    private function SendFP400ZoneCommand(array $operation): bool
    {
        if ($operation['action'] === 'read_direct') {
            // The async command ID also correlates the extension response. Never fall back to /get.
            $ieee = $this->GetConfiguredIEEE();
            return $ieee !== '' && $this->SendData(
                self::SYMCON_EXTENSION_REQUEST . self::FP400_ZONE_QUERY . $ieee,
                ['transaction' => $operation['id']] + (!empty($operation['areas']) ? ['areas' => true] : []),
                0
            ) === true;
        }
        [$topic, $payload] = match ($operation['action']) {
            'read'       => ['get', self::FP400_ZONE_READ_PAYLOAD],
            'write'      => ['set', ['native_zone' => $operation['zone']]],
            'remove'     => ['set', ['native_zone_remove' => $operation['zone_id']]],
            'write_area' => ['set', [$operation['area'] => $operation['expected'][$operation['area']]]]
        };
        return $this->Command($topic, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function ReceiveDirectFP400Zones(array $reply): void
    {
        $this->WithFP400ZoneLock(function () use ($reply): void
        {
            $state = $this->ReadFP400ZoneState();
            $pending = $state['pending'] ?? null;
            $areaWrite = ($pending['action'] ?? '') === 'write_area' && ($pending['readBackRequested'] ?? false);
            if ((!$areaWrite && ($pending['action'] ?? '') !== 'read_direct') || ($reply['transaction'] ?? null) !== $pending['id']
                || ($reply['ieee_address'] ?? null) !== $this->GetConfiguredIEEE()) {
                return;
            }

            $state['pending'] = null;
            $zones = ($reply['status'] ?? '') === 'ok' && !array_key_exists('error', $reply)
                ? $this->NormalizeFP400Zones($reply['native_zones'] ?? null) : null;
            $extended = !empty($pending['areas']);
            $areas = $extended && $state['areaSupported'] && ($reply['areas'] ?? null) instanceof \stdClass
                ? FP400Zone::NormalizeAreas((array) $reply['areas']) : null;
            if ($extended) {
                $state['areaRevision'] = null;
            }
            if ($zones === null || ($extended && $areas === null)) {
                $error = $reply['error'] ?? null;
                if ($extended && $areas === null && ($zones !== null || $error === 'invalid_areas')) {
                    $error = 'invalid_areas';
                }
                $state['result'] = [
                    'id'     => $pending['id'],
                    'status' => \in_array($error, ['unavailable', 'read_failed', 'invalid_areas'], true) ? $error : 'invalid_zones'
                ];
                // Earlier extensions return a normal zone list even when asked for masks.
                // Keep a matching native confirmation, without issuing a new validity event.
                if ($zones === null || $zones !== $state['zones']) {
                    $state['revision'] = null;
                }
            } else {
                $this->UpdateFP400ZoneList($state, $zones, null);
                // Later ordinary MQTT reports may update the display, never the correlated snapshot.
                $state['result'] = ['id' => $pending['id'], 'status' => 'direct', 'zones' => $zones, 'revision' => $state['revision']];
                if ($areas !== null) {
                    $state['areas'] = $areas;
                    if ($areaWrite && ($areas !== $pending['expected'] || $state['revision'] !== $pending['zoneRevision'])) {
                        $state['result'] = ['id' => $pending['id'], 'status' => 'area_changed'];
                    } else {
                        $state['areaRevision'] = hash('sha256', json_encode($areas, JSON_THROW_ON_ERROR));
                        $state['result']['areas'] = $areas;
                        $state['result']['areaRevision'] = $state['areaRevision'];
                    }
                }
            }
            $this->SetBuffer(self::FP400_ZONE_BOUNDARY, json_encode(hrtime(true), JSON_THROW_ON_ERROR));
            $this->StoreFP400ZoneState($state, $zones !== null && (!$extended || $areas !== null));
        });
    }

    private function NormalizeFP400Zones(mixed $report): ?array
    {
        if (!\is_array($report) || !array_is_list($report) || \count($report) > 8) {
            return null;
        }
        $zones = [];
        foreach ($report as $entry) {
            $zone = $entry instanceof \stdClass ? FP400Zone::Normalize((array) $entry) : null;
            if ($zone === null || isset($zones[$zone['zone_id']])) {
                return null;
            }
            $zones[$zone['zone_id']] = $zone;
        }
        ksort($zones);
        return array_values($zones);
    }

    private function GetFP400ZoneContext(): array
    {
        if ($this->ReadAttributeString('Model') !== 'FP400') {
            return [];
        }
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        $topic = $this->ReadPropertyString(self::MQTT_TOPIC);
        if ($base === '' || $topic === '' || !IPS_InstanceExists($this->InstanceID)) {
            return [];
        }
        $exposes = $this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES);
        $properties = array_column($exposes, 'access', 'property');
        $native = (($properties['native_zones'] ?? 0) & 4) !== 0
            && (($properties['native_zone'] ?? 0) & 2) !== 0 && (($properties['native_zone_remove'] ?? 0) & 2) !== 0;
        if (!$native && !$this->SupportsFP400SoftwareZones($this->ReadAttributeArray(self::ATTRIBUTE_DEVICE_OPTION_DEFINITIONS))) {
            return [];
        }
        $areaSupported = $native && $this->GetConfiguredIEEE() !== '';
        $features = array_column($exposes, null, 'property');
        foreach (FP400Zone::AREA_KEYS as $key) {
            $areaSupported = $areaSupported && ($features[$key]['type'] ?? null) === 'text'
                && \is_int($properties[$key] ?? null) && ($properties[$key] & 6) === 6;
        }
        $ieee = $this->ReadPropertyString('IEEE') ?: $this->ReadAttributeString('IEEE');
        $identity = hash('sha256', json_encode([$this->InstanceID, $ieee ?: [$base, $topic]], JSON_THROW_ON_ERROR));
        return [
            'identity'      => $identity,
            'native'        => $native,
            'areaSupported' => $areaSupported,
            'scope'         => hash('sha256', json_encode([$identity, IPS_GetInstance($this->InstanceID)['ConnectionID'], $base, $topic], JSON_THROW_ON_ERROR))
        ];
    }

    /** A change away from and back to the same device must not revive an old confirmation. */
    private function SynchronizeFP400ListContext(): void
    {
        if ($this->GetBuffer(self::FP400_ZONE_BUFFER) === '' && $this->ReadAttributeArray(self::FP400_STATUS_IDS) === []) {
            return;
        }
        $synchronized = $this->WithFP400ZoneLock(function (): bool
        {
            $state = json_decode($this->GetBuffer(self::FP400_ZONE_BUFFER), true);
            $context = $this->GetFP400ZoneContext();
            if (!($context['native'] ?? false) || ($state['scope'] ?? null) !== $context['scope']) {
                $this->SetBuffer(self::FP400_ZONE_BUFFER, '');
                $this->PublishFP400ZoneStatus([]);
            } elseif ($this->GetConfiguredIEEE() === '' && isset($state['listState']['confirmedAt'])) {
                // The legacy scope can still contain the last IEEE from the device attributes.
                unset($state['listState']);
                $this->StoreFP400ZoneState($state);
            } elseif (isset($state['pending']) || $this->GetBuffer(self::FP400_STATUS_RETRY) !== '') {
                $this->RefreshFP400ZoneStatus();
            }
            return true;
        });
        if ($synchronized !== true) {
            // Only record the missed context here. The owner of the lock may still be writing the zone buffer.
            $context = $this->GetFP400ZoneContext();
            $scope = ($context['native'] ?? false) ? $context['scope'] : 'reset';
            $previous = $this->GetBuffer(self::FP400_CONTEXT_RECHECK);
            $this->SetBuffer(self::FP400_CONTEXT_RECHECK, $previous === '' || $previous === $scope ? $scope : 'reset');
            $this->InvalidateBusyFP400Status();
        }
    }

    /** Consume a missed context change before accepting even a late reply or a return to the old topic. */
    private function ReconcileFP400Context(string $scope): void
    {
        $this->SetBuffer(self::FP400_CONTEXT_RECHECK, '');
        $state = json_decode($this->GetBuffer(self::FP400_ZONE_BUFFER), true);
        if (($state['scope'] ?? null) !== $scope || ($this->GetFP400ZoneContext()['scope'] ?? null) !== $scope) {
            $this->SetBuffer(self::FP400_ZONE_BUFFER, '');
        } elseif (isset($state['listState'])) {
            // Preserve a pending command on the same device, but require a fresh confirmation.
            $state['listState']['valid'] = false;
            $this->SetBuffer(self::FP400_ZONE_BUFFER, json_encode($state, JSON_THROW_ON_ERROR));
        }
    }

    private function ReadFP400ZoneState(?bool &$expired = null): array
    {
        $expired = false;
        $context = $this->GetFP400ZoneContext();
        if ($context === []) {
            return [];
        }

        $state = json_decode($this->GetBuffer(self::FP400_ZONE_BUFFER), true);
        if (($state['scope'] ?? null) !== $context['scope']) {
            return $context + [
                'zones'    => null,
                'revision' => null,
                'pending'  => null,
                'result'   => ['id' => '', 'status' => '']
            ];
        }
        if (!$context['native']) {
            return $context + ['zones' => null, 'revision' => null, 'pending' => null, 'result' => []];
        }
        $pending = $state['pending'];
        if ($pending !== null && $pending['deadline'] <= microtime(true)) {
            $expired = true;
            if (!empty($pending['areas'])) {
                $state['areaRevision'] = null;
            }
            $state['revision'] = null;
            $state['pending'] = null;
            $state['result'] = ['id' => $pending['id'], 'status' => 'unconfirmed'];
            $this->StoreFP400ZoneState($state);
        }
        return $context + $state;
    }

    private function StoreFP400ZoneState(array $state, bool $confirmed = false): void
    {
        if (isset($state['listState']) && ($state['revision'] === null
            || \in_array($state['pending']['action'] ?? null, ['write', 'remove'], true)
            || ($state['result']['status'] ?? '') === 'send_failed')) {
            $state['listState']['valid'] = false;
        }
        $this->SetBuffer(self::FP400_ZONE_BUFFER, json_encode($state, JSON_THROW_ON_ERROR));
        $this->PublishFP400ZoneStatus($state, $confirmed);
    }

    private function FindFP400Zone(array $zones, int $zoneId): ?array
    {
        foreach ($zones as $zone) {
            if ($zone['zone_id'] === $zoneId) {
                return $zone;
            }
        }
        return null;
    }

    private function WithFP400ZoneLock(\Closure $callback): mixed
    {
        $lock = 'Z2M_FP400_Zones_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return null;
        }
        try {
            $scope = $this->GetBuffer(self::FP400_CONTEXT_RECHECK);
            if ($scope !== '') {
                $this->ReconcileFP400Context($scope);
            }
            return $callback();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }
}
