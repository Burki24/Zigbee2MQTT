<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Direkte Rückgaben beachten den Skriptpuffer. Dateien erhalten immer die vollständige Topologie. */
trait NetworkMapExport
{
    private const MAP_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** Leerer String bei Übergröße. Ein leerer Bestand bleibt das JSON-Array []. */
    public function ExportNetworkMapRaw(): string
    {
        $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
        $budget = $this->NetworkMapOutputBudget();
        try {
            $compact = json_encode($topology, self::MAP_JSON_FLAGS);
            if (strlen($compact) > $budget) {
                trigger_error($this->Translate('Network map exceeds the output limit. Use Z2M_CreateNetworkMapRawFile or Z2M_BeginNetworkMapExport.'), E_USER_NOTICE);
                return '';
            }
            $pretty = json_encode($topology, self::MAP_JSON_FLAGS | JSON_PRETTY_PRINT);
            return strlen($pretty) <= $budget ? $pretty : $compact;
        } catch (\JsonException) {
            return '{}';
        }
    }

    /**
     * Exportiert die letzte Topologie im Graphviz-DOT-Format.
     */
    public function ExportNetworkMapGraphviz(): string
    {
        return $this->BuildNetworkMapGraphviz($this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY));
    }

    /**
     * Exportiert die letzte Topologie im PlantUML-Format.
     */
    public function ExportNetworkMapPlantUML(): string
    {
        return $this->BuildNetworkMapPlantUML($this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY));
    }

    /** Bestehender Formular- und Skriptexport. Alle Formate verwenden denselben Stand. */
    public function CreateNetworkMapExportFiles(): string
    {
        $directory = $this->NetworkMapKernelDirectory() . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT' . DIRECTORY_SEPARATOR . 'networkmaps';
        $name = $this->NetworkMapExportName();
        return $this->PublishNetworkMapFiles($directory, $name, true) ? $directory : '';
    }

    /** Liefert einen privaten Dateipfad auf dem Symcon-Server. */
    public function CreateNetworkMapRawFile(): string
    {
        $directory = $this->NetworkMapKernelDirectory() . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT' . DIRECTORY_SEPARATOR . 'networkmaps';
        $name = $this->NetworkMapExportName();
        return $this->PublishNetworkMapFiles($directory, $name, false) ? $directory . DIRECTORY_SEPARATOR . $name . '.json' : '';
    }

    protected function NetworkMapKernelDirectory(): string
    {
        return rtrim(IPS_GetKernelDir(), '\\/');
    }

    protected function getTime(): int
    {
        return time();
    }

    protected function NetworkMapOutputLimit(): int
    {
        try {
            // IPS_GetOption allein kann bereits einen erst nach Neustart wirksamen Wert liefern.
            if (\function_exists('IPS_GetOptionEx')) {
                $current = @IPS_GetOptionEx('ScriptOutputBufferLimit')['Current'] ?? null;
                if (is_numeric($current) && (int) $current > 0) {
                    return (int) $current;
                }
            }
            $limit = @IPS_GetOption('ScriptOutputBufferLimit');
            if (is_numeric($limit) && (int) $limit > 0) {
                return min(1048576, (int) $limit);
            }
        } catch (\Throwable) {
            // Der interne Spezialschalter ist nicht in allen Laufzeitumgebungen verfügbar.
        }
        return 1048576;
    }

    protected function WriteNetworkMapFile(string $path, string $contents): bool
    {
        return @file_put_contents($path, $contents, LOCK_EX) === strlen($contents);
    }

    private function NetworkMapOutputBudget(): int
    {
        $limit = $this->NetworkMapOutputLimit();
        return $limit - min(4096, intdiv($limit, 8));
    }

    private function BuildNetworkMapGraphviz(array $data): string
    {
        $lines = ['digraph ZigbeeNetwork {', '  graph [overlap=false, splines=true];', '  node [shape=box];'];
        foreach ($data['nodes'] ?? [] as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $id = self::EscapeGraphValue((string) ($node['ieeeAddr'] ?? ''));
            $label = self::EscapeGraphValue((string) ($node['friendlyName'] ?? $id));
            $shape = match ((string) ($node['type'] ?? '')) {
                'Coordinator' => 'doublecircle',
                'Router'      => 'box',
                default       => 'ellipse'
            };
            $lines[] = \sprintf('  "%s" [label="%s", shape=%s];', $id, $label, $shape);
        }
        foreach ($data['links'] ?? [] as $link) {
            if (!\is_array($link)) {
                continue;
            }
            $source = self::EscapeGraphValue((string) ($link['source']['ieeeAddr'] ?? $link['sourceIeeeAddr'] ?? ''));
            $target = self::EscapeGraphValue((string) ($link['target']['ieeeAddr'] ?? $link['targetIeeeAddr'] ?? ''));
            if ($source === '' || $target === '') {
                continue;
            }
            $lqi = (int) ($link['lqi'] ?? $link['linkquality'] ?? 0);
            $routes = \is_array($link['routes'] ?? null) ? \count($link['routes']) : 0;
            $lines[] = \sprintf('  "%s" -> "%s" [label="LQI %d%s"];', $source, $target, $lqi, $routes > 0 ? ', routes ' . $routes : '');
        }
        $lines[] = '}';
        return implode(PHP_EOL, $lines);
    }

    private function BuildNetworkMapPlantUML(array $data): string
    {
        $lines = ['@startuml', 'left to right direction'];
        $aliases = [];
        $index = 0;
        foreach ($data['nodes'] ?? [] as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $ieee = (string) ($node['ieeeAddr'] ?? '');
            $alias = 'N' . $index++;
            $aliases[$ieee] = $alias;
            $label = str_replace(['"', "\r", "\n"], ['\\"', ' ', ' '], (string) ($node['friendlyName'] ?? $ieee));
            $lines[] = \sprintf('rectangle "%s" as %s', $label, $alias);
        }
        foreach ($data['links'] ?? [] as $link) {
            if (!\is_array($link)) {
                continue;
            }
            $source = (string) ($link['source']['ieeeAddr'] ?? $link['sourceIeeeAddr'] ?? '');
            $target = (string) ($link['target']['ieeeAddr'] ?? $link['targetIeeeAddr'] ?? '');
            if (!isset($aliases[$source], $aliases[$target])) {
                continue;
            }
            $lqi = (int) ($link['lqi'] ?? $link['linkquality'] ?? 0);
            $lines[] = \sprintf('%s --> %s : LQI %d', $aliases[$source], $aliases[$target], $lqi);
        }
        $lines[] = '@enduml';
        return implode(PHP_EOL, $lines);
    }

    private function NetworkMapExportName(): string
    {
        return 'zigbee-network-map-' . date('Ymd-His', $this->getTime()) . '-' . bin2hex(random_bytes(12));
    }

    private function NetworkMapFileContents(array $topology, bool $bundle): \Generator
    {
        if ($bundle) {
            yield 'dot' => $this->BuildNetworkMapGraphviz($topology);
            yield 'puml' => $this->BuildNetworkMapPlantUML($topology);
        }
        // Die JSON-Datei erscheint zuletzt und kennzeichnet das vollständige Paket.
        yield 'json' => json_encode($topology, self::MAP_JSON_FLAGS | JSON_PRETTY_PRINT);
    }

    private function PublishNetworkMapFiles(string $directory, string $name, bool $bundle): bool
    {
        if (is_link(dirname($directory)) || is_link($directory)
            || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            return false;
        }
        $pending = [];
        $published = [];
        $complete = false;
        try {
            $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
            foreach ($this->NetworkMapFileContents($topology, $bundle) as $extension => $contents) {
                $destination = $directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;
                $temporary = @tempnam($directory, 'map-');
                if ($temporary === false) {
                    return false;
                }
                $pending[$destination] = $temporary;
                if (dirname($temporary) !== realpath($directory) || !$this->WriteNetworkMapFile($temporary, $contents)) {
                    return false;
                }
                unset($contents);
            }
            foreach ($pending as $destination => $temporary) {
                if (file_exists($destination) || is_link($destination) || !@rename($temporary, $destination)) {
                    return false;
                }
                unset($pending[$destination]);
                $published[] = $destination;
            }
            $complete = true;
            return true;
        } catch (\JsonException) {
            return false;
        } finally {
            if (!$complete) {
                foreach (array_merge($pending, $published) as $path) {
                    @unlink($path);
                }
            }
        }
    }
}
