<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class NetworkMapExportTest extends TestCase
{
    private string $root;
    private Zigbee2MQTTNetworkMap $map;

    protected function setUp(): void
    {
        parent::setUp();
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'z2m-map-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->map = $this->instance(900001);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isDir()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->root);
        parent::tearDown();
    }

    public function testSmallAndEmptyMapsKeepTheirExactOutput(): void
    {
        $this->assertSame('[]', $this->map->ExportNetworkMapRaw());
        $topology = $this->topology();
        $this->map->store($topology);
        $this->assertSame($this->pretty($topology), $this->map->ExportNetworkMapRaw());
        $this->assertSame([], $this->files());
    }

    #[RunInSeparateProcess]
    public function testOnlyWhitespaceChangesWhenPrettyOutputExceedsTheBudget(): void
    {
        $topology = $this->topology();
        $topology['links'] = array_fill(0, 3600, $topology['links'][0]);
        $this->map->store($topology);
        $this->assertGreaterThan(1048576, strlen($this->pretty($topology)));
        $json = $this->map->ExportNetworkMapRaw();
        $this->assertLessThan(1048576, strlen($json));
        // PHPUnit würde für den Vergleich mehrere tausend Verbindungen als Text aufbereiten.
        $this->assertTrue($topology === json_decode($json, true, 512, JSON_THROW_ON_ERROR), 'The complete topology must round-trip unchanged.');
        $this->assertSame([], $this->files());
    }

    public function testDirectLimitIsMeasuredInBytesAndNeverReturnsPartialData(): void
    {
        $this->map->limit = 65536;
        $topology = $this->topology();
        $topology['note'] = str_repeat('Ä', 15000);
        $compact = json_encode($topology, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $topology['note'] .= str_repeat('x', 65536 - 4096 - strlen($compact));
        $this->map->store($topology);
        $this->assertSame(61440, strlen($this->map->ExportNetworkMapRaw()));
        $topology['note'] .= 'x';
        $this->map->store($topology);
        $this->assertSame('', @$this->map->ExportNetworkMapRaw());
        $this->assertSame([], $this->files());
        $this->map->limit = 1048576;
        $this->assertSame($this->pretty($topology), $this->map->ExportNetworkMapRaw());
    }

    #[RunInSeparateProcess]
    public function testBothFileExportsRemainCompleteAndUniqueForTwoInstancesInOneSecond(): void
    {
        $topology = $this->topology();
        $topology['note'] = str_repeat('large', 650000);
        $this->map->store($topology);
        $this->assertSame('', @$this->map->ExportNetworkMapRaw());
        $dir = $this->map->CreateNetworkMapExportFiles();
        $this->assertSame($this->root . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT' . DIRECTORY_SEPARATOR . 'networkmaps', $dir);
        $json = glob($dir . '/*.json')[0];
        $second = $this->instance(900002);
        $second->store($this->topology('Second'));
        $this->assertSame($dir, $second->CreateNetworkMapExportFiles());
        $this->assertSame($dir, $this->map->CreateNetworkMapExportFiles());
        foreach (['json', 'dot', 'puml'] as $extension) {
            $this->assertCount(3, glob($dir . '/*.' . $extension));
        }
        $this->assertTrue($this->pretty($topology) === file_get_contents($json), 'The original JSON file must stay byte-identical.');
        $first = $this->map->CreateNetworkMapRawFile();
        $other = $this->map->CreateNetworkMapRawFile();
        $this->assertNotSame($first, $other);
        $this->assertStringStartsWith($this->root . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT' . DIRECTORY_SEPARATOR, $first);
        $this->assertTrue(file_get_contents($json) === file_get_contents($first), 'Both export paths must produce the same bytes.');
        $this->assertCount(11, $this->files());
    }

    public function testFileBundleUsesOneSnapshotEvenIfAnotherScanCompletes(): void
    {
        $this->map->store($this->topology('Original'));
        $this->map->onWrite = fn () => $this->map->store($this->topology('Replacement'));
        $dir = $this->map->CreateNetworkMapExportFiles();
        $this->assertNotSame('', $dir);
        foreach (['json', 'dot', 'puml'] as $ext) {
            $this->assertStringContainsString('Original', file_get_contents(glob($dir . '/*.' . $ext)[0]));
        }
        $this->assertStringContainsString('Replacement', $this->map->ExportNetworkMapRaw());
    }

    public function testFailedWriteCleansOnlyTheCurrentExport(): void
    {
        $this->map->store($this->topology());
        $existing = $this->map->CreateNetworkMapRawFile();
        $this->assertFileExists($existing);
        $this->map->failAt = 3;
        $this->assertSame('', $this->map->CreateNetworkMapExportFiles());
        $this->assertSame([$existing], $this->files());
        $this->map->failAt = 4;
        $this->assertSame('io_error', $this->map->BeginNetworkMapExport()['status']);
        $this->assertSame([$existing], $this->files());
    }

    #[RunInSeparateProcess]
    public function testChunksReassembleAnImmutableSnapshotAcrossUtf8Boundaries(): void
    {
        $topology = $this->topology();
        $topology['note'] = str_repeat('€', 450000);
        $this->map->store($topology);
        $meta = $this->map->BeginNetworkMapExport();
        $this->assertSame('ok', $meta['status']);
        $this->assertSame(65536, $meta['chunk_size']);
        $this->assertSame('base64', $meta['encoding']);
        $this->assertSame(strlen($this->pretty($topology)), $meta['size']);
        $this->assertSame((int) ceil($meta['size'] / 65536), $meta['chunks']);
        $id = $meta['export_id'];
        $this->map->store($this->topology('Later'));
        $json = '';
        for ($i = 0; $i < $meta['chunks']; $i++) {
            $chunk = $this->map->ReadNetworkMapExportChunk($id, $i);
            $this->assertSame('ok', $chunk['status']);
            $this->assertSame($i, $chunk['index']);
            $this->assertLessThan(1048576, strlen(json_encode($chunk, JSON_THROW_ON_ERROR)));
            $json .= base64_decode($chunk['data'], true);
        }
        $this->assertTrue($this->pretty($topology) === $json, 'Reassembled data must match the initial snapshot byte for byte.');
        $this->assertSame(hash('sha256', $json), $meta['sha256']);
        $this->assertSame(substr($json, 0, 65536), base64_decode($this->map->ReadNetworkMapExportChunk($id, 0)['data'], true));
        $this->assertTrue($this->map->EndNetworkMapExport($id));
        $this->assertFalse($this->map->EndNetworkMapExport($id));
        $this->assertSame('not_found', $this->map->ReadNetworkMapExportChunk($id, 0)['status']);
        $this->assertSame([], $this->files());
    }

    public function testTokensAndIndicesAreBoundToOneInstance(): void
    {
        $this->map->store($this->topology());
        $meta = $this->map->BeginNetworkMapExport();
        $id = $meta['export_id'];
        $other = $this->instance(900002);
        $this->assertSame('not_found', $other->ReadNetworkMapExportChunk($id, 0)['status']);
        $this->assertFalse($other->EndNetworkMapExport($id));
        foreach (['', '../' . $id, $id . "\n", str_repeat('f', 32)] as $bad) {
            $this->assertSame('not_found', $this->map->ReadNetworkMapExportChunk($bad, 0)['status']);
            $this->assertFalse($this->map->EndNetworkMapExport($bad));
        }
        foreach ([-1, $meta['chunks'], PHP_INT_MAX] as $index) {
            $this->assertSame('invalid_index', $this->map->ReadNetworkMapExportChunk($id, $index)['status']);
        }
        $this->assertSame('ok', $this->map->ReadNetworkMapExportChunk($id, 0)['status']);
    }

    public function testExpiryAndConcurrencyLimitDoNotAffectOtherInstancesOrPermanentFiles(): void
    {
        $this->map->store($this->topology());
        $other = $this->instance(900002);
        $other->store($this->topology('Other'));
        $file = $this->map->CreateNetworkMapRawFile();
        $id = $other->BeginNetworkMapExport()['export_id'];
        $tokens = [];
        for ($i = 0; $i < 4; $i++) {
            $tokens[] = $this->map->BeginNetworkMapExport()['export_id'];
        }
        $this->assertCount(4, array_unique($tokens));
        $this->assertSame('busy', $this->map->BeginNetworkMapExport()['status']);
        $this->assertTrue($this->map->EndNetworkMapExport($tokens[1]));
        $this->assertSame('ok', $this->map->BeginNetworkMapExport()['status']);
        $this->map->now += 300;
        $this->map->RequestAction('CleanupNetworkMapExports', true);
        $this->assertSame('not_found', $this->map->ReadNetworkMapExportChunk($tokens[0], 0)['status']);
        $this->assertSame('ok', $other->ReadNetworkMapExportChunk($id, 0)['status']);
        $this->assertCount(2, $this->files());
        $this->assertFileExists($file);
    }

    public function testFailedRegistrationCannotExposeAnOrphanedTransfer(): void
    {
        $this->map->store($this->topology());
        $this->map->blockRegistry = true;
        $this->assertSame(['status' => 'io_error'], $this->map->BeginNetworkMapExport());
        $this->assertSame([], $this->files());
        $this->map->blockRegistry = false;
        $this->assertSame('ok', $this->map->BeginNetworkMapExport()['status']);
    }

    public function testLowOutputLimitControlsBlockSizeAndCanChangeMidTransfer(): void
    {
        $this->map->limit = 8192;
        $topology = $this->topology();
        $topology['note'] = str_repeat('☀', 6000);
        $this->map->store($topology);
        $begin = $this->map->BeginNetworkMapExport();
        $this->assertSame('ok', $begin['status']);
        $id = $begin['export_id'];
        $this->assertLessThan(65536, $begin['chunk_size']);
        $chunk = $this->map->ReadNetworkMapExportChunk($id, 0);
        $this->assertSame('ok', $chunk['status']);
        $this->assertLessThan(8192, strlen(json_encode($chunk, JSON_THROW_ON_ERROR)));
        $this->map->limit = 512;
        $this->assertSame(['status' => 'output_limit'], $this->map->BeginNetworkMapExport());
        $this->assertSame(['status' => 'output_limit'], $this->map->ReadNetworkMapExportChunk($id, 0));
        $this->map->limit = 1048576;
        $this->assertSame($chunk, $this->map->ReadNetworkMapExportChunk($id, 0));
    }

    public function testAnInterruptedTransferCannotReturnTruncatedData(): void
    {
        $this->map->store($this->topology());
        $id = $this->map->BeginNetworkMapExport()['export_id'];
        $file = $this->files()[0];
        file_put_contents($file, 'partial');
        $this->assertSame(['status' => 'io_error'], $this->map->ReadNetworkMapExportChunk($id, 0));
        $this->assertTrue($this->map->EndNetworkMapExport($id));
        $this->assertFileDoesNotExist($file);
    }

    public function testRestartClearsOrphansAndRetainsPermanentAndUnrelatedFiles(): void
    {
        $this->map->store($this->topology());
        $id = $this->map->BeginNetworkMapExport()['export_id'];
        $file = $this->files()[0];
        $unrelated = dirname($file) . DIRECTORY_SEPARATOR . 'other.json';
        file_put_contents($unrelated, '{}');
        $permanent = $this->map->CreateNetworkMapRawFile();
        $replacement = $this->instance(900001);
        $replacement->RequestAction('CleanupNetworkMapExports', true);
        $this->assertSame('not_found', $replacement->ReadNetworkMapExportChunk($id, 0)['status']);
        $this->assertFileDoesNotExist($file);
        $this->assertFileExists($unrelated);
        $this->assertFileExists($permanent);
    }

    public function testBusyLockCannotGrantASecondTransferOrLoseTheFirst(): void
    {
        $this->map->store($this->topology());
        $id = $this->map->BeginNetworkMapExport()['export_id'];
        $lock = 'Zigbee2MQTT.NetworkMapTransfers.900001';
        $this->assertTrue(IPS_SemaphoreEnter($lock, 0));
        try {
            $this->assertSame('busy', $this->map->BeginNetworkMapExport()['status']);
            $this->assertSame('busy', $this->map->ReadNetworkMapExportChunk($id, 0)['status']);
            $this->assertFalse($this->map->EndNetworkMapExport($id));
            $this->map->RequestAction('CleanupNetworkMapExports', true);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->assertSame('ok', $this->map->ReadNetworkMapExportChunk($id, 0)['status']);
        $this->assertCount(1, $this->files());
    }

    public function testMissingDirectoryAccessFailsWithoutFallbackOrOverwrite(): void
    {
        $this->map->store($this->topology());
        foreach (['user', 'IPSZigbee2MQTT'] as $name) {
            file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, 'preserve');
        }
        $this->assertSame('', $this->map->CreateNetworkMapExportFiles());
        $this->assertSame('', $this->map->CreateNetworkMapRawFile());
        $this->assertSame(['status' => 'io_error'], $this->map->BeginNetworkMapExport());
        $this->assertCount(2, $this->files());
        foreach ($this->files() as $file) {
            $this->assertSame('preserve', file_get_contents($file));
        }
    }

    public function testDeletionAndTimerCleanupNeverStartAScan(): void
    {
        $this->map->store($this->topology());
        $timer = new ReflectionMethod($this->map, 'GetTimerInterval');
        $this->assertSame(0, $timer->invoke($this->map, 'CleanupNetworkMapExports'));
        $this->map->BeginNetworkMapExport();
        $this->assertSame(60000, $timer->invoke($this->map, 'CleanupNetworkMapExports'));
        $this->map->now += 300;
        $this->map->RequestAction('CleanupNetworkMapExports', true);
        $this->assertSame(0, $timer->invoke($this->map, 'CleanupNetworkMapExports'));
        $this->assertSame([], $this->files());
        $this->map->BeginNetworkMapExport();
        $this->assertCount(1, $this->files());
        $this->assertSame([], (new ReflectionMethod($this->map, 'ReadAttributeArray'))->invoke($this->map, 'Scan'));
        $this->map->Destroy();
        $this->assertSame([], $this->files());
    }

    private function topology(string $name = 'Büro/💡'): array
    {
        $nodes = [
            ['ieeeAddr' => '0x0000000000000001', 'friendlyName' => $name, 'type' => 'Router', 'networkAddress' => 1],
            ['ieeeAddr' => '0x0000000000000002', 'friendlyName' => 'Lamp', 'type' => 'EndDevice', 'networkAddress' => 2]
        ];
        return [
            'nodes'       => $nodes,
            'links'       => [['source' => $nodes[0], 'target' => $nodes[1], 'lqi' => 127, 'routes' => [['nextHop' => 1]]]],
            'captured_at' => 1720000000, 'routes_included' => true, 'base_topic' => 'synthetic'
        ];
    }

    private function pretty(array $topology): string
    {
        return json_encode($topology, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function files(): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $files[] = $file->getPathname();
        }
        return $files;
    }

    private function instance(int $id): Zigbee2MQTTNetworkMap
    {
        $map = new class($id) extends Zigbee2MQTTNetworkMap {
            public int $limit = 1048576;
            public int $now = 1720000000;
            public string $root;
            public ?Closure $onWrite = null;
            public int $writes = 0;
            public int $failAt = 0;
            public bool $blockRegistry = false;

            protected function SetBuffer(string $Name, string $Data): bool
            {
                return !($this->blockRegistry && $Name === 'NetworkMapTransfers') && parent::SetBuffer($Name, $Data);
            }

            public function store(array $value): void
            {
                $this->WriteAttributeArray('Topology', $value);
            }

            protected function NetworkMapKernelDirectory(): string
            {
                return $this->root;
            }

            protected function NetworkMapOutputLimit(): int
            {
                return $this->limit;
            }

            protected function getTime(): int
            {
                return $this->now;
            }

            protected function WriteNetworkMapFile(string $path, string $contents): bool
            {
                if ($this->onWrite !== null) {
                    ($this->onWrite)();
                }
                $this->writes++;
                return parent::WriteNetworkMapFile($path, $contents) && $this->writes !== $this->failAt;
            }
        };
        $map->root = $this->root;
        $map->Create();
        return $map;
    }
}
