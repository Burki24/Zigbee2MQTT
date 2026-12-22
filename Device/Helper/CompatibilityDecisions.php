<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Einmalige Entscheidungen für schon verwendete Variablen. Kein MQTT oder SetValue. */
trait CompatibilityDecisions
{
    private function CompatibilityChoices(array $policy): array
    {
        if (empty($policy['revision']) || empty($policy['scope']['ieee'])) {
            return [];
        }
        $lock = !empty($policy['fields']['state']['lock']);
        $ident = $lock ? 'state' : 'child_lock';
        $entry = $policy['original'][$ident] ?? [];
        if (empty($entry['id']) || empty($entry['existing']) || !IPS_VariableExists($entry['id'])
            || IPS_GetVariable($entry['id'])['VariableType'] !== VARIABLETYPE_BOOLEAN
            || !(($policy['fields'][$ident]['access'] ?? 0) & 2)) {
            return [];
        }
        if ($lock && empty($entry['approved'])) {
            return ['ConfirmLockActions' => 'Enable lock and unlock actions'];
        }
        if (!$lock && empty($entry['tokens'])) {
            return [
                'ConfirmChildLockInverted' => 'Keep true = UNLOCK',
                'ConfirmChildLockRegular'  => 'Keep true = LOCK'
            ];
        }
        return [];
    }

    private function AddCompatibilityDecisions(array &$form): void
    {
        $policy = $this->DevicePolicy();
        if (empty($policy['fields']['state']['lock']) && !isset($policy['original']['child_lock'], $policy['fields']['child_lock']['tokens'])) {
            return;
        }
        $lock = !empty($policy['fields']['state']['lock']);
        $entry = $policy['original'][$lock ? 'state' : 'child_lock'] ?? [];
        $choices = $this->CompatibilityChoices($policy);
        if ($choices) {
            $message = $lock
                ? 'Check existing scripts and events first. After activation, false can unlock this door. Confirmation sends no command.'
                : 'Check the previous meaning of true in your scripts. The stored value remains unchanged until the next report.';
        } elseif ($lock && !empty($policy['fields']['state']['verified']) && ($entry['id'] ?? false)
            && ($entry['tokens'][0] ?? null) === 'LOCK' && ($entry['tokens'][1] ?? null) === 'UNLOCK'
            && (!$entry['existing'] || !empty($entry['approved']))) {
            $message = 'Lock actions enabled. True locks and false unlocks.';
        } elseif (!$lock && !empty($entry['tokens'])) {
            $message = $entry['tokens'][0] === 'UNLOCK' ? 'Child lock active when false (true = UNLOCK).' : 'Child lock active when true (true = LOCK).';
        } else {
            $message = 'Boolean actions unavailable. Check the device address and refresh the device information.';
        }
        $items = [['type' => 'Label', 'caption' => $this->Translate($message)]];
        foreach ($choices as $action => $label) {
            $items[] = [
                'type'  => 'PopupButton', 'caption' => $this->Translate($label),
                'popup' => ['closeCaption' => $this->Translate('Cancel'), 'items' => [
                    ['type' => 'Label', 'caption' => $policy['model'] . ' · ' . $policy['scope']['ieee']],
                    ['type' => 'Label', 'caption' => $this->Translate($message)],
                    ['type'       => 'Button', 'caption' => $this->Translate($label),
                        'onClick' => "IPS_RequestAction(\$id, '$action', '" . $policy['revision'] . "');"]
                ]]
            ];
        }
        array_unshift($form['actions'], [
            'type'    => 'ExpansionPanel', 'name' => 'CompatibilityDecisions', 'expanded' => !empty($choices),
            'caption' => $this->Translate($lock ? 'Lock actions' : 'Child lock mapping'), 'items' => $items
        ]);
    }

    private function ConfirmCompatibilityDecision(string $action, mixed $revision): void
    {
        $this->WithCompatibilityLock(function () use ($action, $revision): void
        {
            $policy = $this->DevicePolicy();
            if (!isset($this->CompatibilityChoices($policy)[$action]) || $revision !== $policy['revision']) {
                $this->SendDebug(__FUNCTION__, 'Device or variable changed. Review the current settings.', 0);
                return;
            }
            $target = $this->ConfiguredMQTTRecipient($this->ReadPropertyString(self::MQTT_TOPIC), $this->ReadMQTTRoutes());
            if (!$target || ($target['id'] !== '' && $target['id'] !== $policy['scope']['ieee'])) {
                return;
            }
            // Vollständigen Datensatz lesen. DevicePolicy kann ersetzte Variablen ausblenden.
            $record = $this->ReadCompatibilityRecord();
            if ($action === 'ConfirmLockActions') {
                $record['original']['state']['approved'] = true;
            } else {
                $record['original']['child_lock']['tokens'] = $action === 'ConfirmChildLockInverted'
                    ? ['UNLOCK', 'LOCK'] : ['LOCK', 'UNLOCK'];
            }
            unset($record['revision']);
            $this->StoreCompatibilityRecord($record);
        });
        $this->ReloadForm();
    }
}
