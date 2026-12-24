<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Schreibbare Zugangsdaten sind ein einziger Auftrag. Keine Zwischenspeicherung in Variablen oder Buffern. */
trait UserCodes
{
    /** Vor einer Transaktionsprobe und direkt vor der Übergabe an den MQTT-Client prüfen. */
    protected function ValidUserCodeCommand(array $payload, string $topic = '', ?string $revision = null, bool $remove = false): bool
    {
        $name = trim($this->ReadPropertyString(self::MQTT_TOPIC), '/');
        if ($name === '' || self::IsAmbiguousFriendlyName($name) || ($topic !== '' && !\in_array(trim($topic, '/'), [$name . '/set', $name . '/request/set'], true))) {
            return false;
        }
        $key = array_key_first($payload);
        $value = $payload[$key] ?? null;
        if (count($payload) !== 1 || !\in_array($key, ['pin_code', 'rfid_code'], true)
            || !\is_array($value) || !\is_int($value['user'] ?? null)) {
            return false;
        }
        $code = $value[$key] ?? null;
        $definition = $this->UserCodeDefinitions()[$key] ?? null;
        if (!$definition) {
            // Ältere PIN-Exposes verwenden einen numerischen Code und zusätzliche Benutzerfelder.
            $field = $this->DevicePolicy()['fields'][$key] ?? [];
            return !$remove && $revision === null && $key === 'pin_code' && \is_int($code)
                && ($field['children'][$key]['type'] ?? '') === 'numeric';
        }
        if (count($value) !== 2 || !\is_string($code) || $value['user'] < $definition['min'] || $value['user'] > $definition['max']
            || ($revision !== null && $revision !== $definition['revision'])) {
            return false;
        }
        if ($remove) {
            return $revision !== null && $code === '';
        }
        return preg_match($key === 'pin_code' ? '/^(?:[0-9]{4}|[0-9]{6})$/D' : '/^(?:[0-9a-fA-F]{2}){1,32}$/D', $code) === 1;
    }
    /** Nur das eindeutige SET-Format mit numerischem Platz und Textcode anbieten. */
    private function UserCodeDefinitions(): array
    {
        $policy = $this->DevicePolicy();
        if (empty($policy['fields']['state']['verified']) || empty($policy['scope']['ieee']) || empty($policy['revision'])) {
            return [];
        }
        $definitions = [];
        $seen = [];
        foreach ($this->ReadAttributeArray(self::ATTRIBUTE_EXPOSES) as $expose) {
            $key = $expose['property'] ?? '';
            if (!\in_array($key, ['pin_code', 'rfid_code'], true)) {
                continue;
            }
            $field = $policy['fields'][$key] ?? [];
            $children = $field['children'] ?? [];
            if (isset($seen[$key])) {
                unset($definitions[$key]);
                continue;
            }
            $seen[$key] = true;
            if (($field['access'] ?? 0) !== 2 || ($field['endpoint'] ?? '') !== '' || !\is_array($expose['features'] ?? null)
                || count($children) !== 2 || ($children['user']['type'] ?? '') !== 'numeric'
                || ($children[$key]['type'] ?? '') !== 'text' || $children['user']['access'] !== 2 || $children[$key]['access'] !== 2) {
                continue;
            }
            $parts = array_column($expose['features'], null, 'property');
            $slot = $parts['user'] ?? [];
            if (count($expose['features']) !== 2 || !isset($parts[$key]) || !empty($slot['endpoint']) || !empty($parts[$key]['endpoint'])) {
                continue;
            }
            $min = $slot['value_min'] ?? null;
            $max = $slot['value_max'] ?? null;
            if (!\is_int($min) || !\is_int($max) || $min < 0 || $min > $max || ($slot['value_step'] ?? 1) !== 1) {
                continue;
            }
            $definitions[$key] = [
                'min'      => $min, 'max' => $max, 'ieee' => $policy['scope']['ieee'],
                'revision' => hash('sha256', json_encode([$policy['revision'], $this->CompatibilityScope(), $key, $min, $max], JSON_THROW_ON_ERROR))
            ];
        }
        return $definitions;
    }

    private function AddUserCodeControls(array &$form): void
    {
        $items = [];
        foreach ($this->UserCodeDefinitions() as $key => $definition) {
            $prefix = $key === 'pin_code' ? 'PIN' : 'RFID';
            $slot = \sprintf($this->Translate('User slot (%d–%d)'), $definition['min'], $definition['max']);
            $hint = $prefix === 'PIN' ? 'PIN (4 or 6 digits)' : 'RFID (1–32 bytes in hexadecimal)';
            $args = "'key' => '$key', 'revision' => '" . $definition['revision'] . "', 'user' => \$" . $prefix . 'Slot';
            $items[] = [
                'type' => 'ExpansionPanel', 'caption' => $prefix . ' · ' . $definition['ieee'], 'items' => [
                    ['type' => 'ValidationTextBox', 'name' => $prefix . 'Slot', 'caption' => $slot],
                    ['type' => 'PasswordTextBox', 'name' => $prefix . 'Value', 'caption' => $this->Translate($hint)],
                    ['type'       => 'Button', 'caption' => $this->Translate('Save or replace code'),
                        'onClick' => "IPS_RequestAction(\$id, 'SetUserCode', json_encode([$args, 'code' => \${$prefix}Value]));"],
                    ['type'     => 'PopupButton', 'caption' => $this->Translate('Delete user…'),
                        'popup' => ['closeCaption' => $this->Translate('Cancel'), 'items' => [
                            ['type' => 'Label', 'caption' => $prefix . ' · ' . $definition['ieee']],
                            ['type' => 'Label', 'caption' => $this->Translate('Deleting this user revokes access. Enter the same slot again to confirm.')],
                            ['type' => 'ValidationTextBox', 'name' => $prefix . 'Confirm', 'caption' => $slot],
                            ['type'       => 'Button', 'caption' => $this->Translate('Delete user permanently'),
                                'onClick' => "IPS_RequestAction(\$id, 'DeleteUserCode', json_encode([$args, 'confirm' => \${$prefix}Confirm]));"]
                        ]]],
                    ['type' => 'Label', 'name' => $prefix . 'Result', 'caption' => '']
                ]
            ];
        }
        if ($items) {
            array_unshift($form['actions'], [
                'type' => 'ExpansionPanel', 'name' => 'UserCodes', 'caption' => $this->Translate('Access codes'), 'items' => $items
            ]);
        }
    }

    private function HandleUserCodeForm(string $action, mixed $value): void
    {
        $input = \is_string($value) ? json_decode($value, true) : null;
        $key = $input['key'] ?? null;
        if (!\in_array($key, ['pin_code', 'rfid_code'], true)) {
            return;
        }
        $prefix = $key === 'pin_code' ? 'PIN' : 'RFID';
        $this->UpdateFormField($prefix . 'Value', 'value', '');
        $this->UpdateFormField($prefix . 'Confirm', 'value', '');
        $slot = $input['user'] ?? null;
        $revision = $input['revision'] ?? null;
        $remove = $action === 'DeleteUserCode';
        $valid = \is_string($slot) && preg_match('/^(?:0|[1-9][0-9]*)$/D', $slot) && (string) (int) $slot === $slot;
        if (!\is_string($revision) || ($this->UserCodeDefinitions()[$key]['revision'] ?? null) !== $revision) {
            $message = 'Device definition changed. Reopen the form.';
        } elseif (!$valid || ($remove && (($input['confirm'] ?? null) !== $slot || array_key_exists('code', $input)))) {
            $message = 'Check the slot and repeat it for deletion.';
        } else {
            $payload = [$key => ['user' => (int) $slot, $key => $remove ? '' : ($input['code'] ?? null)]];
            if (!$this->ValidUserCodeCommand($payload, '', $revision, $remove)) {
                $message = 'Check the user slot and code format.';
            } elseif ($this->SendUserCodeCommand($payload, $revision, $remove)) {
                $this->UpdateFormField($prefix . 'Slot', 'value', '');
                $message = 'Command sent. Check the result at the lock.';
            } else {
                $message = 'Sending failed. Check the device and connection.';
            }
        }
        $this->UpdateFormField($prefix . 'Result', 'caption', $this->Translate($message));
    }
}
