<?php

declare(strict_types=1);

require_once __DIR__ . '/DumpInclude.php';
require_once __DIR__ . '/../Bridge/module.php';
require_once __DIR__ . '/../Device/module.php';
require_once __DIR__ . '/../Group/module.php';

class PerformanceDevice extends Zigbee2MQTTDevice
{
    public array $reads = [];
    public array $tiles = [];
    public array $writes = [];
    public bool $abortWrite = false;
    public string $failedIdent = '';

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
        if ($this->abortWrite) {
            throw new RuntimeException('cancel');
        }
        $this->writes[] = [$ident, $value];
        return $ident !== $this->failedIdent && parent::SetValue($ident, $value);
    }
}

class PerformanceBridge extends Zigbee2MQTTBridge
{
    public int $requests = 0;
    public int $networkReads = 0;
    public int $groupReads = 0;
    public ?string $network = '[]';

    public function GetCachedNetworkDevices(): string
    {
        ++$this->requests;
        return $this->network ?? parent::GetCachedNetworkDevices();
    }

    protected function ReadAttributeString(string $Name): string
    {
        if ($Name === 'NetworkDevices') {
            ++$this->networkReads;
        } elseif ($Name === 'NetworkGroups') {
            ++$this->groupReads;
        }
        return parent::ReadAttributeString($Name);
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

    public function testTRVZBTimerWritesOnlyReportedValuesAndPublishesValidityLast(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $target = 'timer_mode_target_temp';
        $valid = $target . '_valid';
        $device->ReceiveData($this->frame(['exposes' => [[
            'property'  => $target, 'type' => 'numeric', 'unit' => '°C', 'access' => 7,
            'value_min' => 4, 'value_max' => 35, 'value_step' => 0.5
        ]]]));
        $reports = [
            [$target => null], [$target => 20.5], [$target => 20.5], ['battery' => null],
            [$target => null], [$target => null], [$valid => true], [$target => 20.5]
        ];
        foreach ($reports as $report) {
            $device->ReceiveData($this->frame($report));
        }
        $this->assertSame([
            [$valid, false],
            [$target, 20.5], [$valid, true],
            [$target, 20.5], [$valid, true],
            [$valid, false], [$valid, false],
            [$target, 20.5], [$valid, true]
        ], $device->writes);

        $device->writes = [];
        $device->failedIdent = $target;
        $device->ReceiveData($this->frame([$target => 24]));
        $this->assertSame([[$target, 24], [$valid, false]], $device->writes);
        $device->writes = [];
        foreach ([0, 36, 'invalid', false] as $invalid) {
            $device->ReceiveData($this->frame([$target => $invalid]));
        }
        $this->assertSame(array_fill(0, 4, [$valid, false]), $device->writes);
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
        $expected = array_intersect_key($debug, array_flip(['VariableHistory', 'Exposes', 'LastPayload', 'LatestPayload', 'SupportsOTA']));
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

    public function testDirectExposeMappingReusesMetadataAndReleasesIt(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/PS-S04D.json'), true, flags: JSON_THROW_ON_ERROR);
        $device->ReceiveData($this->frame(['exposes' => $data['Exposes']]));
        $map = new ReflectionMethod($device, 'mapExposesToVariables');
        $cache = new ReflectionProperty(\Zigbee2MQTT\ModulBase::class, 'attributeSnapshots');
        for ($run = 0; $run < 2; ++$run) {
            $device->reads = [];
            $map->invoke($device, $data['Exposes']);
            $this->assertSame(1, $device->reads['Exposes'] ?? 0);
            $this->assertSame(1, $device->reads['VariableCatalog'] ?? 0);
            $this->assertSame([], $cache->getValue($device));
        }
    }

    public function testInitialTileReadsExposesOnceAndSeesTheNextReport(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $data = json_decode(file_get_contents(__DIR__ . '/TestDumps/RTCGQ01LM.json'), true, flags: JSON_THROW_ON_ERROR);
        $device->ReceiveData($this->frame(['exposes' => $data['Exposes'], 'occupancy' => false]));
        $device->reads = [];
        $initial = $device->GetVisualizationTile();
        $this->assertNotEmpty($initial);
        $this->assertSame(1, $device->reads['Exposes'] ?? 0);
        $device->ReceiveData($this->frame(['occupancy' => true]));
        $this->assertNotSame($initial, $device->GetVisualizationTile());
        $device->ReceiveData($this->frame(['occupancy' => false]));
        $this->assertSame($initial, $device->GetVisualizationTile());
    }

    public function testTileLookupCacheIsScopedToTheRenderEvenOnFailure(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $scope = (new ReflectionMethod($device, 'WithTileMetadata'))->getClosure($device);
        $lookup = (new ReflectionMethod($device, 'GetObjectIDByIdent'))->getClosure($device);
        $cache = new ReflectionProperty(\Zigbee2MQTT\ModulBase::class, 'payloadVariableIDs');
        try {
            $scope(function () use ($device, $cache, $lookup, $scope): void
            {
                $this->assertFalse($lookup('occupancy'));
                $scope(fn () => $device->GetVisualizationTile());
                $this->assertFalse($cache->getValue($device)['occupancy']);
                throw new RuntimeException('cancel');
            });
            $this->fail('Exception swallowed');
        } catch (RuntimeException $error) {
            $this->assertSame('cancel', $error->getMessage());
        }
        $this->assertNull($cache->getValue($device));
        $device->ReceiveData($this->frame(['exposes' => [['type' => 'binary', 'property' => 'occupancy', 'name' => 'occupancy', 'access' => 1]], 'occupancy' => true]));
        $this->assertIsInt($scope(fn () => $lookup('occupancy')));
        $this->assertNull($cache->getValue($device));
    }

    public function testPayloadTraceKeepsReportBoundariesAndIdentifiesFailedEntries(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        $trace = static fn (): array => array_column(array_filter(
            IPS\DebugServer::getDebugMessages($id),
            static fn (array $row): bool => $row['Message'] === 'HelperTrace'
        ), 'Data');
        $device->ReceiveData($this->frame(['exposes' => [
            ['type' => 'binary', 'property' => 'occupancy', 'name' => 'occupancy', 'access' => 1]
        ], 'occupancy' => false]));
        $offset = \count($trace());
        $device->ReceiveData($this->frame(['occupancy' => true, 'linkquality' => 70]));
        $entries = array_slice($trace(), $offset);
        $this->assertCount(1, preg_grep('/::processPayload \[START\]/', $entries));
        $this->assertCount(1, preg_grep('/::processPayload \[END\]/', $entries));
        $this->assertSame([], preg_grep('/::process(Special)?Variable \[(START|END)\]/', $entries));

        $device->abortWrite = true;
        try {
            $device->ReceiveData($this->frame(['occupancy' => false]));
            $this->fail('Exception swallowed');
        } catch (RuntimeException $error) {
            $this->assertSame('cancel', $error->getMessage());
        }
        $errors = preg_grep('/PayloadVariableHelper::processVariable \[ERROR\]/', $trace());
        $this->assertCount(1, $errors);
        $failure = reset($errors);
        $this->assertStringContainsString('Ident=occupancy', $failure);
        $this->assertStringContainsString('RuntimeException', $failure);
        $this->assertStringNotContainsString('cancel', $failure);
        $this->assertCount(1, preg_grep('/::processPayload \[END\].*Abbruch/', $trace()));

        $device->abortWrite = false;
        try {
            $device->ReceiveData($this->frame(['last_seen' => 'invalid']));
            $this->fail('Invalid timestamp accepted');
        } catch (TypeError) {
            $errors = preg_grep('/VariableValueProcessingHelper::processSpecialVariable \[ERROR\].*Ident=last_seen/', $trace());
            $this->assertCount(1, $errors);
        }
        $device->ReceiveData($this->frame(['last_seen' => 1750000000000]));
        $this->assertSame(1750000000, GetValue(IPS_GetObjectIDByIdent('last_seen', $id)));
    }

    public function testRepeatedPayloadDebugKeepsInputTargetConversionAndEveryWrite(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        $register = new ReflectionMethod($device, 'RegisterVariableBoolean');
        $register->invoke($device, 'occupancy', 'Occupancy');
        $variableID = IPS_GetObjectIDByIdent('occupancy', $id);
        $offset = \count(IPS\DebugServer::getDebugMessages($id));
        foreach (['ON', 'ON', 'invalid'] as $value) {
            $device->ReceiveData($this->frame(['occupancy' => $value]));
        }
        $data = array_column(array_slice(IPS\DebugServer::getDebugMessages($id), $offset), 'Data');
        $counts = array_count_values($data);
        $this->assertSame(2, $counts['Verarbeite: Key=occupancy, Value=ON']);
        $this->assertSame(2, $counts['Variable ID: ' . $variableID . ', Ident: occupancy, Typ: 0, Ursprünglicher Wert: "ON"']);
        $this->assertSame(2, $counts['Setze Variable: occupancy auf Wert: true']);
        $this->assertSame(1, $counts['Unbekannter boolescher Stringwert für occupancy: "invalid" -> false']);
        $this->assertSame(1, $counts['Setze Variable: occupancy auf Wert: false']);
        $this->assertFalse(GetValue($variableID));
        $this->assertSame([], preg_grep('/^(Existierende Variable gefunden|Verarbeite Variable):/', $data));
    }

    public function testFailedDebugChannelCannotInterruptWritesOrHideProcessingErrors(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        (new ReflectionMethod($device, 'RegisterVariableBoolean'))->invoke($device, 'occupancy', 'Occupancy');
        $variableID = IPS_GetObjectIDByIdent('occupancy', $id);
        $messages = new ReflectionProperty(IPS\DebugServer::class, 'messages');
        $original = $messages->getValue();
        // Der Stub kann an diesen Eintrag keine Meldungen anhängen.
        $messages->setValue(null, [$id => 1] + $original);
        try {
            $device->ReceiveData($this->frame(['occupancy' => true]));
            $device->ReceiveData($this->frame(['occupancy' => true]));
            $this->assertSame([['occupancy', true], ['occupancy', true]], $device->writes);
            $this->assertTrue(GetValue($variableID));
            $device->abortWrite = true;
            try {
                $device->ReceiveData($this->frame(['occupancy' => false]));
                $this->fail('Exception swallowed');
            } catch (RuntimeException $error) {
                $this->assertSame('cancel', $error->getMessage());
            }
        } finally {
            $messages->setValue(null, $original);
        }
        $device->abortWrite = false;
        $device->ReceiveData($this->frame(['occupancy' => false]));
        $this->assertFalse(GetValue($variableID));
        $this->assertContains('Setze Variable: occupancy auf Wert: false', array_column(IPS\DebugServer::getDebugMessages($id), 'Data'));
    }

    public function testPresentationMetadataIsConsumedOnceEvenOnFailure(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $device->ReceiveData($this->frame(['exposes' => [['type' => 'binary', 'property' => 'occupancy', 'name' => 'occupancy', 'access' => 1]], 'occupancy' => false]));
        $update = new ReflectionMethod($device, 'updateExistingPayloadVariable');
        $pending = new ReflectionProperty(\Zigbee2MQTT\ModulBase::class, 'payloadWriteVariable');
        $device->abortWrite = true;
        try {
            $update->invoke($device, 'occupancy', true);
            $this->fail('Exception swallowed');
        } catch (RuntimeException $error) {
            $this->assertSame('cancel', $error->getMessage());
        }
        $this->assertNull($pending->getValue($device));
        $device->abortWrite = false;
        $device->writes = [];
        $this->assertFalse($update->invoke($device, 'unknown', true));
        $this->assertTrue($update->invoke($device, 'occupancy', true));
        $this->assertTrue($update->invoke($device, 'occupancy', true));
        $this->assertSame([['occupancy', true], ['occupancy', true]], $device->writes);
        $this->assertNull($pending->getValue($device));
    }

    public function testSwitchChannelsUseOnlyLocalBooleanVariablesInCandidateOrder(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        $lookup = (new ReflectionMethod($device, 'GetMeteredSwitchTileSwitchIdents'))->getClosure($device);
        $scope = (new ReflectionMethod($device, 'WithTileMetadata'))->getClosure($device);
        $register = (new ReflectionMethod($device, 'RegisterVariableBoolean'))->getClosure($device);
        $category = IPS_CreateCategory();
        IPS_SetParent($category, $id);
        IPS_SetIdent($category, 'state_left');
        $create = static function (int $parent, string $ident, int $type): int
        {
            $variable = IPS_CreateVariable($type);
            IPS_SetParent($variable, $parent);
            IPS_SetName($variable, 'Switch');
            if ($ident !== '') {
                IPS_SetIdent($variable, $ident);
            }
            return $variable;
        };
        $create($category, 'state_right', VARIABLETYPE_BOOLEAN);
        $create($id, '', VARIABLETYPE_BOOLEAN);
        $create($id, 'state_l2', VARIABLETYPE_STRING);
        $create($id, 'state_right_l16', VARIABLETYPE_BOOLEAN);
        $first = $create($id, 'state_1', VARIABLETYPE_BOOLEAN);
        $scope(function () use ($lookup, $register): void
        {
            $this->assertSame(['state_1', 'state_right_l16'], $lookup());
            $register('state', 'Switch');
            $this->assertSame(['state', 'state_1', 'state_right_l16'], $lookup());
        });
        IPS_DeleteVariable($first);
        $this->assertSame(['state', 'state_right_l16'], $scope($lookup));
        for ($i = 0; $i < 110; ++$i) {
            $create($id, 'unused_' . $i, VARIABLETYPE_BOOLEAN);
        }
        $this->assertSame(['state', 'state_right_l16'], $scope($lookup));
    }

    public function testDeviceFormSharesOneBridgeResponseAndRefreshesItNextTime(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        IPS_SetProperty($id, 'IEEE', '0x00124b0000000999');
        IPS_ApplyChanges($id);
        $other = $this->createBridge('other');
        $bridge = $this->createBridge('lab');
        $bridge->network = '[{"friendly_name":"demo","ieee_address":"0x00124b0000000999","supports_ota":true}]';
        $device->GetConfigurationForm();
        $this->assertSame(1, $bridge->requests);
        $bridge->network = 'invalid';
        $device->GetConfigurationForm();
        $this->assertSame(2, $bridge->requests);
        $this->assertSame(0, $other->requests);
        $ota = (new ReflectionMethod($device, 'ReadBridgeCachedDeviceSupportsOTA'))->getClosure($device);
        $this->assertNull($ota());
        $bridge->network = '[{"friendly_name":"renamed","ieee_address":"0x00124B0000000999","supports_ota":false}]';
        $this->assertFalse($ota());
        $bridge->network = '[{"friendly_name":"demo","supports_ota":true}]';
        $this->assertTrue($ota());
        $this->assertSame(5, $bridge->requests);
    }

    public function testBridgeMaintenanceSharesOnlyCurrentUnambiguousOTAData(): void
    {
        $gateway = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $bridge = $this->createBridge('lab');
        $bridge->network = null;
        IPS_ConnectInstance((new ReflectionProperty($bridge, 'InstanceID'))->getValue($bridge), $gateway);
        $options = (new ReflectionMethod($bridge, 'GetStaleVariableCleanupOptions'))->getClosure($bridge);
        $ids = [];
        $variables = [];
        foreach (['left', 'right', 'local'] as $i => $topic) {
            $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
            $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
            $ids[] = $id;
            IPS_SetProperty($id, 'MQTTTopic', $topic);
            IPS_SetProperty($id, 'IEEE', sprintf('0x%016X', 10 + $i));
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $gateway);
            $device->lastPayload = ['update' => ['installed_version' => 1]];
            $device->latestPayload = ['battery' => 80];
            $variable = IPS_CreateVariable(VARIABLETYPE_INTEGER);
            IPS_SetParent($variable, $id);
            IPS_SetIdent($variable, 'update__installed_version');
            $variables[] = $variable;
        }
        (new ReflectionMethod($device, 'WriteAttributeBoolean'))->invoke($device, 'DeviceSupportsOTA', true);
        $check = function (array $devices, int $requests) use ($bridge, $options, $ids): array
        {
            $bridge->ReceiveData(json_encode([
                'Topic'   => 'lab/bridge/devices',
                'Payload' => bin2hex(json_encode($devices, JSON_THROW_ON_ERROR))
            ], JSON_THROW_ON_ERROR));
            $control = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::Scan(['instanceIDs' => $ids]);
            $bridge->requests = $bridge->networkReads = 0;
            $scan = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::Scan($options());
            $this->assertSame([], $scan['errors']);
            $this->assertSame($control, $scan);
            $this->assertSame($requests, $bridge->requests);
            $this->assertSame(1 + $requests, $bridge->networkReads);
            return array_column(array_filter($scan['reviewCandidates'], static fn ($row) => $row['sources'] === 'payload'), 'variableID');
        };
        $left = ['friendly_name' => 'left', 'ieee_address' => '0x000000000000000a', 'supports_ota' => true];
        $right = ['friendly_name' => 'right', 'ieee_address' => '0x000000000000000b', 'supports_ota' => false];
        $this->assertEqualsCanonicalizing([$variables[0], $variables[2]], $check([$left, $right], 0));
        $left['supports_ota'] = false;
        $right['supports_ota'] = true;
        $this->assertEqualsCanonicalizing([$variables[1], $variables[2]], $check([$left, $right], 0));
        $this->assertSame([$variables[2]], $check([], 0));
        $check([$left, $right, ['supports_ota' => true] + $left], 1);
        $check([['friendly_name' => 'renamed'] + $left, $right], 1);
        $check([$left, ['ieee_address' => $left['ieee_address']] + $right], 2);
        $check([['friendly_name' => 'right'] + $left, ['friendly_name' => 'left'] + $right], 2);
    }

    public function testMaintenanceUsesOnlyTheOwningBridgeAndKeepsLocalChecksIndependent(): void
    {
        $gateway = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $second = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $bridge = $this->createBridge('lab');
        $bridgeID = (new ReflectionProperty($bridge, 'InstanceID'))->getValue($bridge);
        $options = (new ReflectionMethod($bridge, 'GetStaleVariableCleanupOptions'))->getClosure($bridge);
        IPS_ConnectInstance($bridgeID, $gateway);
        $group = $this->createRecorder(self::GROUP, PerformanceGroup::class);
        IPS_ConnectInstance($group->id(), $gateway);
        $group->lastPayload = ['state' => 'ON'];
        $this->assertNull($options()['otaIndex']);

        $bridge->ReceiveData(json_encode([
            'Topic'   => 'lab/bridge/devices',
            'Payload' => bin2hex('[{"friendly_name":"sensor","supports_ota":true}]')
        ]));
        $bridge->groupReads = $bridge->requests = 0;
        $current = $options();
        $this->assertNotNull($current['otaIndex']);
        $scan = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::Scan($current);
        $this->assertSame(1, $scan['instanceCount']);
        $this->assertSame([], $scan['errors']);
        $this->assertSame(0, $bridge->requests);
        $this->assertSame(0, $bridge->groupReads);
        $this->assertSame($scan, \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::ScanInstance($group->id(), $current));
        $this->assertSame(1, $bridge->requests);

        IPS_ConnectInstance($bridgeID, $second);
        IPS_ConnectInstance($group->id(), $second);
        $this->assertSame([$group->id()], $options()['instanceIDs']);
        $this->assertNull($options()['otaIndex']);
        foreach ([$bridgeID, $group->id()] as $id) {
            IPS_DisconnectInstance($id);
            IPS_SetProperty($id, 'MQTTBaseTopic', 'other');
            IPS_ApplyChanges($id);
            IPS_ConnectInstance($id, $gateway);
        }
        $this->assertSame([$group->id()], $options()['instanceIDs']);
        $this->assertNull($options()['otaIndex']);
    }

    public function testFormSeparatesGatewaysAndReleasesNetworkDataAfterFailure(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $id = (new ReflectionProperty($device, 'InstanceID'))->getValue($device);
        $scope = (new ReflectionMethod($device, 'WithDeviceFormData'))->getClosure($device);
        $ota = (new ReflectionMethod($device, 'ReadBridgeCachedDeviceSupportsOTA'))->getClosure($device);
        $this->assertNull($ota());
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        $other = $this->createBridge('lab');
        $other->network = '[{"friendly_name":"demo","supports_ota":false}]';
        $bridge = $this->createBridge('lab');
        $bridge->network = '[{"friendly_name":"demo","supports_ota":true}]';
        IPS_ConnectInstance((new ReflectionProperty($bridge, 'InstanceID'))->getValue($bridge), $gateway);
        try {
            $scope(function () use ($id, $gateway, $ota, $scope): string
            {
                $this->assertFalse($ota());
                IPS_ConnectInstance($id, $gateway);
                $this->assertTrue($ota());
                $scope(fn (): string => json_encode($ota()));
                $this->assertTrue($ota());
                throw new RuntimeException('cancel');
            });
            $this->fail('Exception swallowed');
        } catch (RuntimeException $error) {
            $this->assertSame('cancel', $error->getMessage());
        }
        $this->assertSame(1, $other->requests);
        $this->assertSame(2, $bridge->requests);
        $bridge->network = '[]';
        $this->assertNull($ota());
        $this->assertSame(3, $bridge->requests);
    }

    public function testExistingSpecialVariableStillReportsMissingTranslations(): void
    {
        $device = $this->createRecorder(self::DEVICE, PerformanceDevice::class);
        $device->ReceiveData($this->frame(['last_seen' => 1750000000000]));
        $scope = (new ReflectionMethod($device, 'WithTranslationCache'))->getClosure($device);
        $cache = new ReflectionProperty(\Zigbee2MQTT\ModulBase::class, 'translationCache');
        $device->missingTranslations = [];
        $scope(function () use ($device, $cache): void
        {
            $cache->setValue($device, ['locale_z2m.json' => []]);
            $device->ReceiveData($this->frame(['last_seen' => 1750000000000]));
            $this->assertContains(['label' => 'Last Seen'], $device->missingTranslations);
        });
        $this->assertNull($cache->getValue($device));
        $device->missingTranslations = [];
        $device->ReceiveData($this->frame(['last_seen' => 1750000000000]));
        $this->assertNotContains(['label' => 'Last Seen'], $device->missingTranslations);
    }

    private function createBridge(string $base): PerformanceBridge
    {
        $id = IPS\ObjectManager::registerObject(1);
        $module = IPS\ModuleLoader::getModule('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS\InstanceManager::createInstance($id, array_replace($module, ['Class' => PerformanceBridge::class]));
        IPS_SetProperty($id, 'MQTTBaseTopic', $base);
        IPS_ApplyChanges($id);
        return IPS\InstanceManager::getInstanceInterface($id);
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
