<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait ImouCompatibility
{
    /** Keine Freigabe aus früheren Variablenwerten oder aus dem MQTT-Cache ableiten. */
    protected function ImouReportedValues(array $policy): array
    {
        $state = json_decode($this->GetBuffer('ImouReportedValues'), true);
        return isset($policy['revision']) && ($state['revision'] ?? null) === $policy['revision']
            && \is_array($state['reported'] ?? null) ? $state['reported'] : [];
    }

    /** Die abgeleitete Alarmmeldung gehört weder in die MQTT-Historie noch in den Variablenkatalog. */
    protected function CompleteImouReport(array $payload, bool $retained): void
    {
        if (!isset($payload['contact']) && !isset($payload['alarm']) && !isset($payload['tamper'])) {
            return;
        }
        $policy = $this->DevicePolicy();
        if (!\in_array($policy['model'] ?? '', ['ZD1-EN', 'ZD2-EN'], true) || !isset($policy['revision'])) {
            return;
        }
        $reported = $this->ImouReportedValues($policy);
        foreach (['contact', 'alarm', 'tamper'] as $name) {
            if (!\is_bool($payload[$name] ?? null) || !isset($policy['fields'][$name])) {
                continue;
            }
            $id = @IPS_GetObjectIDByIdent($name, $this->InstanceID);
            unset($reported[$name]);
            if ($id && !$retained && IPS_GetVariable($id)['VariableUpdated'] > 0 && GetValue($id) === $payload[$name]) {
                $reported[$name] = ['id' => $id, 'value' => $payload[$name]];
            }
        }
        $this->SetBuffer('ImouReportedValues', json_encode(['revision' => $policy['revision'], 'reported' => $reported], JSON_THROW_ON_ERROR));

        if ($retained || $policy['model'] !== 'ZD1-EN' || !\is_bool($payload['contact'] ?? null)
            || isset($policy['fields']['alarm']) || ($policy['fields']['contact']['tokens'] ?? []) !== [false, true]
            || ($policy['original']['alarm']['tokens'] ?? []) !== [true, false] || !empty($policy['retired']['alarm']['independent'])
            || ($policy['retired']['alarm']['tokens'] ?? []) !== [true, false]
            || $policy['retired']['alarm']['endpoint'] !== $policy['fields']['contact']['endpoint']) {
            return;
        }
        $id = $policy['original']['alarm']['id'] ?? false;
        if (!$id || @IPS_GetObjectIDByIdent('alarm', $this->InstanceID) !== $id || IPS_GetVariable($id)['VariableType'] !== VARIABLETYPE_BOOLEAN) {
            return;
        }
        if (!isset($reported['contact']) && @IPS_GetObjectIDByIdent('contact', $this->InstanceID)) {
            $this->SendDebug(__FUNCTION__, 'Contact update failed, skipping legacy alarm', 0);
            return;
        }
        if (!$this->SetValue('alarm', !$payload['contact'])) {
            $this->SetBuffer('ImouReportedValues', '');
            $this->SendDebug(__FUNCTION__, 'Could not update legacy alarm from contact', 0);
        }
    }
}
