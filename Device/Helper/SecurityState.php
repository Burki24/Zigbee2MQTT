<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait SecurityState
{
    /** Keine Freigabe aus früheren Variablenwerten oder aus dem MQTT-Cache ableiten. */
    protected function SecurityReportedValues(array $policy): array
    {
        $state = json_decode($this->GetBuffer('SecurityReportedValues'), true);
        return isset($policy['revision']) && ($state['revision'] ?? null) === $policy['revision']
            && \is_array($state['reported'] ?? null) ? $state['reported'] : [];
    }

    /** Nur tatsächlich aktualisierte Variablen bestätigen. */
    protected function CompleteSecurityReport(array $payload, bool $retained, array $policy): void
    {
        if (!isset($payload['contact']) && !isset($payload['alarm']) && !isset($payload['tamper'])) {
            return;
        }
        if (!isset($policy['revision'])) {
            return;
        }
        $reported = $this->SecurityReportedValues($policy);
        foreach (['contact', 'alarm', 'tamper'] as $name) {
            $tokens = $policy['fields'][$name]['tokens'] ?? [];
            if (!isset($payload[$name]) || !$tokens) {
                continue;
            }
            $value = \is_bool($payload[$name]) ? $payload[$name] : $payload[$name] === ($policy['original'][$name]['tokens'][0] ?? $tokens[0]);
            $id = @IPS_GetObjectIDByIdent($name, $this->InstanceID);
            unset($reported[$name]);
            if ($id && !$retained && IPS_GetVariable($id)['VariableUpdated'] > 0 && GetValue($id) === $value) {
                $reported[$name] = ['id' => $id, 'value' => $value];
            }
        }
        $this->SetBuffer('SecurityReportedValues', json_encode(['revision' => $policy['revision'], 'reported' => $reported], JSON_THROW_ON_ERROR));
    }

    /** Nur ein vollständiges Wertepaar aus derselben Nachricht darf die Anzeige bestätigen. */
    protected function ObserveLockReport(array $raw, array $values, bool $retained, array $policy): void
    {
        if (!array_intersect_key($raw, ['state' => true, 'lock_state' => true, 'alarm' => true, 'tamper' => true])) {
            return;
        }
        $pair = [$values['state'] ?? null, $values['lock_state'] ?? null];
        $previous = json_decode($this->GetBuffer('LockReport'), true);
        $tamper = ($raw['tamper'] ?? null) === true || (($previous[1] ?? '') === 'Tamper alarm'
            && ($retained || ($raw['tamper'] ?? null) !== false));
        $status = match (true) {
            $tamper                                                    => 'Tamper alarm',
            ($raw['alarm'] ?? '') === 'deadbolt_jammed'                => 'Bolt jammed',
            !empty($raw['alarm'])                                      => 'Lock alarm',
            $pair[1] === 'not_fully_locked'                            => 'Not fully locked',
            $retained || empty($policy['fields']['state']['verified']) => 'Unknown',
            $pair === ['LOCK', 'locked']                               => 'Reported locked',
            $pair === ['UNLOCK', 'unlocked']                           => 'Reported unlocked',
            isset($pair[0], $pair[1])                                  => 'Conflicting states',
            default                                                    => 'Unknown'
        };
        $this->SetBuffer('LockReport', json_encode([$policy['revision'] ?? '', $status], JSON_THROW_ON_ERROR));
    }

    protected function HasSecurityTileCapabilities(): bool
    {
        return !empty($this->DevicePolicy()['fields']['state']['lock']) || parent::HasSecurityTileCapabilities();
    }

    protected function BuildSecurityTileData(): array
    {
        $data = parent::BuildSecurityTileData();
        $policy = $this->DevicePolicy();
        if (empty($policy['fields']['state']['lock'])) {
            return $data;
        }
        $report = json_decode($this->GetBuffer('LockReport'), true);
        $status = isset($policy['revision']) && ($report[0] ?? null) === $policy['revision'] ? $report[1] : 'Unknown';
        $level = match ($status) {
            'Reported locked'                           => 'safe',
            'Bolt jammed', 'Tamper alarm', 'Lock alarm' => 'alert',
            'Unknown'                                   => 'info',
            default                                     => 'warning'
        };
        $data['primary'] = [
            'ident'     => 'lock_state', 'label' => $this->Translate('Lock status'),
            'formatted' => $this->Translate($status), 'level' => $level,
            'icon'      => $level === 'alert' ? 'alert' : 'door'
        ];
        $data['values']['lock_state'] = $data['primary'] + ['available' => true, 'primary' => true];
        return $data;
    }

    private static function VerifyLockEndpoint(array $fields, array $definition): array
    {
        $matches = [];
        foreach ($definition['endpoints'] ?? [] as $key => $endpoint) {
            $input = $endpoint['clusters']['input'] ?? $endpoint['inputClusters'] ?? [];
            $id = (string) ($endpoint['id'] ?? $key);
            if (\is_array($input) && (\in_array('closuresDoorLock', $input, true) || \in_array(257, $input, true) || \in_array('257', $input, true))
                && \in_array($fields['state']['endpoint'], ['', $id], true)
                && \in_array($fields['lock_state']['endpoint'] ?? '', ['', $id], true)) {
                $matches[] = $id;
            }
        }
        $valid = !empty($definition['ieeeAddr']) && count($matches) === 1;
        foreach (['state', 'lock_state'] as $name) {
            if (!isset($fields[$name])) {
                continue;
            }
            if ($valid) {
                $fields[$name]['endpoint'] = $matches[0];
            } else {
                $fields[$name]['access'] &= 1;
                $fields[$name]['conflict'] = true;
            }
        }
        $fields['state']['verified'] = $valid;
        return $fields;
    }

    private function HasLegacyLockVariable(): bool
    {
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            if (preg_match('/^(?:lock_)?state_\d+$/D', IPS_GetObject($child)['ObjectIdent'])) {
                return true;
            }
        }
        return false;
    }
}
