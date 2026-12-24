<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Lokale Diagnose ohne MQTT-Anfragen und ohne Änderung von Instanzstatus oder Variablen. */
trait BridgeAssignmentWarning
{
    private const BRIDGE_CONFLICT = 'Warning: Multiple Bridges use MQTT gateway #%d and base topic "%s".';
    private const BRIDGE_RESOLUTION = 'New device and group states and switching commands are blocked. Check each Bridge. Assign only one Bridge per gateway and base topic.';

    protected function HandleBridgeAssignmentMessage(int $sender, int $message, array $data): void
    {
        if (($sender === 0 && $message === IPS_KERNELMESSAGE && ($data[0] ?? null) === KR_READY)
            || ($sender === $this->InstanceID && \in_array($message, [FM_CONNECT, FM_DISCONNECT], true))
            || \in_array($message, [FM_CHILDADDED, FM_CHILDREMOVED, IM_CHANGESETTINGS, OM_CHANGENAME], true)) {
            $this->RefreshBridgeAssignmentWarning();
        }
    }

    /** Nur Bridges und Instanzen mit bereits aufgerufenem Formular beobachten die Zuordnung. */
    protected function RefreshBridgeAssignmentWarning(?array &$form = null): void
    {
        $bridge = $this instanceof \Zigbee2MQTTBridge;
        if ((!$bridge && $form === null && $this->GetBuffer('BridgeAssignmentWatch') === '')
            || IPS_GetKernelRunlevel() !== KR_READY || !IPS_InstanceExists($this->InstanceID)) {
            return;
        }
        if (!$this->lock('BridgeAssignment')) {
            return;
        }
        try {
            $gateway = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            $base = $this->MQTTBaseTopic();
            $this->ObserveBridgeAssignments($gateway);
            $matches = $gateway > 0 ? $this->MatchingMQTTBridges($gateway, $base) : [];
            $caption = '';
            $signature = '';
            if (\count($matches) > 1) {
                sort($matches, SORT_NUMERIC);
                $caption = sprintf($this->Translate(self::BRIDGE_CONFLICT), $gateway, $base)
                    . "\n" . $this->MQTTAssignmentNames($matches) . "\n" . $this->Translate(self::BRIDGE_RESOLUTION);
                // Nur die Bridge mit der kleinsten ID meldet den Konflikt, auch nach einem Neustart.
                if ($this->InstanceID === $matches[0]) {
                    $signature = json_encode([$gateway, $base, $matches], JSON_THROW_ON_ERROR);
                }
            }
            if ($bridge && $this->ReadAttributeString('LoggedBridgeConflict') !== $signature) {
                if ($signature !== '') {
                    $this->LogMessage($this->Translate('Multiple Zigbee2MQTT Bridges share a gateway and base topic. Open the Bridge configuration to identify them.')
                        . ' ' . $this->Translate(self::BRIDGE_RESOLUTION), KL_WARNING);
                }
                $this->WriteAttributeString('LoggedBridgeConflict', $signature);
            }
            if ($form !== null) {
                foreach ($form['elements'] as &$element) {
                    if (($element['name'] ?? '') === 'BridgeAssignmentWarning') {
                        $element['caption'] = $caption;
                        $element['visible'] = $caption !== '';
                        break;
                    }
                }
            }
            if ($this->GetBuffer('BridgeAssignmentCaption') !== $caption) {
                ModuleUpdateGuard::Execute(function () use ($caption): void
                {
                    $this->UpdateFormField('BridgeAssignmentWarning', 'caption', $caption);
                    $this->UpdateFormField('BridgeAssignmentWarning', 'visible', $caption !== '');
                    $this->SetBuffer('BridgeAssignmentCaption', $caption);
                }, null);
            }
        } finally {
            $this->unlock('BridgeAssignment');
        }
    }

    /** Auch bisher getrennte Basistopics können nach einer Änderung kollidieren. */
    private function ObserveBridgeAssignments(int $gateway): void
    {
        $previous = json_decode($this->GetBuffer('BridgeAssignmentWatch'), true) ?? [];
        $watch = [];
        if ($gateway > 0) {
            $watch[$gateway] = [FM_CHILDADDED, FM_CHILDREMOVED];
            foreach (IPS_GetInstanceListByModuleID(self::GUID_MODULE_BRIDGE) as $id) {
                if (IPS_InstanceExists($id) && IPS_GetInstance($id)['ConnectionID'] === $gateway) {
                    $watch[$id] = [IM_CHANGESETTINGS, OM_CHANGENAME];
                }
            }
        }
        foreach (array_diff_key($previous, $watch) as $id => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($id, $message);
            }
        }
        foreach (array_diff_key($watch, $previous) as $id => $messages) {
            foreach ($messages as $message) {
                $this->RegisterMessage($id, $message);
            }
        }
        if ($previous !== $watch || $this->GetBuffer('BridgeAssignmentWatch') === '') {
            $this->SetBuffer('BridgeAssignmentWatch', json_encode($watch, JSON_THROW_ON_ERROR));
        }
    }
}
