<?php

declare(strict_types=1);

trait BridgeWatchdogHelper
{
    private const WATCHDOG = 'BridgeWatchdog';
    private const WATCHDOG_TICK = 5000;
    private const WATCHDOG_TIMEOUT = 10;
    private const WATCHDOG_LOG_LENGTH = 50;
    private const TILE_VISUALIZATION_MODULE = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';
    private const WATCHDOG_WAITING = 0;
    private const WATCHDOG_ONLINE = 1;
    private const WATCHDOG_MQTT_DOWN = 2;
    private const WATCHDOG_Z2M_OFFLINE = 3;
    private const WATCHDOG_NO_RESPONSE = 4;
    private const WATCHDOG_UNHEALTHY = 5;
    private const WATCHDOG_DISABLED = 6;
    private const WATCHDOG_STATUS_LABELS = [
        self::WATCHDOG_WAITING     => 'Waiting for Zigbee2MQTT',
        self::WATCHDOG_ONLINE      => 'Online',
        self::WATCHDOG_MQTT_DOWN   => 'MQTT connection disconnected',
        self::WATCHDOG_Z2M_OFFLINE => 'Zigbee2MQTT reports offline',
        self::WATCHDOG_NO_RESPONSE => 'No valid health check response',
        self::WATCHDOG_UNHEALTHY   => 'Zigbee2MQTT reports a problem',
        self::WATCHDOG_DISABLED    => 'Watchdog disabled'
    ];

    protected function getTime(): int
    {
        return time();
    }

    private function RegisterWatchdog(): void
    {
        $this->RegisterPropertyBoolean('WatchdogEnabled', false);
        $this->RegisterPropertyInteger('WatchdogInterval', 30);
        $this->RegisterPropertyInteger('WatchdogDelay', 30);
        $this->RegisterPropertyInteger('WatchdogVisualization', 0);
        $this->RegisterAttributeArray(self::WATCHDOG, []);
        $this->RegisterTimer(self::WATCHDOG, 0, 'IPS_RequestAction($_IPS["TARGET"], "CheckWatchdog", true);');
    }

    private function ApplyWatchdogSettings(): void
    {
        if (!$this->lock(self::WATCHDOG)) {
            return;
        }
        try {
            if (!$this->ReadPropertyBoolean('WatchdogEnabled')) {
                $this->SetTimerInterval(self::WATCHDOG, 0);
                if ($this->ReadAttributeArray(self::WATCHDOG) !== []) {
                    $this->WriteAttributeArray(self::WATCHDOG, []);
                }
                if (@IPS_GetObjectIDByIdent('watchdog_status', $this->InstanceID) !== false) {
                    $this->SetWatchdogStatus(self::WATCHDOG_DISABLED);
                }
                return;
            }

            $options = [];
            foreach (self::WATCHDOG_STATUS_LABELS as $value => $label) {
                $options[] = $this->BuildBridgeEnumerationOption($value, $label);
            }
            $this->RegisterVariableInteger('watchdog_status', $this->Translate('Watchdog status'), $this->BuildBridgeEnumerationPresentation($options));
            $this->RegisterVariableBoolean('watchdog_alarm', $this->Translate('Watchdog alarm'));
            $this->RegisterVariableInteger('watchdog_last_contact', $this->Translate('Last confirmed contact'), '~UnixTimestamp');
            $this->RegisterVariableString('watchdog_log', $this->Translate('Watchdog log'));
            $state = $this->ReadAttributeArray(self::WATCHDOG);
            $this->SynchronizeWatchdogScope($state);
            $this->SetTimerInterval(self::WATCHDOG, $state['scope'][1] !== '' ? self::WATCHDOG_TICK : 0);
        } finally {
            $this->unlock(self::WATCHDOG);
        }
    }

    private function GetWatchdogScope(): array
    {
        return [(int) IPS_GetInstance($this->InstanceID)['ConnectionID'], $this->ReadPropertyString(self::MQTT_BASE_TOPIC)];
    }

    private function SynchronizeWatchdogScope(array &$state): void
    {
        $scope = $this->GetWatchdogScope();
        if (($state['scope'] ?? null) === $scope) {
            return;
        }
        $state = ['scope' => $scope];
        $this->WriteAttributeArray(self::WATCHDOG, $state);
        $this->SetValue('watchdog_last_contact', 0);
        $this->SetWatchdogStatus(self::WATCHDOG_WAITING);
    }

    private function CheckWatchdog(): void
    {
        if (!$this->ReadPropertyBoolean('WatchdogEnabled') || !$this->lock(self::WATCHDOG)) {
            return;
        }

        $transaction = null;
        $notification = null;
        try {
            $previous = $this->ReadAttributeArray(self::WATCHDOG);
            $state = $previous;
            $this->SynchronizeWatchdogScope($state);
            $now = $this->getTime();
            if ($state['scope'][1] === '') {
                return;
            }
            if (!$this->HasActiveParent()) {
                unset($state['transaction'], $state['deadline'], $state['nextProbe'], $state['reportedState']);
                $notification = $this->ReportWatchdogFailure($state, self::WATCHDOG_MQTT_DOWN, $now);
            } else {
                $session = $this->TransactionScope();
                if (($state['session'] ?? null) !== $session) {
                    unset($state['transaction'], $state['deadline'], $state['nextProbe']);
                    $state['session'] = $session;
                }
                if (($state['deadline'] ?? PHP_INT_MAX) <= $now) {
                    unset($state['transaction'], $state['deadline']);
                    $reason = ($state['reportedState'] ?? '') === 'offline' ? self::WATCHDOG_Z2M_OFFLINE : self::WATCHDOG_NO_RESPONSE;
                    $notification = $this->ReportWatchdogFailure($state, $reason, $now);
                } elseif (isset($state['failure'])) {
                    $notification = $this->ReportWatchdogFailure($state, $state['failure'], $now);
                }
                if (!isset($state['transaction']) && ($state['nextProbe'] ?? 0) <= $now) {
                    $transaction = 'symcon-watchdog-' . bin2hex(random_bytes(12));
                    $state['transaction'] = $transaction;
                    $state['deadline'] = $now + self::WATCHDOG_TIMEOUT;
                    $state['nextProbe'] = $now + max(10, min(300, $this->ReadPropertyInteger('WatchdogInterval')));
                }
            }
            if ($state !== $previous) {
                $this->WriteAttributeArray(self::WATCHDOG, $state);
            }
        } finally {
            $this->unlock(self::WATCHDOG);
        }

        $this->NotifyWatchdog($notification);
        if ($transaction !== null && $state['scope'] === $this->GetWatchdogScope()
            && $state['session'] === $this->TransactionScope() && $this->ReadPropertyBoolean('WatchdogEnabled')) {
            $this->SendBridgeCommand('/bridge/request/health_check', ['transaction' => $transaction]);
        }
    }

    private function ObserveWatchdogBridgeState(string $reported): void
    {
        if (!$this->ReadPropertyBoolean('WatchdogEnabled') || !$this->lock(self::WATCHDOG)) {
            return;
        }
        $notification = null;
        try {
            $state = $this->ReadAttributeArray(self::WATCHDOG);
            if (($state['scope'] ?? null) !== $this->GetWatchdogScope() || !$this->HasActiveParent()
                || ($state['reportedState'] ?? null) === $reported) {
                return;
            }
            $state['reportedState'] = $reported;
            unset($state['transaction'], $state['deadline'], $state['nextProbe']);
            if ($reported === 'offline') {
                $notification = $this->ReportWatchdogFailure($state, self::WATCHDOG_Z2M_OFFLINE, $this->getTime());
            }
            $this->WriteAttributeArray(self::WATCHDOG, $state);
        } finally {
            $this->unlock(self::WATCHDOG);
        }
        $this->NotifyWatchdog($notification);
    }

    private function ReceiveWatchdogHealthResponse(array $payload): void
    {
        $transaction = $payload['transaction'] ?? null;
        $healthy = $payload['data']['healthy'] ?? null;
        if (!\is_string($transaction) || !str_starts_with($transaction, 'symcon-watchdog-')
            || ($payload['status'] ?? '') !== 'ok' || !\is_bool($healthy)
            || !$this->ReadPropertyBoolean('WatchdogEnabled') || !$this->lock(self::WATCHDOG)) {
            return;
        }
        $notification = null;
        try {
            $state = $this->ReadAttributeArray(self::WATCHDOG);
            $now = $this->getTime();
            if (($state['scope'] ?? null) !== $this->GetWatchdogScope() || !$this->HasActiveParent()
                || ($state['session'] ?? null) !== $this->TransactionScope()
                || ($state['transaction'] ?? null) !== $transaction || $now >= $state['deadline']) {
                return;
            }
            unset($state['transaction'], $state['deadline']);
            $state['reportedState'] = 'online';
            $this->SetValue('watchdog_last_contact', $now);
            if ($healthy) {
                if (isset($state['outageSince'])) {
                    $notification = sprintf($this->Translate('Zigbee2MQTT is back online after %d s.'), max(0, $now - $state['outageSince']));
                    $this->AppendWatchdogLog($now, $notification);
                }
                unset($state['outageSince'], $state['pendingSince'], $state['failure']);
                $this->SetWatchdogStatus(self::WATCHDOG_ONLINE);
            } else {
                $notification = $this->ReportWatchdogFailure($state, self::WATCHDOG_UNHEALTHY, $now);
            }
            $this->WriteAttributeArray(self::WATCHDOG, $state);
        } finally {
            $this->unlock(self::WATCHDOG);
        }
        $this->NotifyWatchdog($notification);
    }

    private function ReportWatchdogFailure(array &$state, int $reason, int $now): ?string
    {
        $state['failure'] = $reason;
        $state['pendingSince'] ??= $now;
        $newOutage = !isset($state['outageSince']);
        if ($newOutage && $now - $state['pendingSince'] < max(0, min(900, $this->ReadPropertyInteger('WatchdogDelay')))) {
            return null;
        }
        $state['outageSince'] ??= $state['pendingSince'];
        $message = $this->Translate(self::WATCHDOG_STATUS_LABELS[$reason]);
        if ($this->GetValue('watchdog_status') !== $reason) {
            $this->AppendWatchdogLog($now, $message);
        }
        $this->SetWatchdogStatus($reason);
        return $newOutage ? $message : null;
    }

    private function NotifyWatchdog(?string $message): void
    {
        if ($message === null || !$this->ReadPropertyBoolean('WatchdogEnabled')) {
            return;
        }
        $visualization = $this->ReadPropertyInteger('WatchdogVisualization');
        if ($visualization <= 0) {
            return;
        }
        try {
            if (!\function_exists('VISU_PostNotificationEx') || !IPS_InstanceExists($visualization)
                || IPS_GetInstance($visualization)['ModuleInfo']['ModuleID'] !== self::TILE_VISUALIZATION_MODULE) {
                $this->LogMessage($this->Translate('The selected tile visualization for Watchdog push notifications is unavailable.'), KL_WARNING);
                return;
            }
            $text = sprintf('%s · %s (%s)', $message, IPS_GetName($this->InstanceID), $this->ReadPropertyString(self::MQTT_BASE_TOPIC));
            preg_match('/^.{0,256}/su', $text, $matches);
            if (\VISU_PostNotificationEx($visualization, $this->Translate('Zigbee2MQTT Watchdog'), $matches[0] ?? $message, 'Warning', 'bell', 0) !== false) {
                return;
            }
        } catch (\Throwable $error) {
            $this->SendDebug(__FUNCTION__, $error->getMessage(), 0);
        }
        $this->LogMessage($this->Translate('The Watchdog push notification could not be sent.'), KL_WARNING);
    }

    private function SetWatchdogStatus(int $status): void
    {
        $alarm = $status >= self::WATCHDOG_MQTT_DOWN && $status <= self::WATCHDOG_UNHEALTHY;
        if ($this->GetValue('watchdog_status') !== $status) {
            $this->SetValue('watchdog_status', $status);
        }
        if ($this->GetValue('watchdog_alarm') !== $alarm) {
            $this->SetValue('watchdog_alarm', $alarm);
        }
    }

    private function AppendWatchdogLog(int $now, string $message): void
    {
        $entries = explode("\n", $this->GetValue('watchdog_log'));
        $entries[] = $this->FormatDiagnosticTimestamp($now) . ' · ' . $message;
        $this->SetValue('watchdog_log', ltrim(implode("\n", \array_slice($entries, -self::WATCHDOG_LOG_LENGTH)), "\n"));
    }
}
