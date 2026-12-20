<?php

declare(strict_types=1);

/** Kurzlebige Zustände für neu angelegte oder neu zugeordnete Geräte derselben Installation. */
trait BridgeAvailabilityHelper
{
    private const AVAILABILITY_LIMIT = 512;
    private const AVAILABILITY_CACHE = 'DeviceAvailability';

    /** Ein leerer Rückgabewert steht für einen unbekannten Zustand. */
    public function GetCachedAvailability(int $GatewayID, string $BaseTopic, string $Topic, string $IEEE): string
    {
        if ($GatewayID <= 0 || $IEEE === '' || $Topic === '' || !$this->HasActiveParent()
            || !$this->lock(self::AVAILABILITY_CACHE)) {
            return '';
        }
        try {
            $source = $this->NetworkSource();
            if ($source['base_topic'] !== trim($BaseTopic, '/') || $source['connection'] !== $GatewayID) {
                return '';
            }
            $cache = $this->ReadAvailabilityCache($source);
            $key = hash('sha256', $Topic);
            $entry = $cache['states'][$key] ?? null;
            if ($entry === null || ($cache['devices'][$key] ?? null) !== strtolower($IEEE)
                || ($entry[1] !== 0 && $entry[1] <= time())) {
                return '';
            }
            return $entry[0];
        } finally {
            $this->unlock(self::AVAILABILITY_CACHE);
        }
    }

    private function ReadAvailabilityCache(array $source): array
    {
        $scope = [$source['connection'], $source['base_topic']];
        $cache = json_decode($this->GetBuffer(self::AVAILABILITY_CACHE), true);
        if (($cache['scope'] ?? null) === $scope) {
            return $cache;
        }
        return ['scope' => $scope, 'states' => []];
    }

    private function AvailabilityDevices(array $devices): array
    {
        $index = [];
        $owners = [];
        foreach ($devices as $device) {
            $topic = $device['friendly_name'] ?? '';
            $ieee = $device['ieee_address'] ?? '';
            if (!is_string($topic) || $topic === '' || !is_string($ieee) || $ieee === '' || strlen($ieee) > 32) {
                continue;
            }
            $key = hash('sha256', $topic);
            $ieee = strtolower($ieee);
            // Auch jenseits der Speichergrenze können noch widersprüchliche Zuordnungen folgen.
            if (isset($owners[$ieee])) {
                $index[$owners[$ieee]] = '';
            }
            if (isset($index[$key]) || count($index) < self::AVAILABILITY_LIMIT) {
                $index[$key] = isset($index[$key]) || isset($owners[$ieee]) ? '' : $ieee;
                $owners[$ieee] = $key;
            }
        }
        return $index;
    }

    private function RefreshAvailabilityDevices(array $devices): void
    {
        if (!$this->lock(self::AVAILABILITY_CACHE)) {
            return;
        }
        try {
            $cache = $this->ReadAvailabilityCache($this->NetworkSource());
            $index = $this->AvailabilityDevices($devices);
            foreach ($cache['states'] as $key => $entry) {
                if (empty($index[$key]) || (isset($cache['devices']) && ($cache['devices'][$key] ?? '') !== $index[$key])) {
                    unset($cache['states'][$key]);
                }
            }
            $cache['devices'] = $index;
            $this->SetBuffer(self::AVAILABILITY_CACHE, json_encode($cache, JSON_THROW_ON_ERROR));
        } finally {
            $this->unlock(self::AVAILABILITY_CACHE);
        }
    }

    private function ClearAvailabilityCache(): void
    {
        if ($this->lock(self::AVAILABILITY_CACHE)) {
            try {
                $this->SetBuffer(self::AVAILABILITY_CACHE, '');
            } finally {
                $this->unlock(self::AVAILABILITY_CACHE);
            }
        }
    }

    private function RememberAvailability(string $topic, array $frame): void
    {
        if ($topic === '' || !$this->lock(self::AVAILABILITY_CACHE)) {
            return;
        }
        try {
            $source = $this->NetworkSource();
            if (!$this->HasActiveParent() || $this->ReadCommandSession($source['connection'], $source['base_topic'])['state'] === 'offline') {
                return;
            }
            $cache = $this->ReadAvailabilityCache($source);
            if (!isset($cache['devices']) && $this->ReadCurrentNetworkSource(self::ATTRIBUTE_NETWORK_SOURCE, $source) !== null) {
                $cache['devices'] = $this->AvailabilityDevices($this->ReadAttributeArray(self::ATTRIBUTE_NETWORK_DEVICES));
            }
            $key = hash('sha256', $topic);
            unset($cache['states'][$key]);
            $raw = strlen($frame['Payload']) <= 2048 ? self::DecodePayload($frame['Payload']) : '';
            $state = json_decode($raw, true)['state'] ?? $raw;
            $ttl = $frame['Properties']['MessageExpiryInterval'] ?? null;
            if (in_array($state, ['online', 'offline'], true) && ($ttl === null || (is_int($ttl) && $ttl > 0))
                && (!isset($cache['devices']) || !empty($cache['devices'][$key]))) {
                $cache['states'][$key] = [$state, $ttl === null ? 0 : time() + $ttl];
                if (count($cache['states']) > self::AVAILABILITY_LIMIT) {
                    array_shift($cache['states']);
                }
            }
            $this->SetBuffer(self::AVAILABILITY_CACHE, json_encode($cache, JSON_THROW_ON_ERROR));
        } finally {
            $this->unlock(self::AVAILABILITY_CACHE);
        }
    }
}
