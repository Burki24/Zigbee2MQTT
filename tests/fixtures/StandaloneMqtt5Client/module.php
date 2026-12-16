<?php

declare(strict_types=1);

require_once __DIR__ . '/../DiscoveryMqtt5Client/module.php';

class StandaloneMqtt5Client extends DiscoveryMqtt5Client
{
    public array $observers = [];
    public array $observations = [];
    public bool $acceptObservers = true;
    public ?array $snapshot = null;
    public int $legacyReads = 0;

    public function GetZigbeeBridgeTopics(): array
    {
        ++$this->legacyReads;
        return parent::GetZigbeeBridgeTopics();
    }

    public function GetTopicObserverSnapshot(string $Observer): array
    {
        if ($this->snapshot === null || !isset($this->observers[$Observer])) {
            throw new RuntimeException('Snapshot unavailable');
        }
        return $this->snapshot;
    }

    public function RegisterTopicObserver(string $Observer, string $Filter): bool
    {
        if (!$this->acceptObservers) {
            return false;
        }
        $this->observers[$Observer] = $Filter;
        return true;
    }

    public function GetObservedMessages(string $Observer): array
    {
        return isset($this->observers[$Observer]) ? $this->observations : [];
    }

    public function UnregisterTopicObserver(string $Observer): bool
    {
        unset($this->observers[$Observer]);
        return true;
    }
}
