<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Temporäre RAW-Dateien. Der flüchtige Index gilt nur für diese Instanz und diesen Kernellauf. */
trait NetworkMapTransfer
{
    private const EXPORT_CLEANUP = 'CleanupNetworkMapExports';
    private const EXPORT_REGISTRY = 'NetworkMapTransfers';
    private const EXPORT_MAX_ACTIVE = 4;
    private const EXPORT_TTL = 300;

    /** Liefert die Metadaten einer zeitlich begrenzten, unveränderlichen Kopie. */
    public function BeginNetworkMapExport(): array
    {
        return $this->WithNetworkMapTransfers(function (array &$active, string $directory): array
        {
            if (count($active) >= self::EXPORT_MAX_ACTIVE) {
                return ['status' => 'busy'];
            }
            $chunkSize = $this->NetworkMapChunkSize();
            if ($chunkSize < 1) {
                return ['status' => 'output_limit'];
            }

            $id = bin2hex(random_bytes(16));
            if (!$this->PublishNetworkMapFiles($directory, 'map-' . $id, false)) {
                return ['status' => 'io_error'];
            }
            $path = $directory . DIRECTORY_SEPARATOR . 'map-' . $id . '.json';
            $size = @filesize($path);
            $hash = @hash_file('sha256', $path);
            if (!$size || $hash === false) {
                @unlink($path);
                return ['status' => 'io_error'];
            }
            $active[$id] = [
                'size'       => $size,
                'chunk_size' => $chunkSize,
                'chunks'     => (int) ceil($size / $chunkSize),
                'sha256'     => $hash,
                'expires_at' => $this->getTime() + self::EXPORT_TTL
            ];
            return ['status' => 'ok', 'export_id' => $id, 'encoding' => 'base64'] + $active[$id];
        });
    }

    /** Nullbasierte Blöcke können unabhängig und wiederholt angefordert werden. */
    public function ReadNetworkMapExportChunk(string $ExportID, int $Index): array
    {
        return $this->WithNetworkMapTransfers(function (array &$active, string $directory) use ($ExportID, $Index): array
        {
            $meta = $active[$ExportID] ?? null;
            if ($meta === null) {
                return ['status' => 'not_found'];
            }
            if ($Index < 0 || $Index >= $meta['chunks']) {
                return ['status' => 'invalid_index'];
            }
            $offset = $Index * $meta['chunk_size'];
            $length = min($meta['chunk_size'], $meta['size'] - $offset);
            if ($length > $this->NetworkMapChunkSize()) {
                return ['status' => 'output_limit'];
            }

            $path = $directory . DIRECTORY_SEPARATOR . 'map-' . $ExportID . '.json';
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path) || @filesize($path) !== $meta['size']) {
                return ['status' => 'io_error'];
            }
            $data = @file_get_contents($path, false, null, $offset, $length);
            if ($data === false || strlen($data) !== $length) {
                return ['status' => 'io_error'];
            }
            return ['status' => 'ok', 'index' => $Index, 'data' => base64_encode($data)];
        });
    }

    public function EndNetworkMapExport(string $ExportID): bool
    {
        $result = $this->WithNetworkMapTransfers(function (array &$active, string $directory) use ($ExportID): array
        {
            if (!isset($active[$ExportID])) {
                return ['status' => 'not_found'];
            }
            $path = $directory . DIRECTORY_SEPARATOR . 'map-' . $ExportID . '.json';
            if (!@unlink($path)) {
                return ['status' => 'io_error'];
            }
            unset($active[$ExportID]);
            return ['status' => 'ok'];
        });
        return $result['status'] === 'ok';
    }

    private function RegisterNetworkMapCleanup(): void
    {
        try {
            $this->RegisterTimer(self::EXPORT_CLEANUP, 0, '@IPS_RequestAction($_IPS["TARGET"], "CleanupNetworkMapExports", true);');
        } catch (\Throwable) {
            // Während eines Modulupdates kann die Timerverwaltung vorübergehend fehlen.
        }
    }

    private function NetworkMapChunkSize(): int
    {
        // Pro drei Bytes höchstens vier Base64-Zeichen, ggf. jeweils ein zusätzlicher JSON-Escape.
        return min(65536, intdiv(max(0, $this->NetworkMapOutputBudget() - 512), 8) * 3);
    }

    private function CleanupNetworkMapExports(bool $destroy = false): void
    {
        $this->WithNetworkMapTransfers(null, $destroy);
    }

    /** Derselbe kurze Zugriffsschutz gilt für Lesen, Freigabe und Ablauf. Keine Sperre auf MQTT oder Scan. */
    private function WithNetworkMapTransfers(?\Closure $operation, bool $destroy = false): array
    {
        $lock = 'Zigbee2MQTT.NetworkMapTransfers.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return ['status' => 'busy'];
        }
        try {
            $directory = $this->NetworkMapKernelDirectory() . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT'
                . DIRECTORY_SEPARATOR . 'networkmap-transfers' . DIRECTORY_SEPARATOR . $this->InstanceID;
            if (is_link(dirname($directory, 2)) || is_link(dirname($directory)) || is_link($directory)) {
                return ['status' => 'io_error'];
            }
            $saved = $destroy ? [] : json_decode($this->GetBuffer(self::EXPORT_REGISTRY), true);
            $active = [];
            $retry = false;
            $files = is_dir($directory) ? @scandir($directory) : [];
            if ($files === false) {
                return ['status' => 'io_error'];
            }
            $now = $this->getTime();
            foreach ($files as $file) {
                if (!preg_match('/^map-([a-f0-9]{32})\.json$/D', $file, $match)) {
                    continue;
                }
                $id = $match[1];
                $meta = $saved[$id] ?? null;
                if (($meta['expires_at'] ?? 0) > $now) {
                    $active[$id] = $meta;
                } elseif (!@unlink($directory . DIRECTORY_SEPARATOR . $file)) {
                    $retry = true;
                }
            }

            if ($destroy) {
                return ['status' => 'ok'];
            }

            $result = $operation === null ? ['status' => 'ok'] : $operation($active, $directory);
            $created = $result['export_id'] ?? null;
            try {
                if ($operation === null || empty($saved) !== empty($active) || $retry) {
                    if (!$this->SetTimerInterval(self::EXPORT_CLEANUP, $active === [] && !$retry ? 0 : 60000)) {
                        throw new \RuntimeException();
                    }
                }
                if ($active !== ($saved ?? []) && !$this->SetBuffer(self::EXPORT_REGISTRY, json_encode($active, JSON_THROW_ON_ERROR))) {
                    throw new \RuntimeException();
                }
            } catch (\Throwable) {
                // Keine Kennung herausgeben, falls die automatische Bereinigung nicht eingerichtet ist.
                if ($created !== null) {
                    @unlink($directory . DIRECTORY_SEPARATOR . 'map-' . $created . '.json');
                }
                return ['status' => 'io_error'];
            }
            return $result;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }
}
