<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait YaleCompatibility
{
    // c4_alarm meldet zusätzlich zum allgemeinen lock_action-Expose diese Vorgänge.
    private const YALE_ALARM_ACTIONS = [
        'keypad_lock', 'keypad_unlock', 'manual_lock_key_or_thumbturn', 'manual_unlock_key_or_thumbturn',
        'lock_module', 'unlock_module', 'manual_lock_touch'
    ];

    /** Nur ein vollständiges Wertepaar aus derselben Nachricht darf die Anzeige bestätigen. */
    protected function ObserveYaleReport(array $raw, array $values, bool $retained, array $policy): void
    {
        if (!array_intersect_key($raw, ['state' => true, 'lock_state' => true, 'alarm' => true, 'tamper' => true])) {
            return;
        }
        $pair = [$values['state'] ?? null, $values['lock_state'] ?? null];
        $previous = json_decode($this->GetBuffer('YaleReport'), true);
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
        $this->SetBuffer('YaleReport', json_encode([$policy['revision'] ?? '', $status], JSON_THROW_ON_ERROR));
    }

    protected function HasSecurityTileCapabilities(): bool
    {
        return ($this->DevicePolicy()['model'] ?? '') === 'ZYA-C4-MOD-S' || parent::HasSecurityTileCapabilities();
    }

    protected function BuildSecurityTileData(): array
    {
        $data = parent::BuildSecurityTileData();
        $policy = $this->DevicePolicy();
        if (($policy['model'] ?? '') !== 'ZYA-C4-MOD-S') {
            return $data;
        }
        $report = json_decode($this->GetBuffer('YaleReport'), true);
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

    private static function VerifyYaleEndpoint(array $fields, array $definition): array
    {
        $endpoint = $definition['endpoints'][1] ?? [];
        $input = $endpoint['clusters']['input'] ?? $endpoint['inputClusters'] ?? [];
        $valid = !empty($definition['ieeeAddr']) && ($definition['manufacturerName'] ?? '') === 'Yale'
            && (string) ($endpoint['id'] ?? 1) === '1' && \is_array($input)
            && (\in_array('closuresDoorLock', $input, true) || \in_array(257, $input, true) || \in_array('257', $input, true))
            && isset($fields['lock_state']) && \in_array($fields['state']['endpoint'], ['', '1'], true)
            && \in_array($fields['lock_state']['endpoint'], ['', '1'], true);
        foreach ($fields as $key => $field) {
            if (preg_match('/^(?:lock_)?state_\d+$/D', $key)) {
                unset($fields[$key]);
            } elseif (!$valid) {
                $fields[$key]['access'] &= 1;
                $fields[$key]['conflict'] = true;
            }
        }
        $fields['state']['verified'] = $valid;
        return $fields;
    }
}
