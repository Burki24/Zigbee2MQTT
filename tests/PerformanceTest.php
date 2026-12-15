<?php

declare(strict_types=1);

require_once __DIR__ . '/DumpInclude.php';
require_once __DIR__ . '/../Device/module.php';
require_once __DIR__ . '/../Group/module.php';

class PerformanceDevice extends Zigbee2MQTTDevice
{
    public array $reads = [];
    public array $tiles = [];
    public array $writes = [];

    protected function ReadAttributeString(string $Name): string
    {
        $this->reads[$Name] = ($this->reads[$Name] ?? 0) + 1;
        return parent::ReadAttributeString($Name);
    }

    protected function UpdateVisualizationValue(mixed $value): void
    {
        $this->tiles[] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function SetValue(string $ident, mixed $value): bool
    {
        $this->writes[] = [$ident, $value];
        return parent::SetValue($ident, $value);
    }
}

class PerformanceGroup extends Zigbee2MQTTGroup
{
    public int $tileUpdates = 0;

    public function id(): int
    {
        return $this->InstanceID;
    }

    protected function UpdateVisualizationValue(mixed $value): void
    {
        ++$this->tileUpdates;
    }
}

/** Prüft die Lebensdauer der lokalen Zwischenspeicher und die Ausgaben je MQTT-Report. */
class PerformanceTest extends DumpInclude
{
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';

    public function testGroupReportsWriteStateWithoutGeneratingDeviceTiles(): void
    {
        $group = $this->createRecorder(self::GROUP, PerformanceGroup::class);
        $group->ReceiveData($this->frame(['exposes' => [
            ['type' => 'switch', 'features' => [[
                'property' => 'state', 'name' => 'state', 'type' => 'binary',
                'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7
            ]]]
        ]]));
        $id = IPS_GetObjectIDByIdent('state', $group->id());
        foreach (['ON', 'ON', 'OFF'] as $state) {
            $group->ReceiveData($this->frame(['state' => $state]));
            $this->assertSame($state === 'ON', GetValue($id));
        }
        $this->assertSame(0, $group->tileUpdates);
    }

    public function testExposesAreReadOnceAndNewVariablesAreVisibleWithinTheReport(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/RTCGQ01LM.json'), true, flags: JSON_THROW_ON_ERROR);
        $device->ReceiveData($this->frame(['exposes' => $data['Exposes'], 'occupancy' => false]));
        foreach ([true, true, false] as $occupied) {
            $device->reads = [];
            $device->ReceiveData($this->frame(['occupancy' => $occupied]));
            $this->assertSame(1, $device->reads['Exposes'] ?? 0);
        }
        $this->assertSame([['occupancy', false], ['occupancy', true], ['occupancy', true], ['occupancy', false]], $device->writes);
    }

    public function testStateTilesRenderOncePerReportEvenForIdenticalValues(): void
    {
        foreach (['PS-S04D', 'S4PL-00416EU', 'TRVZB'] as $model) {
            $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
            $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/' . $model . '.json'), true, flags: JSON_THROW_ON_ERROR);
            $payload = $data['LastPayload'];
            unset($payload['device']);
            $device->ReceiveData($this->frame(['exposes' => $data['Exposes']] + $payload));
            $device->tiles = [];
            $device->writes = [];
            $device->ReceiveData($this->frame($payload));
            $writes = $device->writes;
            $this->assertNotEmpty($writes, $model);
            $this->assertCount(1, $device->tiles, $model);
            $device->ReceiveData($this->frame($payload));
            $this->assertSame(array_merge($writes, $writes), $device->writes, $model);
            $this->assertCount(2, $device->tiles, $model);
        }
    }

    public function testApplyChangesAndAvailabilityReadTheCatalogOnlyOnce(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/PS-S04D.json'), true, flags: JSON_THROW_ON_ERROR);
        $device->ReceiveData($this->frame(['exposes' => $data['Exposes']]));
        $device->reads = [];
        $device->ApplyChanges();
        $this->assertSame(1, $device->reads['VariableCatalog']);
        foreach (['online', 'online', 'offline'] as $state) {
            $device->reads = [];
            $device->ReceiveData($this->frame(['state' => $state], '/availability'));
            $this->assertSame(1, $device->reads['VariableCatalog']);
        }
    }

    public function testRepeatedActionsArePublishedIndividually(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $device->ReceiveData($this->frame(['exposes' => [
            ['type' => 'enum', 'property' => 'action', 'name' => 'action', 'values' => ['single', 'double'], 'access' => 1]
        ]]));
        $device->tiles = [];
        $device->writes = [];
        foreach (['single', 'single', 'double'] as $action) {
            $device->ReceiveData($this->frame(['action' => $action]));
        }
        $this->assertSame([['action', 'single'], ['action', 'single'], ['action', 'double']], $device->writes);
        $this->assertCount(3, $device->tiles);
    }

    public function testMaintenanceDataMatchesTheCorrespondingDebugFields(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/RTCGQ01LM.json'), true, flags: JSON_THROW_ON_ERROR);
        $device->ReceiveData($this->frame(['exposes' => $data['Exposes'], 'occupancy' => false]));
        $device->ReceiveData($this->frame(['linkquality' => 42]));
        $debug = json_decode(base64_decode(explode(',', $device->UIExportDebugData())[1]), true, flags: JSON_THROW_ON_ERROR);
        $expected = array_intersect_key($debug, array_flip(['Exposes', 'LastPayload', 'LatestPayload', 'SupportsOTA']));
        $this->assertSame($expected, $device->GetVariableMaintenanceData());
        $this->assertNotSame($expected['LastPayload'], $expected['LatestPayload']);
    }

    public function testTranslationCacheIsScopedToOneCallEvenOnFailure(): void
    {
        foreach ([self::DEVICE, self::GROUP] as $module) {
            $instance = IPS\InstanceManager::getInstanceInterface(IPS_CreateInstance($module));
            $cache = new ReflectionProperty(\Zigbee2MQTT\ModulBase::class, 'translationCache');
            $run = (new ReflectionMethod($instance, 'WithTranslationCache'))->getClosure($instance);
            $expected = $instance->Translate('Availability');
            $this->assertNull($cache->getValue($instance));
            try {
                $run(function () use ($instance, $cache, $expected, $run): void
                {
                    $this->assertSame($expected, $run(fn () => $instance->Translate('Availability')));
                    $this->assertNotEmpty($cache->getValue($instance));
                    throw new RuntimeException('cancel');
                });
                $this->fail('Exception swallowed');
            } catch (RuntimeException $error) {
                $this->assertSame('cancel', $error->getMessage());
            }
            $this->assertNull($cache->getValue($instance));
            $instance->GetConfigurationForm();
            $this->assertNull($cache->getValue($instance));
        }
    }

    private function frame(array $payload, string $suffix = ''): string
    {
        return json_encode(['Topic' => 'lab/demo' . $suffix, 'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);
    }

    private function createRecorder(string $module, string $class): \Zigbee2MQTT\ModulBase
    {
        $id = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($id, array_replace(IPS\ModuleLoader::getModule($module), ['Class' => $class]));
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'lab', 'MQTTTopic' => 'demo']));
        IPS_ApplyChanges($id);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        $instance->BUFFER_MQTT_SUSPENDED = false;
        return $instance;
    }
}
