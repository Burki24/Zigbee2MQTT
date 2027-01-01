<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

trait CompositeCommands
{
    /** Auch nach einer MQTT-Probe die aktuelle Definition und den Empfänger erneut prüfen. */
    protected function ValidCompositeCommand(array $payload, string $topic = '', ?string $revision = null, bool $remove = false): bool
    {
        $key = array_key_first($payload);
        if (count($payload) !== 1 || !\is_string($key) || !CompositeCommand::Handles($key)) {
            return false;
        }
        $name = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
        if ($name === '' || self::IsAmbiguousFriendlyName($name)
            || ($topic !== '' && !\in_array(trim($topic, '/'), [$name . '/set', $name . '/request/set'], true))) {
            return false;
        }
        $policy = $this->DevicePolicy();
        $field = $policy['fields'][$key] ?? null;
        if ($key === 'arm_mode' && ($field['type'] ?? '') === 'enum') {
            return DeviceCompatibility::RejectReason($policy, 'set', $payload) === null;
        }
        if ($key === 'arm_mode' && !$field) {
            // Ältere Tastenfelder unterstützen den Auftrag ohne eigenes Expose.
            return !$remove && !$revision && !DeviceCompatibility::ProtectedIdent($policy, $key)
                && CompositeCommand::Valid($key, $payload[$key], false)
                && !isset($payload[$key]['seconds']) && !isset($payload[$key]['audible_notif']);
        }
        if ($key === CompositeCommand::ENROLL || $key === CompositeCommand::DELETE) {
            // Ältere Kompatibilitätsdaten enthalten die Grenzen und Endpunkte der Teilfelder noch nicht.
            if (!$field || DeviceCompatibility::RejectReason($policy, 'set', $payload) !== null) {
                return false;
            }
            $policy['fields'] = DeviceCompatibility::Features($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES)) ?? [];
            $role = $policy['fields'][$key]['children']['administrator'] ?? null;
            if ($role !== null && ($role['type'] !== 'binary' || $role['tokens'] !== [true, false])) {
                return false;
            }
        }
        $definition = $this->AccessCommandDefinition($policy, $key);
        if (!$definition || ($revision !== null && $revision !== $definition['revision'])
            || !CompositeCommand::Valid($key, $payload[$key], $remove && $revision !== null)) {
            return false;
        }
        return DeviceCompatibility::RejectReason($policy, 'set', $payload) === null;
    }

    private function AccessCommandDefinition(array $policy, string $key): ?array
    {
        $field = $policy['fields'][$key] ?? [];
        if (empty($policy['scope']['ieee']) || empty($policy['revision']) || ($field['endpoint'] ?? '') !== ''
            || ($field['type'] ?? '') !== 'composite' || !(($field['access'] ?? 0) & 2)) {
            return null;
        }
        $children = $field['children'] ?? null;
        if (!\is_array($children) || array_column($children, 'endpoint')) {
            return null;
        }
        $required = match ($key) {
            CompositeCommand::ENROLL          => ['type', 'member_id'],
            CompositeCommand::DELETE          => ['type', 'member_id', 'credential_id'],
            CompositeCommand::CLEAR_ALL       => [],
            CompositeCommand::CLEAR           => ['userid'],
            'arm_mode'                        => ['mode'],
            'unlock_door_with_timeout'        => ['timeout', 'pin_code'],
            'card_code', 'ephemeral_pin_code' => ['start_time', 'end_time', 'userid', 'valid_times', $key === 'card_code' ? 'card_number' : 'pincode'],
            default                           => null
        };
        if ($required === null || (!$required && $children)) {
            return null;
        }
        foreach ($required as $name) {
            $type = match ($name) {
                'mode', 'type'                       => 'enum',
                'pin_code', 'pincode', 'card_number' => 'text',
                default                              => 'numeric'
            };
            if (($children[$name]['type'] ?? '') !== $type || !($children[$name]['access'] & 2)) {
                return null;
            }
        }
        $slot = $children['userid']['range'] ?? [];
        $card = $key === 'card_code';
        $min = max($card ? 501 : 1, (int) ($slot['value_min'] ?? 0));
        $max = min($card ? 520 : 20, (int) ($slot['value_max'] ?? 520));
        if ($min > $max) {
            return null;
        }
        return [
            'min'      => $min,
            'max'      => $max,
            'ieee'     => $policy['scope']['ieee'],
            'timezone' => ($children['timezone']['type'] ?? '') === 'numeric' && ($children['timezone']['access'] & 2),
            'revision' => hash('sha256', json_encode([$policy['revision'], $this->CompatibilityScope(), $key], JSON_THROW_ON_ERROR))
        ];
    }

    private function AddAccessCommands(array &$form): void
    {
        $policy = $this->DevicePolicy();
        $items = [];
        foreach (['ephemeral_pin_code' => 'Temporary PIN', 'card_code' => 'Access card',
            CompositeCommand::CLEAR    => 'Delete temporary PIN', CompositeCommand::CLEAR_ALL => 'Delete all temporary PINs'] as $key => $title) {
            $definition = $this->AccessCommandDefinition($policy, $key);
            if (!$definition) {
                continue;
            }
            $prefix = 'Access_' . $key;
            $args = "'key' => '$key', 'revision' => '" . $definition['revision'] . "'";
            $fields = [['type' => 'Label', 'caption' => $definition['ieee']]];
            $clear = $key === CompositeCommand::CLEAR || $key === CompositeCommand::CLEAR_ALL;
            $all = $key === CompositeCommand::CLEAR_ALL;
            $card = $key === 'card_code';
            if ($all) {
                $args .= ", 'slot' => 'ALL'";
            } else {
                $caption = $this->Translate($card ? 'Card slot (%d–%d)' : 'PIN slot (%d–%d)');
                $fields[] = ['type' => 'ValidationTextBox', 'name' => $prefix . 'Slot', 'caption' => \sprintf($caption, $definition['min'], $definition['max'])];
                $args .= ", 'slot' => \${$prefix}Slot";
            }
            if ($clear) {
                $fields[] = ['type' => 'ValidationTextBox', 'name' => $prefix . 'Confirm',
                    'caption'       => $this->Translate($all ? 'Type ALL to delete all temporary PINs' : 'Repeat PIN slot to delete')];
                $args .= ", 'confirm' => \${$prefix}Confirm";
                $action = 'ClearTemporaryAccess';
            } else {
                $inputs = ['start_time' => 'Start (Unix seconds)', 'end_time' => 'End (Unix seconds)', 'valid_times' => 'Uses (0 = unlimited)'];
                if ($definition['timezone']) {
                    $inputs['timezone'] = 'UTC offset in hours (e.g. 1.25)';
                }
                foreach ($inputs as $name => $label) {
                    $fields[] = ['type' => 'ValidationTextBox', 'name' => $prefix . $name, 'caption' => $this->Translate($label)];
                    $args .= ", '$name' => \${$prefix}$name";
                }
                $fields[] = ['type' => 'PasswordTextBox', 'name' => $prefix . 'Code', 'caption' => $this->Translate($card ? 'Card number (8 hexadecimal digits)' : 'PIN (digits only)')];
                $args .= ", 'code' => \${$prefix}Code";
                $action = 'SetTemporaryAccess';
            }
            $fields[] = ['type' => 'Button', 'caption' => $this->Translate($clear ? $title : 'Save or replace code'),
                'onClick'       => "IPS_RequestAction(\$id, '$action', json_encode([$args]));"];
            $fields[] = ['type' => 'Label', 'name' => $prefix . 'Result', 'caption' => ''];
            $items[] = ['type' => 'ExpansionPanel', 'caption' => $this->Translate($title), 'items' => $fields];
        }
        if ($items) {
            array_unshift($form['actions'], ['type' => 'ExpansionPanel', 'caption' => $this->Translate('Temporary access'), 'items' => $items]);
        }
    }

    private function HandleAccessCommand(string $action, mixed $value): void
    {
        $args = \is_string($value) ? json_decode($value, true) : null;
        $key = $args['key'] ?? null;
        if (!\in_array($key, [CompositeCommand::CLEAR, CompositeCommand::CLEAR_ALL, 'card_code', 'ephemeral_pin_code'], true)) {
            return;
        }
        $prefix = 'Access_' . $key;
        $remove = $key === CompositeCommand::CLEAR || $key === CompositeCommand::CLEAR_ALL;
        $this->UpdateFormField($prefix . ($remove ? 'Confirm' : 'Code'), 'value', '');
        $definition = $this->AccessCommandDefinition($this->DevicePolicy(), $key);
        if (!$definition || ($args['revision'] ?? null) !== $definition['revision']) {
            $this->UpdateFormField($prefix . 'Result', 'caption', $this->Translate('Device definition changed. Reopen the form.'));
            return;
        }
        $slot = $args['slot'] ?? null;
        $message = 'Check all fields and confirmation.';
        $number = static fn (mixed $v): ?int => \is_string($v) && (string) (int) $v === $v ? (int) $v : null;
        $data = ['userid' => $number($slot)];
        if (!$remove) {
            foreach (['start_time', 'end_time', 'valid_times'] as $name) {
                $data[$name] = $number($args[$name] ?? null);
            }
            $data[$key === 'card_code' ? 'card_number' : 'pincode'] = $args['code'] ?? null;
            if ($definition['timezone']) {
                $zone = \is_string($args['timezone'] ?? null) ? str_replace(',', '.', $args['timezone']) : null;
                $data['timezone'] = \is_string($zone) && is_numeric($zone) ? (float) $zone : null;
            }
        } elseif ($key === CompositeCommand::CLEAR_ALL) {
            $data = $slot === 'ALL' ? new \stdClass() : null;
        }
        $payload = [$key => $data];
        if ($remove === ($action === 'ClearTemporaryAccess') && (!$remove || ($args['confirm'] ?? null) === $slot)
            && $this->ValidCompositeCommand($payload, '', $definition['revision'], $remove)) {
            $message = $this->SendUserCodeCommand($payload, $definition['revision'], $remove)
                ? 'Command sent. Check the result at the lock.' : 'Sending failed. Check the device and connection.';
        }
        $this->UpdateFormField($prefix . 'Result', 'caption', $this->Translate($message));
    }
}
