<?php

declare(strict_types=1);

include_once __DIR__ . '/DumpInclude.php';

/**
 * Prüft Expose-Zuordnung, Variablenverarbeitung und Darstellungsverhalten von Geräten.
 */
class DevicesTest extends DumpInclude
{
    public function testRequestSuffixUsesOnlyCorrelatedDeviceTopics(): void
    {
        $device = $this->createTransactionDevice('Room/request');
        $this->assertSame('ok', $device->RequestSet(['state' => 'ON'], 100)['status']);
        $this->assertTrue($device->Command('request/get', '{"state":""}'));
        $this->assertSame('error', $device->RequestSet(['brightness' => 80], 100)['status']);
        $this->assertSame('invalid', @$device->RequestSet(['transaction' => 'property'])['status']);
        $this->assertFalse(@$device->SendSetCommand(['state' => 'OFF']));
        $device->mode = 'timeout';
        $this->assertSame('unconfirmed', $device->RequestSet(['state' => 'TOGGLE'], 20)['status']);
        $this->assertSame('unavailable', @$device->RequestGet(['state' => ''], 100)['status']);
        $this->assertFalse(@$device->Command('request/set', '{"state":"OFF"}'));
        $this->assertSame([
            'home/z2m/Room/request/request/get',
            'home/z2m/Room/request/request/set',
            'home/z2m/Room/request/request/get',
            'home/z2m/Room/request/request/set',
            'home/z2m/Room/request/request/set',
            'home/z2m/Room/request/request/get'
        ], array_column($device->published, 0));
        $this->assertSame(['transaction'], array_keys($device->published[5][1]));
    }

    public function testEmbeddedCommandSegmentsRemainInvalidEvenForConfirmedRequests(): void
    {
        foreach (['Room/get', 'Room/set/Lamp', 'Room/get/request', 'Room/set/request'] as $name) {
            $device = $this->createTransactionDevice($name);
            $this->assertSame('invalid', @$device->RequestSet(['state' => 'ON'])['status']);
            $this->assertSame('invalid', @$device->RequestGet(['state' => ''])['status']);
            $this->assertSame([], $device->published);
        }
    }

    public function testDeviceTransactionsRequireTheMatchingResponseAndFallBackOnlyBeforeSending(): void
    {
        $device = $this->createTransactionDevice('Room/request/Lamp');
        $result = $device->RequestSet(['brightness' => 80], 100);
        $this->assertSame('error', $result['status']);
        $this->assertSame(['brightness' => 'Rejected'], $result['error_details']);
        $this->assertSame('ok', $device->RequestGet(['state' => ''], 100)['status']);
        $this->assertSame('sent', $device->RequestSet(['transaction' => 'device value'], 100)['status']);
        $device->mode = 'timeout';
        $this->assertSame('unconfirmed', $device->RequestSet(['state' => 'TOGGLE'], 20)['status']);
        $device->mode = 'legacy';
        $this->assertSame('sent', $device->RequestSet(['state' => 'TOGGLE'], 100)['status']);
        $this->assertSame('sent', $device->RequestGet(['state' => ''], 100)['status']);
        $this->assertTrue($device->Command('request/get', '{"state":""}'));
        $this->assertSame([
            'home/z2m/Room/request/Lamp/request/get',
            'home/z2m/Room/request/Lamp/request/set',
            'home/z2m/Room/request/Lamp/request/get',
            'home/z2m/Room/request/Lamp/set',
            'home/z2m/Room/request/Lamp/request/set',
            'home/z2m/Room/request/Lamp/request/get',
            'home/z2m/Room/request/Lamp/set',
            'home/z2m/Room/request/Lamp/get',
            'home/z2m/Room/request/Lamp/get'
        ], array_column($device->published, 0));
        $this->assertSame(['transaction' => 'device value'], $device->published[3][1]);
        $this->assertSame(['state' => 'TOGGLE'], $device->published[6][1]);
    }

    public function testDeviceAndGroupAvailabilityAcceptsLegacyAndJsonStates(): void
    {
        foreach (['{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}'] as $moduleID) {
            $id = IPS_CreateInstance($moduleID);
            IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'house/z2m', 'MQTTTopic' => 'Test/Sensor']));
            IPS_ApplyChanges($id);
            $instance = IPS\InstanceManager::getInstanceInterface($id);
            $instance->BUFFER_MQTT_SUSPENDED = false;
            (new \ReflectionMethod($instance, 'SetStatus'))->invoke($instance, IS_ACTIVE);
            $method = new \ReflectionMethod($instance, 'validateAndParseMessage');
            foreach (['online' => true, 'offline' => false] as $state => $expected) {
                foreach ([$state, json_encode(['state' => $state])] as $raw) {
                    $frame = json_encode(['Topic' => 'house/z2m/Test/Sensor/availability', 'Payload' => bin2hex($raw)]);
                    $this->assertSame([['Test', 'Sensor', 'availability'], ['state' => $state]], $method->invoke($instance, $frame));
                    $instance->ReceiveData($frame);
                    $this->assertSame($expected, GetValue(IPS_GetObjectIDByIdent('device_status', $id)));
                }
                $this->assertSame([false, false], $method->invoke($instance, json_encode([
                    'Topic' => 'house/z2m/Test/Sensor', 'Payload' => bin2hex($state)
                ])));
            }
        }
    }

    public function testDeviceAndGroupRejectScalarAndMalformedPayloads(): void
    {
        foreach (['{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}', '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}'] as $moduleID) {
            $id = IPS_CreateInstance($moduleID);
            IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt', 'MQTTTopic' => 'Test/Sensor']));
            IPS_ApplyChanges($id);
            $instance = IPS\InstanceManager::getInstanceInterface($id);
            $method = new \ReflectionMethod($instance, 'validateAndParseMessage');
            foreach (['42', 'true', '"text"', 'null', '{broken'] as $payload) {
                foreach (['', '/availability'] as $suffix) {
                    $this->assertSame([false, false], $method->invoke($instance, json_encode([
                        'Topic'   => 'zigbee2mqtt/Test/Sensor' . $suffix,
                        'Payload' => bin2hex($payload)
                    ])));
                }
            }
            $this->assertSame([['Test', 'Sensor', 'availability'], null], $method->invoke($instance, json_encode([
                'Topic' => 'zigbee2mqtt/Test/Sensor/availability', 'Payload' => ''
            ])));
        }
    }

    public function testReceiveDataIgnoresIncompleteMqttFrames(): void
    {
        $deviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetConfiguration($deviceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Kitchen/Sensor'
        ]));
        IPS_ApplyChanges($deviceID);
        $device = IPS\InstanceManager::getInstanceInterface($deviceID);

        $validationMethod = new ReflectionMethod($device, 'validateAndParseMessage');
        $this->assertSame(
            [false, false],
            $validationMethod->invoke($device, json_encode(['Topic' => 'zigbee2mqtt/Kitchen/Sensor']))
        );
        $this->assertSame(
            [false, false],
            $validationMethod->invoke($device, json_encode([
                'Topic'   => 'zigbee2mqtt/Kitchen/Sensor',
                'Payload' => []
            ]))
        );
        $this->assertSame(
            [false, false],
            $validationMethod->invoke($device, json_encode([
                'Topic'   => [],
                'Payload' => bin2hex('{}')
            ]))
        );
    }

    public function testSuccessfulLocalStaleVariableDeletionDoesNotShowMessage(): void
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $variableID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($variableID, $instanceID);
        IPS_SetIdent($variableID, 'stale_test_variable');
        $device = $this->createVariableMaintenanceTestDouble($instanceID, $variableID);
        IPS\InstanceManager::getInstanceInterface($instanceID)->lastPayload = ['level' => 0];
        $device->lastPayload = ['level' => 0];

        $device->RequestAction('ConfirmDeleteLocalStaleVariable', true);
        $this->assertFalse(IPS_VariableExists($variableID), json_encode($device->updatedFields));
        $this->assertArrayNotHasKey('LocalStaleVariableMessage', $device->updatedFields);
    }

    public function testPendingLocalDeletionCannotSurviveEmptyPayload(): void
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $variableID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($variableID, $instanceID);
        IPS_SetIdent($variableID, 'stale_test_variable');
        $device = $this->createVariableMaintenanceTestDouble($instanceID, $variableID);
        $device->RequestAction('ConfirmDeleteLocalStaleVariable', true);
        $this->assertTrue(IPS_VariableExists($variableID));
        $this->assertStringContainsString('MQTT', $device->updatedFields['LocalStaleVariableMessageText']['caption']);
    }

    public function testFailedLocalStaleVariableDeletionStillShowsMessage(): void
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $missingVariableID = 999999;
        $device = $this->createVariableMaintenanceTestDouble($instanceID, $missingVariableID);

        $device->RequestAction('ConfirmDeleteLocalStaleVariable', true);
        $this->assertTrue($device->updatedFields['LocalStaleVariableMessage']['visible']);
        $this->assertSame('Variable wurde nicht gelöscht.', $device->updatedFields['LocalStaleVariableMessageTitle']['caption']);
    }

    public function testDynamicVariableMaintenanceValuesUseGlobalTranslations(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = IPS\InstanceManager::getInstanceInterface($iid);

        $this->assertSame('Ja', $device->Translate('Yes'));
        $this->assertSame('Nein', $device->Translate('No'));
        $this->assertSame('Geschützt', $device->Translate('Protected'));
        $this->assertSame('Löschen', $device->Translate('Delete'));
    }

    public function testIndicatorModeUsesGermanCaptions(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $feature = [
            'type'     => 'enum',
            'property' => 'indicator_mode',
            'access'   => 7,
            'values'   => ['off', 'off/on', 'on/off', 'on']
        ];
        (new \ReflectionMethod($device, 'registerVariable'))->invoke($device, $feature);

        $id = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'indicator_mode');
        $options = json_decode(IPS_GetVariable($id)['VariablePresentation']['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['off' => 'Aus', 'off/on' => 'Aus/An', 'on/off' => 'An/Aus', 'on' => 'An'],
            array_column($options, 'Caption', 'Value')
        );
    }

    public function testAvailabilityRegistersOnlineOfflineOptionsAcceptedByValuePresentation(): void
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetConfiguration($instanceID, json_encode([
            'MQTTBaseTopic' => 'zigbee2mqtt',
            'MQTTTopic'     => 'Test/Availability'
        ]));
        IPS_ApplyChanges($instanceID);

        $device = IPS\InstanceManager::getInstanceInterface($instanceID);
        $device->BUFFER_MQTT_SUSPENDED = false;
        $device->ReceiveData(self::buildMqttRequest('zigbee2mqtt/Test/Availability/availability', ['state' => 'online']));

        $variableID = IPS_GetObjectIDByIdent('device_status', $instanceID);
        $this->assertNotFalse($variableID);
        $this->assertTrue(GetValue($variableID));
        $presentation = IPS_GetVariable($variableID)['VariablePresentation'];
        $options = json_decode($presentation['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            [
                'Value'       => false,
                'Caption'     => 'Offline',
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => true,
                'ColorValue'  => 0xFF0000
            ],
            [
                'Value'       => true,
                'Caption'     => 'Online',
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => true,
                'ColorValue'  => 0x00FF00
            ]
        ], $options);
    }

    public function testDeviceConfigurationFormContainsOwnerScopedVariableMaintenance(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $form = json_decode(IPS_GetConfigurationForm($iid), true);

        $this->assertNotNull($this->findFormItemByName($form, 'LocalVariableMaintenance'));
        $this->assertNotNull($this->findFormItemByName($form, 'LocalStaleVariableClearCandidates'));
        $this->assertNotNull($this->findFormItemByName($form, 'LocalStaleVariableDeleteWarning'));

        $expertTools = array_values(array_filter(
            $form['actions'],
            static fn (array $item): bool => ($item['caption'] ?? '') === 'Expert tools'
        ))[0];
        $expertItemKeys = array_map(
            static fn (array $item): string => (string) ($item['name'] ?? $item['type'] ?? ''),
            $expertTools['items']
        );

        $this->assertArrayNotHasKey('width', $expertTools);
        $this->assertSame(
            ['AdvancedDeviceRemovalSettings', 'LocalVariableMaintenance'],
            array_values(array_intersect(
                $expertItemKeys,
                ['AdvancedDeviceRemovalSettings', 'LocalVariableMaintenance']
            ))
        );
        $this->assertNotContains('TestCenter', $expertItemKeys);
        $this->assertSame(
            1,
            count(array_filter(
                $form['actions'],
                static fn (array $item): bool => ($item['type'] ?? '') === 'TestCenter'
            ))
        );
    }

    public function testDeviceInformationRefreshIsTopLevelAction(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Device/form.json'), true);

        $this->assertSame('RefreshDeviceInfoButton', $form['elements'][2]['name']);
        $this->assertSame('Refresh device information', $form['elements'][2]['caption']);
    }

    public function testPersistedDeviceIconIsMigratedToSharedFileCache(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $model = 'Icon cache test ' . $iid;
        $imageRaw = $this->getMinimalPng();
        $dataUri = 'data:image/png;base64,' . base64_encode($imageRaw);
        $cacheFile = rtrim(IPS_GetKernelDir(), '\\/')
            . DIRECTORY_SEPARATOR . 'user'
            . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT'
            . DIRECTORY_SEPARATOR . 'icons'
            . DIRECTORY_SEPARATOR . hash('sha256', $model) . '.png';

        $this->writeStubAttributeString($iid, 'Model', $model);
        $this->writeStubAttributeString($iid, 'Icon', $dataUri);

        IPS_ApplyChanges($iid);

        $this->assertSame('', $this->readStubAttributeString($iid, 'Icon'));
        $this->assertFileExists($cacheFile);
        $this->assertSame($imageRaw, file_get_contents($cacheFile));

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $deviceImage = $this->findFormItemByName($form, 'DeviceImage');
        $this->assertNotNull($deviceImage);
        $this->assertSame($dataUri, $deviceImage['image']);

        @unlink($cacheFile);
    }

    public function testDeviceIconValidationRejectsInvalidAndOversizedContent(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $method = new ReflectionMethod($device, 'IsValidDeviceIcon');
        $reflection = new ReflectionClass($device);

        $this->assertSame(5, $reflection->getConstant('ICON_DOWNLOAD_TIMEOUT_SECONDS'));
        $this->assertSame(2 * 1024 * 1024, $reflection->getConstant('ICON_DOWNLOAD_MAX_BYTES'));
        $this->assertTrue($method->invoke($device, $this->getMinimalPng()));
        $this->assertFalse($method->invoke($device, '<html>Not an image</html>'));
        $this->assertFalse($method->invoke($device, "\x89PNG\r\n\x1a\n" . str_repeat('x', (2 * 1024 * 1024) + 1)));
    }

    public function testDeviceIconChecksWebpSignatureLengthAndDimensions(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $method = new ReflectionMethod($device, 'IsValidDeviceIcon');
        $webp = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA', true);
        $this->assertTrue($method->invoke($device, $webp));
        $this->assertFalse($method->invoke($device, substr($webp, 0, -1)));
        $this->assertFalse($method->invoke($device, substr_replace($webp, 'FAKE', 8, 4)));
        $this->assertFalse($method->invoke($device, substr_replace($webp, pack('v', 4097), 26, 2)));
        $this->assertFalse($method->invoke($device, $webp . '<html>'));
    }

    public function testInvalidPersistedDeviceIconIsNotMigratedToSharedFileCache(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $model = 'Invalid icon cache test ' . $iid;
        $dataUri = 'data:image/png;base64,' . base64_encode('not-a-png');
        $cacheFile = rtrim(IPS_GetKernelDir(), '\\/')
            . DIRECTORY_SEPARATOR . 'user'
            . DIRECTORY_SEPARATOR . 'IPSZigbee2MQTT'
            . DIRECTORY_SEPARATOR . 'icons'
            . DIRECTORY_SEPARATOR . hash('sha256', $model) . '.png';

        $this->writeStubAttributeString($iid, 'Model', $model);
        $this->writeStubAttributeString($iid, 'Icon', $dataUri);

        IPS_ApplyChanges($iid);

        $this->assertSame($dataUri, $this->readStubAttributeString($iid, 'Icon'));
        $this->assertFileDoesNotExist($cacheFile);
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $method = new ReflectionMethod($device, 'ReadDeviceIconForForm');
        $this->assertSame('', $method->invoke($device));
    }

    public function testTRV06()
    {
        [$iid,$Debug] = $this->createTestInstance('TRV06.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        // schedule_* Variablen fehlen in $Debug['Childs'] Neues Z2M_Debug benötigt
        $OffsetDebugChild = +7;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $scheduleTuesdayID = IPS_GetObjectIDByIdent('schedule_tuesday', $iid);
        $this->assertNotFalse($scheduleTuesdayID);
        $scheduleTuesdayVariable = IPS_GetVariable($scheduleTuesdayID);
        $this->assertSame('', $scheduleTuesdayVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_INPUT, $scheduleTuesdayVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertTrue($scheduleTuesdayVariable['VariablePresentation']['MULTILINE'] ?? false);

        $demandID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($demandID, $iid);
        IPS_SetIdent($demandID, 'pi_heating_demand');
        IPS_SetName($demandID, 'PI Heating demand');
        SetValue($demandID, 0.0);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"heating"', $html);
        $this->assertStringContainsString('current_heating_setpoint', $html);
        $this->assertStringContainsString('occupied_heating_setpoint', $html);
    }

    public function test701721()
    {
        [$iid,$Debug] = $this->createTestInstance('701721.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        // schedule_* Variablen fehlen in $Debug['Childs'] Neues Z2M_Debug benötigt
        $OffsetDebugChild = 0;
        //$Debug['Childs'] ist leider unvollständig. Neues Z2M_Debug benötigt
        //$this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug ('.count($Debug['Childs']).') und Erzeugte Variablen ('.count(IPS_GetChildrenIDs($iid)).') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"heating"', $html);
        $this->assertStringContainsString('"presets":[18,20,22]', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $status = $this->findFormItemByName($form, 'VisualizationStatus');
        $this->assertNotNull($status);
        $this->assertStringContainsString('Aktive Visualisierung:', $status['caption']);
        $this->assertStringContainsString('Heizungs-Kachel', $status['caption']);
        $this->assertFormItemVisible($form, 'DisableHeatingTile');
        $this->assertFormItemVisible($form, 'HeatingTilePresetSettings');
        $this->assertFormItemVisible($form, 'HeatingTilePreset1');
        $this->assertFormItemVisible($form, 'HeatingTilePreset2');
        $this->assertFormItemVisible($form, 'HeatingTilePreset3');

        IPS_SetProperty($iid, 'HeatingTilePreset1', 16.0);
        IPS_SetProperty($iid, 'HeatingTilePreset2', 19.5);
        IPS_SetProperty($iid, 'HeatingTilePreset3', 21.0);
        IPS_ApplyChanges($iid);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"presets":[16,19.5,21]', $html);
    }

    public function testTS130F()
    {
        [$iid,$Debug] = $this->createTestInstance('TS130F.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertSame('', $html);

        $positionID = IPS_GetObjectIDByIdent('position', $iid);
        $this->assertNotFalse($positionID);
        $variable = IPS_GetVariable($positionID);
        $this->assertSame('', $variable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_SHUTTER, $variable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(VARIABLETYPE_INTEGER, $variable['VariableType']);
        $this->assertSame(100, $variable['VariablePresentation']['OPEN_OUTSIDE_VALUE'] ?? null);
        $this->assertSame(0, $variable['VariablePresentation']['CLOSE_INSIDE_VALUE'] ?? null);

        IPS_SetVariableCustomPresentation($positionID, [
            'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
            'MIN'          => 10,
            'MAX'          => 90
        ]);
        IPS_ApplyChanges($iid);

        $variable = IPS_GetVariable($positionID);
        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $variable['VariableCustomPresentation']['PRESENTATION'] ?? null);
        $this->assertSame(10, $variable['VariableCustomPresentation']['MIN'] ?? null);
        $this->assertSame(90, $variable['VariableCustomPresentation']['MAX'] ?? null);

        $variable = IPS_GetVariable($positionID);
        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $variable['VariableCustomPresentation']['PRESENTATION'] ?? null);
        $this->assertSame(10, $variable['VariableCustomPresentation']['MIN'] ?? null);
        $this->assertSame(90, $variable['VariableCustomPresentation']['MAX'] ?? null);
    }

    public function testCoverStateActionKeepsEnumValue(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $stateID = $device->registerStringVariableForTest('state');
        $device->setExposesForTest([
            [
                'type'     => 'cover',
                'features' => [
                    [
                        'name'     => 'state',
                        'access'   => 2,
                        'type'     => 'enum',
                        'property' => 'state',
                        'values'   => ['OPEN', 'CLOSE', 'STOP']
                    ]
                ]
            ]
        ]);

        $device->RequestAction('state', 'OPEN');
        $this->assertSame('/Wohnbereich/Beschattung/Terrassenfenster/set', $device->sentTopic);
        $this->assertSame(['state' => 'OPEN'], $device->sentPayload);
        $this->assertSame('OPEN', GetValue($stateID));

        $device->RequestAction('state', 'STOP');
        $this->assertSame(['state' => 'STOP'], $device->sentPayload);
        $this->assertSame('STOP', GetValue($stateID));

        $device->sentPayload = [];
        $device->RequestAction('state', 'UNKNOWN');
        $this->assertSame([], $device->sentPayload);
        $this->assertSame('STOP', GetValue($stateID));
    }

    public function testLanguageNeutralNumericValuesAreNotReportedAsMissingTranslations(): void
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = new class($instanceID) extends Zigbee2MQTTDevice {
            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }
        };
        $device->Create();

        $method = new ReflectionMethod($device, 'isLanguageNeutralTranslationValue');

        foreach (['1', '1x', '2x', '3.5', '4,5'] as $value) {
            $this->assertTrue($method->invoke($device, $value, 'value'));
        }
        $this->assertFalse($method->invoke($device, '1x', 'label'));
        $this->assertFalse($method->invoke($device, 'Double Pulse', 'value'));
    }

    public function testMissingEnumValueTranslationIsReportedAndOfferedInDeviceForm(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $interface->ReceiveData(self::buildMqttRequest($topic, [
            'exposes' => [
                [
                    'name'     => 'mode',
                    'label'    => 'Mode',
                    'access'   => 7,
                    'type'     => 'enum',
                    'property' => 'mode',
                    'values'   => ['missing_translation_probe']
                ]
            ],
            'mode' => 'missing_translation_probe'
        ]));

        $missingTranslations = self::getExportDebugData($iid)['missingTranslations'];
        $this->assertContains(
            ['value' => 'Missing Translation Probe'],
            $missingTranslations,
            'Collected translations: ' . var_export($missingTranslations, true)
        );

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'ShowMissingTranslationsButton');
    }

    public function testUpdateInfoShowsReadablePopupOnFailure(): void
    {
        $device = new class(990006) extends Zigbee2MQTTDevice {
            public array $updatedFields = [];
            public bool $updateDeviceInfoCalled = false;

            protected function UpdateDeviceInfo(): bool
            {
                $this->updateDeviceInfoCalled = true;
                return false;
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }
        };
        $device->Create();

        $device->RequestAction('UpdateInfo', true);

        $this->assertTrue($device->updateDeviceInfoCalled);
        $this->assertSame(true, $device->updatedFields['DeviceInfoRequestError']['visible']);
    }

    public function testUpdateInfoShowsReadablePopupOnSuccess(): void
    {
        $device = new class(990007) extends Zigbee2MQTTDevice {
            public array $updatedFields = [];
            public bool $updateDeviceInfoCalled = false;

            protected function UpdateDeviceInfo(): bool
            {
                $this->updateDeviceInfoCalled = true;
                return true;
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }
        };
        $device->Create();

        $device->RequestAction('UpdateInfo', true);

        $this->assertTrue($device->updateDeviceInfoCalled);
        $this->assertSame(true, $device->updatedFields['DeviceInfoRequestSuccess']['visible']);
        $this->assertArrayNotHasKey('DeviceInfoRequestError', $device->updatedFields);
    }

    public function testDetectedIEEEIsOnlyInsertedIntoFormUntilUserApplies(): void
    {
        $device = new class(990008) extends Zigbee2MQTTDevice {
            public array $updatedFields = [];

            protected function LoadDeviceInfo(): array
            {
                return [
                    'ieeeAddr' => '0x00124b0000000001',
                    'exposes'  => []
                ];
            }

            protected function mapExposesToVariables(array $exposes): void
            {
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }
        };
        $device->Create();

        $device->RequestAction('UpdateInfo', true);

        $this->assertSame('', $device->GetProperty('IEEE'));
        $this->assertSame('0x00124b0000000001', $device->updatedFields['IEEE']['value']);
        $this->assertSame(true, $device->updatedFields['DeviceInfoRequestSuccess']['visible']);
    }

    public function testDeviceDoesNotProgrammaticallyPersistDetectedIEEE(): void
    {
        $source = file_get_contents(__DIR__ . '/../Device/module.php');
        $this->assertStringNotContainsString('IPS_SetProperty(', $source);
        $this->assertStringNotContainsString('IPS_ApplyChanges(', $source);
        $this->assertStringNotContainsString('PendingIEEE', $source);
    }

    public function testDeviceMaintenanceIsShownForConfiguredDevice(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');

        $form = json_decode(IPS_GetConfigurationForm($iid), true);

        $this->assertFormItemVisible($form, 'AdvancedDeviceSettings');
        $this->assertFormItemVisible($form, 'DeviceMaintenanceSettings');
        $this->assertFormItemVisible($form, 'AdvancedDeviceRemovalSettings');
    }

    public function testDeviceInterviewRequiresConfirmationAndUsesLongMaintenanceTimeout(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();

        $device->RequestAction('RequestDeviceInterview', true);

        $this->assertSame(true, $device->updatedFields['DeviceInterviewWarning']['visible']);
        $this->assertSame('', $device->sentTopic);

        $device->bridgeFunctionResult = true;
        $device->RequestAction('ConfirmDeviceInterview', true);

        $this->assertSame(false, $device->updatedFields['DeviceInterviewWarning']['visible']);
        $this->assertSame('InterviewDevice', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten'], $device->calledBridgeArguments);
        $this->assertSame(true, $device->updatedFields['DeviceMaintenanceMessage']['visible']);
        $this->assertSame('Device interview successful', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);
    }

    public function testDeviceConfigureShowsReadableZigbee2MQTTError(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = false;

        $device->RequestAction('ConfirmDeviceConfigure', true);

        $this->assertSame('ConfigureDevice', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten'], $device->calledBridgeArguments);
        $this->assertSame('Device configuration failed', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);
        $this->assertStringContainsString(
            'Zigbee2MQTT did not complete the request.',
            $device->updatedFields['DeviceMaintenanceMessageText']['caption']
        );
    }

    public function testDeviceRemovalRequiresConfirmationAndUsesSelectedMode(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = true;

        $device->RequestAction('RequestDeviceRemoval', true);
        $this->assertSame(true, $device->updatedFields['DeviceRemovalWarning']['visible']);

        $device->RequestAction('ConfirmDeviceRemoval', true);
        $this->assertSame(false, $device->updatedFields['DeviceRemovalWarning']['visible']);
        $this->assertSame('RemoveDevice', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten', false, false], $device->calledBridgeArguments);
        $this->assertSame('Device removed', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);

        $device->RequestAction('RequestForceDeviceRemoval', true);
        $this->assertSame(true, $device->updatedFields['ForceDeviceRemovalWarning']['visible']);

        $device->RequestAction('ConfirmForceDeviceRemoval', true);
        $this->assertSame(false, $device->updatedFields['ForceDeviceRemovalWarning']['visible']);
        $this->assertSame('RemoveDevice', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten', true, false], $device->calledBridgeArguments);
        $this->assertSame('Device force removed', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);

        $device->RequestAction('RequestBlockDeviceRemoval', true);
        $this->assertSame(true, $device->updatedFields['BlockDeviceRemovalWarning']['visible']);

        $device->RequestAction('ConfirmBlockDeviceRemoval', true);
        $this->assertSame(false, $device->updatedFields['BlockDeviceRemovalWarning']['visible']);
        $this->assertSame('RemoveDevice', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten', false, true], $device->calledBridgeArguments);
        $this->assertSame('Device removed and blocked', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);
    }

    public function testDeviceRemovalShowsReadableZigbee2MQTTError(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = false;

        $device->RequestAction('ConfirmDeviceRemoval', true);

        $this->assertSame('Device removal failed', $device->updatedFields['DeviceMaintenanceMessageTitle']['caption']);
        $this->assertStringContainsString(
            'Zigbee2MQTT did not remove the device.',
            $device->updatedFields['DeviceMaintenanceMessageText']['caption']
        );
    }

    public function testConverterReleaseAm43ReportsMovementIndependentlyOfPosition(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $this->receiveActionTestPayload($device, ['exposes' => [
            ['type' => 'cover', 'features' => [['type' => 'numeric', 'property' => 'position', 'access' => 3, 'unit' => '%']]],
            ['type' => 'enum', 'property' => 'moving', 'access' => 1, 'values' => ['UP', 'STOP', 'DOWN']]
        ], 'position' => 40]);
        $position = $device->variableIDForTest('position');
        foreach (['UP', 'STOP', 'DOWN', 'STOP'] as $movement) {
            $this->receiveActionTestPayload($device, ['moving' => $movement]);
            $moving = $device->variableIDForTest('moving');
            $this->assertSame($movement, GetValue($moving));
            $this->assertFalse(HasAction($moving));
            $this->assertEquals(40, GetValue($position));
        }
        $this->assertSame([], $device->sentPayload);
        $this->assertSame([], $device->missingTranslations);
    }

    public function testConverterReleaseThermostatModesKeepTheirIdsOnExposeUpdate(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $mode = ['type' => 'enum', 'property' => 'programming_operation_mode', 'access' => 7, 'values' => ['setpoint', 'schedule', 'eco']];
        $system = ['type' => 'enum', 'property' => 'system_mode', 'access' => 1, 'values' => ['off', 'heat']];
        $this->receiveActionTestPayload($device, [
            'exposes'                    => [$mode, ['type' => 'climate', 'features' => [$system]]],
            'programming_operation_mode' => 'eco', 'system_mode' => 'off'
        ]);
        $modeID = $device->variableIDForTest('programming_operation_mode');
        $systemID = $device->variableIDForTest('system_mode');
        $mode['values'][] = 'regulator';
        $system['values'] = ['heat'];
        $running = ['type' => 'enum', 'property' => 'running_state', 'access' => 1, 'values' => ['idle', 'heat']];
        $this->receiveActionTestPayload($device, [
            'exposes'                    => [$mode, ['type' => 'climate', 'features' => [$system, $running]]],
            'programming_operation_mode' => 'regulator', 'system_mode' => 'heat', 'running_state' => 'idle'
        ]);
        foreach ([$modeID => $mode, $systemID => $system, $device->variableIDForTest('running_state') => $running] as $id => $feature) {
            $this->assertSame($id, $device->variableIDForTest($feature['property']));
            $options = IPS_GetVariable($id)['VariablePresentation']['OPTIONS'];
            $this->assertSame($feature['values'], array_column(json_decode($options, true), 'Value'));
            $this->assertSame($id === $modeID, HasAction($id));
        }
        $this->assertSame('regulator', GetValue($modeID));
        $this->assertSame('heat', GetValue($systemID));
        $this->assertSame('idle', GetValue($device->variableIDForTest('running_state')));
        $device->RequestAction('programming_operation_mode', 'regulator');
        $this->assertSame(['programming_operation_mode' => 'regulator'], $device->sentPayload);
        $this->assertSame([], $device->missingTranslations);
    }

    public function testTuyaInchingMapsReportedControlAndSendsACompletePair(): void
    {
        $device = $this->createInchingDevice();
        $control = 'inching_control_set__inching_control_1';
        $time = 'inching_control_set__inching_time_1';
        $controlID = $device->variableIDForTest($control);
        $timeID = $device->variableIDForTest($time);
        $this->assertTrue(HasAction($controlID));
        $this->assertTrue(HasAction($timeID));
        foreach (['ENABLE' => true, 'DISABLE' => false] as $mode => $expected) {
            $this->receiveActionTestPayload($device, [
                'inching_control_set' => ['inching_control_1' => $mode, 'inching_time_1' => 45]
            ]);
            $this->assertSame($expected, GetValue($controlID));
            $this->assertSame(45, GetValue($timeID));
            $this->assertSame([], $device->sentPayload);
        }
        $device->RequestAction($control, true);
        $this->assertSame(['inching_control_set' => ['inching_control_1' => 'ENABLE', 'inching_time_1' => 45]], $device->sentPayload);
        $device->RequestAction($time, 65535);
        $this->assertSame(['inching_control_set' => ['inching_control_1' => 'ENABLE', 'inching_time_1' => 65535]], $device->sentPayload);
        $this->assertSame([], $device->missingTranslations);
    }

    public function testInchingUsesTheExposedDurationRangeAndStep(): void
    {
        $device = $this->createInchingDevice(0, 70000, 5);
        $device->RequestAction('inching_control_set__inching_control_1', true);
        foreach ([-5, 6, 70005] as $duration) {
            $device->RequestAction('inching_control_set__inching_time_1', $duration);
            $this->assertSame([], $device->sentPayload);
        }
        foreach ([0, 70000] as $duration) {
            $device->RequestAction('inching_control_set__inching_time_1', $duration);
            $this->assertSame($duration, $device->sentPayload['inching_control_set']['inching_time_1']);
        }
    }

    public function testTuyaInchingWaitsForBothInputsAndRejectsInvalidDurations(): void
    {
        $control = 'inching_control_set__inching_control_1';
        $time = 'inching_control_set__inching_time_1';
        foreach ([[$control => true, $time => 1], [$time => 1, $control => false]] as $inputs) {
            $device = $this->createInchingDevice();
            $first = array_key_first($inputs);
            $second = array_key_last($inputs);
            $device->RequestAction($first, $inputs[$first]);
            $this->assertSame([], $device->sentPayload);
            $this->assertSame(0, IPS_GetVariable($device->variableIDForTest($first))['VariableUpdated']);
            $device->RequestAction($second, $inputs[$second]);
            $this->assertSame(['inching_control_set' => [
                'inching_control_1' => $inputs[$control] ? 'ENABLE' : 'DISABLE', 'inching_time_1' => 1
            ]], $device->sentPayload);
            $device->sentPayload = [];
            foreach ([0, -1, 65536, 1.5, true, 'invalid'] as $duration) {
                $device->RequestAction($time, $duration);
                $this->assertSame([], $device->sentPayload);
            }
            $device->failSend = true;
            $device->RequestAction($time, 15);
            $this->assertSame(1, GetValue($device->variableIDForTest($time)));
        }
    }

    public function testTuyaInchingUsesPendingInputUntilADeviceUpdate(): void
    {
        $control = 'inching_control_set__inching_control_1';
        $time = 'inching_control_set__inching_time_1';
        $device = $this->createInchingDevice();
        $this->receiveActionTestPayload($device, ['inching_control_set' => ['inching_control_1' => 'DISABLE', 'inching_time_1' => 0]]);
        $device->RequestAction($control, true);
        $this->assertSame([], $device->sentPayload);
        $device->RequestAction($time, 12);
        $this->assertSame(['inching_control_set' => ['inching_control_1' => 'ENABLE', 'inching_time_1' => 12]], $device->sentPayload);

        $device = $this->createInchingDevice();
        $this->receiveActionTestPayload($device, ['inching_control_set' => ['inching_control_1' => 'DISABLE']]);
        $device->RequestAction($control, true);
        $this->receiveActionTestPayload($device, ['inching_control_set' => ['inching_control_1' => 'DISABLE', 'inching_time_1' => 15]]);
        $this->assertSame([], $device->sentPayload);
        $device->RequestAction($time, 30);
        $this->assertSame(['inching_control_set' => ['inching_control_1' => 'DISABLE', 'inching_time_1' => 30]], $device->sentPayload);
    }

    public function testTuyaInchingLeavesOtherCompositeCommandsAlone(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([['property' => 'inching_control_set', 'type' => 'composite', 'features' => [
            ['property' => 'inching_control', 'type' => 'binary', 'access' => 3, 'value_on' => true, 'value_off' => false]
        ]]]);
        $device->RequestAction('inching_control_set__inching_control', true);
        $this->assertSame(['inching_control_set' => ['inching_control' => true]], $device->sentPayload);
    }

    public function testLightSwitchUsesSamePowerSymbolForBothStates(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $feature = ['type' => 'binary', 'name' => 'state', 'property' => 'state', 'access' => 7, 'value_on' => 'ON', 'value_off' => 'OFF'];
        $exposes = [['type' => 'light', 'features' => [$feature]]];
        $device->setExposesForTest($exposes);
        (new \ReflectionMethod($device, 'mapExposesToVariables'))->invoke($device, $exposes);
        $id = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'state');
        $presentation = IPS_GetVariable($id)['VariablePresentation'];
        $this->assertSame('power-off', $presentation['ICON_FALSE']);
        $this->assertSame('power-off', $presentation['ICON_TRUE']);
        $this->assertSame(0, $presentation['USAGE_TYPE']);
        $this->assertSame(60, $presentation['GLOW_INTENSITY']);
        $device->RequestAction('state', true);
        $this->assertSame(['state' => 'ON'], $device->sentPayload);
        $device->RequestAction('state', false);
        $this->assertSame(['state' => 'OFF'], $device->sentPayload);
        $boost = (new \ReflectionMethod($device, 'BuildBinaryFeaturePresentation'))->invoke($device, ['type' => 'binary', 'property' => 'heating_boost', 'access' => 3]);
        $this->assertSame('flame', $boost['ICON_TRUE']);
        $this->assertSame('flame', $boost['ICON_FALSE']);
    }

    public function testLightRolesExcludeSettingsRegardlessOfRegistrationOrder(): void
    {
        $state = ['type' => 'binary', 'name' => 'state', 'property' => 'state', 'access' => 7, 'value_on' => 'ON', 'value_off' => 'OFF'];
        $binary = static fn (string $property): array => ['type' => 'binary', 'name' => $property, 'property' => $property, 'access' => 3, 'value_on' => true, 'value_off' => false];
        $exposes = [
            ['type' => 'light', 'features' => [$state]],
            $binary('do_not_disturb'),
            $binary('delayed_power_on_state'),
            ['type' => 'composite', 'property' => 'inching_control_set', 'access' => 3, 'features' => [$binary('inching_control'), $binary('inching_mode')]]
        ];
        foreach ([$exposes, array_reverse($exposes)] as $ordered) {
            $device = $this->createDeviceActionTestDouble();
            $device->setExposesForTest($ordered);
            $mapper = new \ReflectionMethod($device, 'mapExposesToVariables');
            $mapper->invoke($device, $ordered);
            $lookup = new \ReflectionMethod($device, 'GetIDForIdent');
            foreach (['state' => 0, 'do_not_disturb' => 2, 'delayed_power_on_state' => 2, 'inching_control_set__inching_control' => 2, 'inching_control_set__inching_mode' => 2] as $ident => $usage) {
                $id = $lookup->invoke($device, $ident);
                $variable = IPS_GetVariable($id);
                $this->assertSame(VARIABLE_PRESENTATION_SWITCH, $variable['VariablePresentation']['PRESENTATION'] ?? null, $ident);
                $this->assertSame($usage, $variable['VariablePresentation']['USAGE_TYPE'] ?? null, $ident);
                $this->assertNotSame(0, $variable['VariableAction'], $ident);
            }
            $id = $lookup->invoke($device, 'do_not_disturb');
            $custom = ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH, 'USAGE_TYPE' => 1];
            IPS_SetVariableCustomPresentation($id, $custom);
            $mapper->invoke($device, $ordered);
            $this->assertSame($id, $lookup->invoke($device, 'do_not_disturb'));
            $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
            $device->ApplyChanges();
            $this->assertSame(2, IPS_GetVariable($id)['VariablePresentation']['USAGE_TYPE'] ?? null);
            $this->assertSame($custom, IPS_GetVariable($id)['VariableCustomPresentation']);
            $this->assertSame(0, IPS_GetVariable($lookup->invoke($device, 'state'))['VariablePresentation']['USAGE_TYPE'] ?? null);
            $device->RequestAction('state', true);
            $this->assertSame(['state' => 'ON'], $device->sentPayload);
            $device->RequestAction('do_not_disturb', true);
            $this->assertSame(['do_not_disturb' => true], $device->sentPayload);
        }
    }

    public function testLightRolesRespectEndpointsAndRejectStateNamedSettings(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $state = static fn (string $endpoint, int $access): array => ['type' => 'binary', 'name' => 'state', 'property' => 'state_' . $endpoint, 'endpoint' => $endpoint, 'access' => $access, 'value_on' => 'ON', 'value_off' => 'OFF'];
        $exposes = [
            ['type' => 'light', 'endpoint' => 'l1', 'features' => [$state('l1', 7)]],
            ['type' => 'light', 'endpoint' => 'l2', 'features' => [$state('l2', 7)]],
            ['type' => 'light', 'endpoint' => 'l3', 'features' => [$state('l3', 1)]],
            ['type' => 'binary', 'name' => 'state', 'property' => 'state_setting', 'access' => 3, 'value_on' => true, 'value_off' => false]
        ];
        $device->setExposesForTest($exposes);
        (new \ReflectionMethod($device, 'mapExposesToVariables'))->invoke($device, $exposes);
        $lookup = new \ReflectionMethod($device, 'GetIDForIdent');
        foreach (['state_l1', 'state_l2'] as $ident) {
            $this->assertSame(0, IPS_GetVariable($lookup->invoke($device, $ident))['VariablePresentation']['USAGE_TYPE'] ?? null);
        }
        $this->assertSame(2, IPS_GetVariable($lookup->invoke($device, 'state_setting'))['VariablePresentation']['USAGE_TYPE'] ?? null);
        $readonly = IPS_GetVariable($lookup->invoke($device, 'state_l3'));
        $this->assertSame(0, $readonly['VariableAction']);
        $this->assertNotSame(VARIABLE_PRESENTATION_SWITCH, $readonly['VariablePresentation']['PRESENTATION'] ?? null);
    }

    public function testNonLightBinarySwitchKeepsItsExistingRole(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $feature = ['type' => 'binary', 'property' => 'child_lock', 'access' => 3, 'value_on' => true, 'value_off' => false];
        $device->setExposesForTest([$feature]);
        (new \ReflectionMethod($device, 'mapExposesToVariables'))->invoke($device, [$feature]);
        $id = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'child_lock');
        $this->assertSame(0, IPS_GetVariable($id)['VariablePresentation']['USAGE_TYPE'] ?? null);
    }

    public function testIdentifyMigrationPreservesUserSettingsAndOnlyRemovesModuleAction(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $old = $device->registerBooleanVariableForTest('identify');
        SetValue($old, true);
        IPS_SetName($old, 'My identify command');
        IPS_SetVariableCustomAction($old, 12345);
        IPS_SetVariableCustomProfile($old, '~Switch');
        IPS_SetIcon($old, 'lightbulb');
        IPS_SetInfo($old, 'User description');
        IPS_SetPosition($old, 42);
        $oldVariable = IPS_GetVariable($old);
        $oldObject = IPS_GetObject($old);
        $link = IPS_CreateLink();
        IPS_SetLinkTargetID($link, $old);
        $feature = ['type' => 'enum', 'name' => 'identify', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        $device->setExposesForTest([$feature]);
        $register = new \ReflectionMethod($device, 'registerVariable');
        $register->invoke($device, $feature);
        $lookup = new \ReflectionMethod($device, 'GetIDForIdent');
        $new = $lookup->invoke($device, 'identify');
        $this->assertNotSame($old, $new);
        $this->assertTrue(GetValue($old));
        $this->assertSame($old, IPS_GetLink($link)['TargetID']);
        $this->assertSame(VARIABLETYPE_BOOLEAN, IPS_GetVariable($old)['VariableType']);
        $this->assertSame(0, IPS_GetVariable($old)['VariableAction']);
        $this->assertSame(12345, IPS_GetVariable($old)['VariableCustomAction']);
        $this->assertSame($oldVariable['VariableCustomProfile'], IPS_GetVariable($old)['VariableCustomProfile']);
        $this->assertSame($oldVariable['VariablePresentation'], IPS_GetVariable($old)['VariablePresentation']);
        foreach (['ObjectName', 'ObjectIcon', 'ObjectInfo', 'ObjectPosition', 'ObjectIsHidden'] as $field) {
            $this->assertSame($oldObject[$field], IPS_GetObject($old)[$field], $field);
        }
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($new)['VariableType']);
        $this->assertSame('My identify command', IPS_GetName($new));
        $this->assertSame('', $device->sentTopic, 'Migration must not execute identify.');
        $register->invoke($device, $feature);
        $this->assertSame($new, $lookup->invoke($device, 'identify'));
        $this->assertSame($old, IPS_GetLink($link)['TargetID']);
        $alias = IPS_GetObject($old)['ObjectIdent'];
        // Repeated registration must also respect changes made after migration.
        IPS_SetName($old, 'Retained user command');
        IPS_SetHidden($old, true);
        IPS_SetVariableCustomAction($old, 23456);
        $customPresentation = ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH, 'ICON_TRUE' => 'star'];
        IPS_SetVariableCustomPresentation($old, $customPresentation);
        $register->invoke($device, $feature);
        $this->assertSame('Retained user command', IPS_GetName($old));
        $this->assertTrue(IPS_GetObject($old)['ObjectIsHidden']);
        $this->assertSame(23456, IPS_GetVariable($old)['VariableCustomAction']);
        $this->assertSame($customPresentation, IPS_GetVariable($old)['VariableCustomPresentation']);
        $handler = new \ReflectionMethod($device, 'handleVariableRequestAction');
        foreach ([[$alias, true], ['identify', true], ['identify', false], ['identify', 'invalid']] as [$ident, $value]) {
            $this->assertFalse($handler->invoke($device, $ident, $value));
            $this->assertSame('', $device->sentTopic);
        }
        $device->RequestAction('identify', 'identify');
        $this->assertSame(['identify' => 'identify'], $device->sentPayload);
    }

    public function testIdentifyMigrationResumesAfterRegistrationFailure(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $old = $device->registerBooleanVariableForTest('identify');
        $feature = ['type' => 'enum', 'name' => 'identify', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        $device->setExposesForTest([$feature]);
        $register = new \ReflectionMethod($device, 'registerVariable');
        $device->failIdentifyRegistration = true;
        try {
            $register->invoke($device, $feature);
            $this->fail('Expected registration failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('Simulated identify registration failure', $error->getMessage());
        }
        $this->assertTrue(IPS_VariableExists($old));
        $this->assertSame('', $device->sentTopic);
        $device->failIdentifyRegistration = false;
        $device->ApplyChanges();
        $new = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'identify');
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($new)['VariableType']);
        $this->assertTrue(IPS_VariableExists($old));
        $register->invoke($device, $feature);
        $this->assertSame($new, (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'identify'));
    }

    public function testIdentifyMigrationRejectsUnexpectedTypesWithoutDeletingData(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $old = $device->registerIntegerVariableForTest('identify');
        SetValue($old, 17);
        $feature = ['type' => 'enum', 'name' => 'identify', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        try {
            (new \ReflectionMethod($device, 'registerVariable'))->invoke($device, $feature);
            $this->fail('Unexpected type must be rejected');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Unexpected identify variable type', $error->getMessage());
        }
        $this->assertSame(17, GetValue($old));
        $this->assertSame('identify', IPS_GetObject($old)['ObjectIdent']);
    }

    public function testIdentifyMigrationResumesBeforeLegacyRename(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $old = $device->registerBooleanVariableForTest('identify');
        $feature = ['type' => 'enum', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        (new \ReflectionMethod($device, 'WriteAttributeArray'))->invoke($device, 'IdentifyEnumMigrations', [
            'identify' => ['version' => 1, 'legacyID' => $old, 'alias' => 'z2m_legacy_identify_' . $old, 'name' => 'Identify', 'pending' => true]
        ]);
        (new \ReflectionMethod($device, 'registerVariable'))->invoke($device, $feature);
        $new = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'identify');
        $this->assertNotSame($old, $new);
        $this->assertTrue(IPS_VariableExists($old));
        $this->assertSame(VARIABLETYPE_STRING, IPS_GetVariable($new)['VariableType']);
        $this->assertSame('', $device->sentTopic);
    }

    public function testIdentifyMigrationRejectsAliasCollisionWithoutRenamingLegacyVariable(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $old = $device->registerBooleanVariableForTest('identify');
        $alias = $device->registerStringVariableForTest('z2m_legacy_identify_' . $old);
        $feature = ['type' => 'enum', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        try {
            (new \ReflectionMethod($device, 'registerVariable'))->invoke($device, $feature);
            $this->fail('Alias collision must be rejected');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('alias already exists', $error->getMessage());
        }
        $this->assertSame('identify', IPS_GetObject($old)['ObjectIdent']);
        $this->assertSame('z2m_legacy_identify_' . $old, IPS_GetObject($alias)['ObjectIdent']);
        $this->assertSame('', $device->sentTopic);
    }

    public function testIdentifyEnumCommandDoesNotReplaceLightSwitch(): void
    {
        $state = ['type' => 'binary', 'name' => 'state', 'property' => 'state', 'access' => 7, 'value_on' => 'ON', 'value_off' => 'OFF'];
        $identify = ['type' => 'enum', 'name' => 'identify', 'property' => 'identify', 'access' => 2, 'values' => ['identify']];
        foreach ([[$identify, $state], [$state, $identify]] as $features) {
            $device = $this->createDeviceActionTestDouble();
            $device->setExposesForTest($features);
            $register = new \ReflectionMethod($device, 'registerVariable');
            foreach ($features as $feature) {
                $register->invoke($device, $feature);
            }
            $stateID = (new \ReflectionMethod($device, 'GetIDForIdent'))->invoke($device, 'state');
            $identifyID = IPS_GetObjectIDByIdent('identify', IPS_GetParent($stateID));
            $variable = IPS_GetVariable($identifyID);
            $this->assertSame(VARIABLETYPE_STRING, $variable['VariableType']);
            $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, $variable['VariablePresentation']['PRESENTATION'] ?? null);
            $options = json_decode($variable['VariablePresentation']['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(1, $options);
            $this->assertSame('identify', $options[0]['Value']);
            $this->assertSame('Erkennen', $options[0]['Caption']);
            $this->assertNotSame(VARIABLE_PRESENTATION_ENUMERATION, IPS_GetVariable($stateID)['VariablePresentation']['PRESENTATION'] ?? null);
            $device->RequestAction('state', true);
            $this->assertSame(['state' => 'ON'], $device->sentPayload);
            $device->RequestAction('state', false);
            $this->assertSame(['state' => 'OFF'], $device->sentPayload);
            $device->RequestAction('identify', 'identify');
            $this->assertSame(['identify' => 'identify'], $device->sentPayload);
            $this->assertSame('identify', GetValue($identifyID));
            $custom = ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode([['Value' => 'identify', 'Caption' => 'Find']])];
            IPS_SetVariableCustomPresentation($identifyID, $custom);
            $register->invoke($device, $identify);
            $this->assertSame($custom, IPS_GetVariable($identifyID)['VariableCustomPresentation']);
            $this->assertSame($identifyID, IPS_GetObjectIDByIdent('identify', IPS_GetParent($stateID)));
        }
    }

    public function testSwitchStateActionMapsBooleanToOnOffAndWaitsForFeedback(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $stateID = $device->registerBooleanVariableForTest('state');
        $device->setExposesForTest([
            [
                'type'     => 'switch',
                'features' => [
                    [
                        'name'      => 'state',
                        'access'    => 7,
                        'type'      => 'binary',
                        'property'  => 'state',
                        'value_on'  => 'ON',
                        'value_off' => 'OFF'
                    ]
                ]
            ]
        ]);

        $device->RequestAction('state', true);
        $this->assertSame(['state' => 'ON'], $device->sentPayload);
        $this->assertFalse(GetValue($stateID));

        SetValue($stateID, true);
        $device->RequestAction('state', false);
        $this->assertSame(['state' => 'OFF'], $device->sentPayload);
        $this->assertTrue(GetValue($stateID));
    }

    public function testCommandRejectsInvalidJsonPayloadWithoutTypeError(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $notices = [];

        set_error_handler(static function (int $severity, string $message) use (&$notices): bool
        {
            if ($severity === E_USER_NOTICE) {
                $notices[] = $message;
                return true;
            }

            return false;
        }, E_USER_NOTICE);

        try {
            $result = $device->Command('set', '{invalid-json');
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($result);
        $this->assertSame('', $device->sentTopic);
        $this->assertSame([], $device->sentPayload);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('JSON', $notices[0]);
    }

    public function testColorTemperatureActionRequiresExposeSupport(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    [
                        'name'      => 'state',
                        'access'    => 7,
                        'type'      => 'binary',
                        'property'  => 'state',
                        'value_on'  => 'ON',
                        'value_off' => 'OFF'
                    ],
                    [
                        'name'      => 'brightness',
                        'access'    => 7,
                        'type'      => 'numeric',
                        'property'  => 'brightness',
                        'value_min' => 0,
                        'value_max' => 254
                    ]
                ]
            ]
        ]);

        $device->RequestAction('color_temp_kelvin', 3000);
        $this->assertSame([], $device->sentPayload);
    }

    public function testSendGetCommandIncludesOnlyPropertiesWithGetAccess(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    ['type' => 'binary', 'property' => 'state', 'access' => 7],
                    ['type' => 'numeric', 'property' => 'brightness', 'access' => 3],
                    ['type' => 'enum', 'property' => 'effect', 'access' => 2],
                    ['type' => 'numeric', 'property' => 'power', 'access' => 5],
                    ['type' => 'numeric', 'property' => 'linkquality', 'access' => 1],
                    ['type' => 'numeric', 'property' => '', 'access' => 7]
                ]
            ],
            [
                'type'     => 'composite',
                'property' => 'wifi_config',
                'access'   => 7,
                'category' => 'config',
                'features' => [
                    ['type' => 'text', 'property' => 'ssid', 'access' => 3],
                    ['type' => 'text', 'property' => 'password', 'access' => 2]
                ]
            ],
            [
                'type'     => 'composite',
                'property' => 'write_only_composite',
                'access'   => 3,
                'features' => [
                    ['type' => 'text', 'property' => 'child_value', 'access' => 7]
                ]
            ],
            ['type' => 'enum', 'property' => 'identify', 'access' => 2, 'category' => 'config']
        ]);

        $this->assertTrue($device->SendGetCommand());
        $this->assertSame('/Wohnbereich/Beschattung/Terrassenfenster/get', $device->sentTopic);
        $this->assertSame([
            'state'       => '',
            'power'       => '',
            'wifi_config' => ''
        ], $device->sentPayload);

        $device->setFilteredAttributesForTest(['power']);
        $this->assertTrue($device->SendGetCommand());
        $this->assertSame([
            'state'       => '',
            'wifi_config' => ''
        ], $device->sentPayload);
    }

    public function testSendGetCommandSkipsRequestWithoutGettableProperties(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([
            ['type' => 'numeric', 'property' => 'temperature', 'access' => 1],
            ['type' => 'enum', 'property' => 'identify', 'access' => 2],
            ['type' => 'numeric', 'property' => 'configuration', 'access' => 3]
        ]);

        $this->assertFalse($device->SendGetCommand());
        $this->assertSame('', $device->sentTopic);
        $this->assertSame([], $device->sentPayload);
    }

    public function testColorTransitionRequiresNativeColorExpose(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    [
                        'name'      => 'color_temp',
                        'access'    => 7,
                        'type'      => 'numeric',
                        'property'  => 'color_temp',
                        'value_min' => 153,
                        'value_max' => 500
                    ]
                ]
            ]
        ]);

        $this->assertFalse($device->SetColorExt(0xFF0000, 2));
        $this->assertSame([], $device->sentPayload);

        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    [
                        'name'       => 'color_xy',
                        'access'     => 7,
                        'type'       => 'composite',
                        'property'   => 'color',
                        'color_mode' => 'xy'
                    ]
                ]
            ]
        ]);
        $device->setColorModeForTest('XY');

        $this->assertTrue($device->SetColorExt(0xFF0000, 2));
        $this->assertArrayHasKey('color', $device->sentPayload);
        $this->assertSame(2, $device->sentPayload['transition']);
    }

    public function testColorTransitionPreservesSeparateBrightness(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    [
                        'name'      => 'brightness',
                        'access'    => 7,
                        'type'      => 'numeric',
                        'property'  => 'brightness',
                        'value_min' => 0,
                        'value_max' => 254
                    ],
                    [
                        'name'       => 'color_xy',
                        'access'     => 7,
                        'type'       => 'composite',
                        'property'   => 'color',
                        'color_mode' => 'xy'
                    ]
                ]
            ]
        ]);
        $device->setColorModeForTest('XY');

        $this->assertTrue($device->SetColorExt(0xC59F5A, 2));
        $this->assertArrayHasKey('color', $device->sentPayload);
        $this->assertSame(2, $device->sentPayload['transition']);
        $this->assertArrayNotHasKey('brightness', $device->sentPayload);
    }

    public function testColorRequestsPreserveSeparateBrightnessAndIgnoreBlack(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $debug = json_decode(file_get_contents(__DIR__ . '/TestDumps/ColorLight.json'), true, 512, JSON_THROW_ON_ERROR);
        $device->setExposesForTest($debug['Exposes']);
        $colorID = $device->registerIntegerVariableForTest('color');
        $brightnessID = $device->registerIntegerVariableForTest('brightness');
        SetValue($colorID, 0xFF0000);
        SetValue($brightnessID, 77);

        foreach (['XY', 'HS', 'HSV'] as $mode) {
            $device->setColorModeForTest($mode);
            $device->RequestAction('color', 0xC59F5A);

            $this->assertSame('/Wohnbereich/Beschattung/Terrassenfenster/set', $device->sentTopic);
            $this->assertArrayHasKey('color', $device->sentPayload);
            $this->assertArrayNotHasKey('brightness', $device->sentPayload);
            $this->assertSame(0xFF0000, GetValue($colorID), 'Color must wait for device feedback');
            $this->assertSame(77, GetValue($brightnessID));

            $device->sentPayload = [];
            $device->RequestAction('color', 0x000000);
            $this->assertTrue($device->SetColorExt(0x000000, 2));
            $this->assertSame([], $device->sentPayload);
            $this->assertSame(0xFF0000, GetValue($colorID));
            $this->assertSame(77, GetValue($brightnessID));
        }
    }

    public function testWHD02()
    {
        [$iid,$Debug] = $this->createTestInstance('WHD02.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"meteredSwitch"', $html);
        $this->assertStringContainsString('"switches":{"state"', $html);
        $this->assertStringContainsString('"values":[]', $html);
    }

    public function testVariableSelectionShowsConcreteSymconNumericTypes(): void
    {
        [$instanceID] = $this->createTestInstance('BMCT-SLZ.json');
        $form = json_decode(IPS_GetConfigurationForm($instanceID), true);
        $list = $this->findFormItemByName($form, 'VariableSelectionList');

        $power = $this->findVariableSelectionRow($list['values'], 'power');
        $linkquality = $this->findVariableSelectionRow($list['values'], 'linkquality');

        $this->assertSame(VARIABLETYPE_FLOAT, IPS_GetVariable(IPS_GetObjectIDByIdent('power', $instanceID))['VariableType']);
        $this->assertSame('Float', $power['type']);
        $this->assertSame(VARIABLETYPE_INTEGER, IPS_GetVariable(IPS_GetObjectIDByIdent('linkquality', $instanceID))['VariableType']);
        $this->assertSame('Integer', $linkquality['type']);
    }

    public function testDeletedVariableIsNotRecreatedAndCanBeRestored()
    {
        [$iid,$Debug] = $this->createTestInstance('BMCT-SLZ.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];

        $powerID = IPS_GetObjectIDByIdent('power', $iid);
        $this->assertNotFalse($powerID);
        IPS_DeleteVariable($powerID);

        $interface->ReceiveData(self::buildMqttRequest($topic, ['power' => 12.3]));
        $this->assertFalse(@IPS_GetObjectIDByIdent('power', $iid), 'Deleted variable must not be recreated automatically.');

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $list = $this->findFormItemByName($form, 'VariableSelectionList');
        $this->assertNotNull($list);
        $row = $this->findVariableSelectionRow($list['values'], 'power');
        $this->assertNotNull($row);
        $this->assertSame('Float', $row['type']);
        $this->assertSame('Gelöscht', $row['state']);
        $this->assertSame('Anlegen', $row['action']);

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'power');
        $this->assertNotFalse(@IPS_GetObjectIDByIdent('power', $iid), 'Re-enabled variable should be created again.');
    }

    public function testPayloadCatalogUpdatesAreWrittenAsSingleBatch(): void
    {
        $iid = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = new class($iid) extends Zigbee2MQTTDevice {
            public int $variableCatalogWriteCount = 0;

            protected function WriteAttributeArray(string $name, array $value): void
            {
                if ($name === self::ATTRIBUTE_VARIABLE_CATALOG) {
                    ++$this->variableCatalogWriteCount;
                }

                parent::WriteAttributeArray($name, $value);
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }

            public function processPayloadForTest(array $payload): void
            {
                $method = new ReflectionMethod(Zigbee2MQTT\ModulBase::class, 'processPayload');
                $method->invoke($this, $payload);
            }

            public function getVariableCatalogForTest(): array
            {
                return $this->ReadAttributeArray(self::ATTRIBUTE_VARIABLE_CATALOG);
            }
        };
        $device->Create();
        $device->variableCatalogWriteCount = 0;

        $payload = [
            'exposes' => [
                [
                    'type'     => 'numeric',
                    'name'     => 'temperature',
                    'label'    => 'Temperature',
                    'property' => 'temperature',
                    'access'   => 1,
                    'unit'     => '°C'
                ],
                [
                    'type'     => 'numeric',
                    'name'     => 'humidity',
                    'label'    => 'Humidity',
                    'property' => 'humidity',
                    'access'   => 1,
                    'unit'     => '%'
                ]
            ],
            'temperature' => 21.5,
            'humidity'    => 48.0
        ];

        $device->processPayloadForTest($payload);

        $this->assertSame(1, $device->variableCatalogWriteCount);
        $catalog = $device->getVariableCatalogForTest();
        $this->assertSame('temperature', $catalog['temperature']['property']);
        $this->assertSame('humidity', $catalog['humidity']['property']);
        $this->assertTrue($catalog['temperature']['created']);
        $this->assertTrue($catalog['humidity']['created']);

        $device->variableCatalogWriteCount = 0;
        $device->processPayloadForTest($payload);
        $this->assertSame(0, $device->variableCatalogWriteCount, 'An unchanged batch must not rewrite the catalog attribute.');
    }

    public function testVariableSelectionCreatesNumericVariableWithoutExposeName(): void
    {
        [$iid] = $this->createTestInstance('RTCGQ01LM.json');
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['dewpoint'] = [
            'ident'     => 'dewpoint',
            'property'  => 'dewpoint',
            'label'     => 'Dewpoint',
            'source'    => 'payload',
            'type'      => 'numeric',
            'created'   => false,
            'lastValue' => 10.5,
            'feature'   => [
                'property' => 'dewpoint',
                'type'     => 'numeric'
            ]
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'dewpoint');

        $dewpointID = @IPS_GetObjectIDByIdent('dewpoint', $iid);
        $this->assertNotFalse($dewpointID);
        $this->assertSame('Taupunkt', IPS_GetName($dewpointID));
        $dewpointVariable = IPS_GetVariable($dewpointID);
        $this->assertSame(VARIABLETYPE_FLOAT, $dewpointVariable['VariableType']);
        $this->assertSame('', $dewpointVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $dewpointVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(' °C', $dewpointVariable['VariablePresentation']['SUFFIX'] ?? null);
    }

    public function testVariableSelectionCreatesPayloadOnlyDewpointWithTemperaturePresentation(): void
    {
        [$iid] = $this->createTestInstance('RTCGQ01LM.json');
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['dewpoint'] = [
            'ident'     => 'dewpoint',
            'property'  => 'dewpoint',
            'label'     => 'Dewpoint',
            'source'    => 'payload',
            'type'      => 'numeric',
            'created'   => false,
            'lastValue' => 10.5
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'dewpoint');

        $dewpointID = @IPS_GetObjectIDByIdent('dewpoint', $iid);
        $this->assertNotFalse($dewpointID);
        $this->assertSame('Taupunkt', IPS_GetName($dewpointID));
        $this->assertSame(VARIABLETYPE_FLOAT, IPS_GetVariable($dewpointID)['VariableType']);
        $this->assertSame('', IPS_GetVariable($dewpointID)['VariableProfile']);
    }

    public function testVariableSelectionCreatesPayloadOnlySoilMoistureWithPercentagePresentation(): void
    {
        [$iid] = $this->createTestInstance('RTCGQ01LM.json');
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['soil_moisture'] = [
            'ident'     => 'soil_moisture',
            'property'  => 'soil_moisture',
            'label'     => 'Soil moisture',
            'source'    => 'payload',
            'type'      => 'numeric',
            'created'   => false,
            'lastValue' => 5.0,
            'feature'   => [
                'property' => 'soil_moisture',
                'type'     => 'numeric'
            ]
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'soil_moisture');

        $soilMoistureID = @IPS_GetObjectIDByIdent('soil_moisture', $iid);
        $this->assertNotFalse($soilMoistureID);
        $soilMoistureVariable = IPS_GetVariable($soilMoistureID);
        $this->assertSame(VARIABLETYPE_FLOAT, $soilMoistureVariable['VariableType']);
        $this->assertSame('', $soilMoistureVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $soilMoistureVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(' %', $soilMoistureVariable['VariablePresentation']['SUFFIX'] ?? null);
        $this->assertTrue($soilMoistureVariable['VariablePresentation']['PERCENTAGE'] ?? false);
        $this->assertSame(0.0, $soilMoistureVariable['VariablePresentation']['MIN'] ?? null);
        $this->assertSame(100.0, $soilMoistureVariable['VariablePresentation']['MAX'] ?? null);
    }

    public function testSpecialNumericExposesKeepTheirEffectiveUnits(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');

        $voltageID = IPS_GetObjectIDByIdent('voltage', $iid);
        $voltage = IPS_GetVariable($voltageID);
        $this->assertSame(3.015, GetValue($voltageID));
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $voltage['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(' V', $voltage['VariablePresentation']['SUFFIX'] ?? null);

        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $interface->ReceiveData(self::buildMqttRequest($topic, [
            'exposes' => [[
                'name'     => 'device_temperature',
                'label'    => 'Device temperature',
                'access'   => 1,
                'type'     => 'numeric',
                'property' => 'device_temperature',
                'unit'     => '°C'
            ]],
            'device_temperature' => 28
        ]));

        $deviceTemperatureID = IPS_GetObjectIDByIdent('device_temperature', $iid);
        $deviceTemperature = IPS_GetVariable($deviceTemperatureID);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $deviceTemperature['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(' °C', $deviceTemperature['VariablePresentation']['SUFFIX'] ?? null);
    }

    public function testExistingPayloadOnlyTemperatureGetsFallbackUnitWithoutChangingCustomPresentation(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $temperatureID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($temperatureID, $iid);
        IPS_SetIdent($temperatureID, 'temperature');
        IPS_SetName($temperatureID, 'Temperatur');
        IPS_SetVariableCustomPresentation($temperatureID, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'SUFFIX'       => ' custom'
        ]);

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['temperature'] = [
            'ident'     => 'temperature',
            'property'  => 'temperature',
            'label'     => 'Temperature',
            'source'    => 'payload',
            'type'      => 'numeric',
            'created'   => true,
            'lastValue' => 22.0
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);

        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $interface->ReceiveData(self::buildMqttRequest($topic, ['temperature' => 23.0]));

        $temperature = IPS_GetVariable($temperatureID);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $temperature['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(' °C', $temperature['VariablePresentation']['SUFFIX'] ?? null);
        $this->assertSame(' custom', $temperature['VariableCustomPresentation']['SUFFIX'] ?? null);
        $this->assertSame(23.0, GetValue($temperatureID));
    }

    public function testReceiveDataIgnoresPayloadFromDifferentDeviceTopic(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);

        $interface->ReceiveData(self::buildMqttRequest(
            $debug['Config']['MQTTBaseTopic'] . '/foreign-device',
            [
                'countdown_l1' => 0,
                'countdown_l2' => 0
            ]
        ));

        $this->assertFalse(@IPS_GetObjectIDByIdent('countdown_l1', $iid));
        $this->assertFalse(@IPS_GetObjectIDByIdent('countdown_l2', $iid));
        $latestPayload = self::getExportDebugData($iid)['LatestPayload'];
        $this->assertArrayNotHasKey('countdown_l1', $latestPayload);
        $this->assertArrayNotHasKey('countdown_l2', $latestPayload);
    }

    public function testReceiveDataIgnoresNumericRootPayloadEntries(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];

        $interface->ReceiveData(self::buildMqttRequest($topic, [
            0             => 9,
            'temperature' => 21.5
        ]));

        $latestPayload = self::getExportDebugData($iid)['LatestPayload'];
        $this->assertSame(['temperature' => 21.5], $latestPayload);
        $this->assertFalse(@IPS_GetObjectIDByIdent('0', $iid));
    }

    public function testReceiveDataWritesRepeatedUnchangedPayloadValues(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $occupancyID = IPS_GetObjectIDByIdent('occupancy', $iid);
        $occupancy = GetValue($occupancyID);
        $countWrites = static function () use ($iid): int
        {
            return \count(\array_filter(
                IPS\DebugServer::getDebugMessages($iid),
                static fn (array $entry): bool => $entry['Message'] === 'SetValue'
                    && $entry['Data'] === 'Setze Variable: occupancy auf Wert: false'
            ));
        };
        $writeCount = $countWrites();

        $interface->ReceiveData(self::buildMqttRequest($topic, ['occupancy' => $occupancy]));
        $interface->ReceiveData(self::buildMqttRequest($topic, ['occupancy' => $occupancy]));

        $this->assertSame($writeCount + 2, $countWrites());
        $this->assertSame($occupancy, GetValue($occupancyID));
    }

    public function testReceiveDataReportsPayloadProcessingHelper(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];

        $interface->ReceiveData(self::buildMqttRequest($topic, ['occupancy' => false]));

        $helperTraces = array_values(array_filter(
            IPS\DebugServer::getDebugMessages($iid),
            static fn (array $entry): bool => $entry['Message'] === 'HelperTrace'
                && str_contains($entry['Data'], 'PayloadProcessingHelper::processPayload')
        ));
        $this->assertNotEmpty($helperTraces);
        $this->assertTrue((bool) array_filter(
            $helperTraces,
            static fn (array $entry): bool => str_contains($entry['Data'], '[START]')
        ));
        $this->assertTrue((bool) array_filter(
            $helperTraces,
            static fn (array $entry): bool => str_contains($entry['Data'], '[END]')
        ));
    }

    public function testLastPayloadTracksLatestValuesAndMergesPartialObjects(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];

        $interface->ReceiveData(self::buildMqttRequest($topic, [
            'temperature' => 21.5,
            'nested_test' => ['left' => 1, 'right' => 2],
            'list_test'   => [1, 2, 3]
        ]));
        $interface->ReceiveData(self::buildMqttRequest($topic, [
            'temperature' => 23.25,
            'nested_test' => ['left' => 9],
            'list_test'   => [4]
        ]));

        $debugData = self::getExportDebugData($iid);
        $this->assertSame(23.25, $debugData['LastPayload']['temperature']);
        $this->assertSame(['left' => 9, 'right' => 2], $debugData['LastPayload']['nested_test']);
        $this->assertSame([4], $debugData['LastPayload']['list_test']);
        $this->assertSame([
            'temperature' => 23.25,
            'nested_test' => ['left' => 9],
            'list_test'   => [4]
        ], $debugData['LatestPayload']);

        IPS_ApplyChanges($iid);
        $this->assertSame(23.25, self::getExportDebugData($iid)['LastPayload']['temperature']);
    }

    public function testPayloadListShrinkAndEmptyKeepVariableIDsUntilValuesReturn(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $send = static fn (array $payload) => $device->ReceiveData(self::buildMqttRequest($topic, $payload));

        $send(['samples' => ['first', 'second']]);
        $first = IPS_GetObjectIDByIdent('samples__0', $iid);
        $second = IPS_GetObjectIDByIdent('samples__1', $iid);
        $send(['samples' => ['updated']]);
        $this->assertSame(['updated'], $device->GetVariableMaintenanceInputs()['LastPayload']['samples']);
        $this->assertSame('updated', GetValue($first));
        $this->assertSame('second', GetValue($second));

        $send(['linkquality' => 80]);
        $inputs = $device->GetVariableMaintenanceInputs();
        $this->assertArrayNotHasKey('samples', $inputs['LatestPayload']);
        $this->assertSame(['updated'], $inputs['LastPayload']['samples']);

        $send(['samples' => []]);
        $inputs = $device->GetVariableMaintenanceInputs();
        $this->assertSame([], $inputs['LatestPayload']['samples']);
        $this->assertSame([], $inputs['LastPayload']['samples']);
        $this->assertSame('updated', GetValue($first));
        $this->assertSame('second', GetValue($second));

        $send(['samples' => ['new first', 'new second']]);
        $this->assertSame($first, IPS_GetObjectIDByIdent('samples__0', $iid));
        $this->assertSame($second, IPS_GetObjectIDByIdent('samples__1', $iid));
        $this->assertSame('new first', GetValue($first));
        $this->assertSame('new second', GetValue($second));
    }

    public function testPayloadListMissingSubPropertyDoesNotMergeOldFieldsIntoNewEntries(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $send = static fn (array $entries) => $device->ReceiveData(self::buildMqttRequest($topic, ['samples' => $entries]));

        $send([['label' => 'A', 'active' => true], ['label' => 'B', 'active' => false]]);
        $active = IPS_GetObjectIDByIdent('samples__0__active', $iid);
        $next = [['label' => 'C'], ['label' => 'B', 'active' => true]];
        $send($next);
        $this->assertSame($next, $device->GetVariableMaintenanceInputs()['LastPayload']['samples']);
        $this->assertSame('C', GetValue(IPS_GetObjectIDByIdent('samples__0__label', $iid)));
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('samples__1__active', $iid)));
        $this->assertTrue(GetValue($active));

        $send([['label' => 'C', 'active' => false]]);
        $this->assertSame($active, IPS_GetObjectIDByIdent('samples__0__active', $iid));
        $this->assertFalse(GetValue($active));
    }

    public function testVariableSelectionCreatesBinaryAndEnumVariablesWithIncompleteFeatureIdentity(): void
    {
        [$iid] = $this->createTestInstance('RTCGQ01LM.json');
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['generated_binary'] = [
            'ident'     => 'generated_binary',
            'property'  => 'generated_binary',
            'label'     => 'Generated Binary',
            'source'    => 'payload',
            'type'      => 'binary',
            'created'   => false,
            'lastValue' => 'LOCK',
            'feature'   => [
                'property'  => 'generated_binary',
                'type'      => 'binary',
                'value_on'  => 'LOCK',
                'value_off' => 'UNLOCK'
            ]
        ];
        $catalog['generated_enum'] = [
            'ident'     => 'generated_enum',
            'property'  => 'generated_enum',
            'label'     => 'Generated Enum',
            'source'    => 'payload',
            'type'      => 'enum',
            'created'   => false,
            'lastValue' => 'local',
            'feature'   => [
                'name'   => 'generated_enum',
                'type'   => 'enum',
                'values' => ['local', 'remote']
            ]
        ];
        $catalog['generated_writable_enum'] = [
            'ident'     => 'generated_writable_enum',
            'property'  => 'generated_writable_enum',
            'label'     => 'Generated Writable Enum',
            'source'    => 'payload',
            'type'      => 'enum',
            'created'   => false,
            'lastValue' => 'local',
            'feature'   => [
                'name'   => 'generated_writable_enum',
                'type'   => 'enum',
                'access' => 7,
                'values' => ['local', 'remote']
            ]
        ];
        $catalog['generated_readonly_text'] = [
            'ident'     => 'generated_readonly_text',
            'property'  => 'generated_readonly_text',
            'label'     => 'Generated Read-only Text',
            'source'    => 'payload',
            'type'      => 'text',
            'created'   => false,
            'lastValue' => 'sunny',
            'feature'   => [
                'name'   => 'generated_readonly_text',
                'type'   => 'text',
                'access' => 1
            ]
        ];
        $catalog['generated_writable_text'] = [
            'ident'     => 'generated_writable_text',
            'property'  => 'generated_writable_text',
            'label'     => 'Generated Writable Text',
            'source'    => 'payload',
            'type'      => 'text',
            'created'   => false,
            'lastValue' => 'value',
            'feature'   => [
                'name'   => 'generated_writable_text',
                'type'   => 'text',
                'access' => 7
            ]
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'generated_binary');
        IPS_RequestAction($iid, 'ToggleVariableCreation', 'generated_enum');
        IPS_RequestAction($iid, 'ToggleVariableCreation', 'generated_writable_enum');
        IPS_RequestAction($iid, 'ToggleVariableCreation', 'generated_readonly_text');
        IPS_RequestAction($iid, 'ToggleVariableCreation', 'generated_writable_text');

        $binaryID = @IPS_GetObjectIDByIdent('generated_binary', $iid);
        $enumID = @IPS_GetObjectIDByIdent('generated_enum', $iid);
        $writableEnumID = @IPS_GetObjectIDByIdent('generated_writable_enum', $iid);
        $readonlyTextID = @IPS_GetObjectIDByIdent('generated_readonly_text', $iid);
        $writableTextID = @IPS_GetObjectIDByIdent('generated_writable_text', $iid);
        $this->assertNotFalse($binaryID);
        $this->assertNotFalse($enumID);
        $this->assertNotFalse($writableEnumID);
        $this->assertNotFalse($readonlyTextID);
        $this->assertNotFalse($writableTextID);
        $binaryVariable = IPS_GetVariable($binaryID);
        $this->assertSame('', $binaryVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $binaryVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $binaryOptions = json_decode($binaryVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        $this->assertCount(2, $binaryOptions);
        foreach ($binaryOptions as $option) {
            $this->assertArrayHasKey('ColorActive', $option);
            $this->assertFalse($option['ColorActive']);
            $this->assertSame(-1, $option['ColorValue']);
            $this->assertArrayNotHasKey('Color', $option);
        }
        $enumVariable = IPS_GetVariable($enumID);
        $this->assertSame('', $enumVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $enumVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $enumOptions = json_decode($enumVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        $this->assertCount(2, $enumOptions);
        foreach ($enumOptions as $option) {
            $this->assertArrayHasKey('ColorActive', $option);
            $this->assertFalse($option['ColorActive']);
            $this->assertSame(-1, $option['ColorValue']);
            $this->assertArrayNotHasKey('Color', $option);
        }
        $this->assertFalse(HasAction($enumID));
        $writableEnumVariable = IPS_GetVariable($writableEnumID);
        $this->assertSame('', $writableEnumVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, $writableEnumVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $writableEnumOptions = json_decode($writableEnumVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        foreach ($writableEnumOptions as $option) {
            $this->assertSame(-1, $option['Color']);
            $this->assertArrayNotHasKey('ColorValue', $option);
        }
        $this->assertTrue(HasAction($writableEnumID));
        $readonlyTextVariable = IPS_GetVariable($readonlyTextID);
        $this->assertSame([], $readonlyTextVariable['VariablePresentation']);
        $this->assertFalse(HasAction($readonlyTextID));
        $writableTextVariable = IPS_GetVariable($writableTextID);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_INPUT, $writableTextVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertTrue($writableTextVariable['VariablePresentation']['MULTILINE'] ?? false);
        $this->assertTrue(HasAction($writableTextID));
    }

    public function testVariableSelectionRefreshRemovesHistoricalEntriesWithoutDeletingVariables(): void
    {
        [$iid, $Debug] = $this->createTestInstance('BMCT-SLZ.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $catalog['stale_payload'] = [
            'ident'    => 'stale_payload',
            'property' => 'stale_payload',
            'label'    => 'Stale Payload',
            'source'   => 'payload',
            'type'     => 'numeric',
            'created'  => false
        ];
        $catalog['stale_existing'] = [
            'ident'    => 'stale_existing',
            'property' => 'stale_existing',
            'label'    => 'Stale Existing',
            'source'   => 'payload',
            'type'     => 'numeric',
            'created'  => true
        ];
        $catalog['update__progress'] = [
            'ident'    => 'update__progress',
            'property' => 'update__progress',
            'label'    => 'Update Progress',
            'source'   => 'payload',
            'type'     => 'numeric',
            'created'  => false
        ];
        $catalog['update__historic'] = [
            'ident'    => 'update__historic',
            'property' => 'update__historic',
            'label'    => 'Historic Update Value',
            'source'   => 'payload',
            'type'     => 'numeric',
            'created'  => false
        ];
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);
        $this->writeStubAttributeArray($iid, 'DisabledVariables', ['stale_existing']);
        $staleVariableID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($staleVariableID, $iid);
        IPS_SetIdent($staleVariableID, 'stale_existing');
        $interface->ReceiveData(self::buildMqttRequest($topic, ['update' => ['progress' => 12.5]]));

        IPS_RequestAction($iid, 'RefreshVariableSelection', true);

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $this->assertArrayNotHasKey('stale_payload', $catalog);
        $this->assertArrayNotHasKey('stale_existing', $catalog);
        $this->assertNotFalse(@IPS_GetObjectIDByIdent('stale_existing', $iid));
        $this->assertSame([], $this->readStubAttributeArray($iid, 'DisabledVariables'));
        $this->assertArrayHasKey('update__progress', $catalog);
        $this->assertArrayNotHasKey('update__historic', $catalog);
        $this->assertArrayHasKey('power', $catalog);
    }

    public function testVariableSelectionRefreshKeepsPersistentOTAMetadataOnlyForOTACapableDevices(): void
    {
        [$iid, $Debug] = $this->createTestInstance('BMCT-SLZ.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];
        $this->writeStubAttributeBoolean($iid, 'DeviceSupportsOTA', true);
        $interface->ReceiveData(self::buildMqttRequest($topic, ['power' => 1.5]));

        IPS_RequestAction($iid, 'RefreshVariableSelection', true);

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $this->assertArrayHasKey('update__installed_version', $catalog);
        $this->assertArrayHasKey('update__latest_version', $catalog);
        $this->assertArrayHasKey('update__state', $catalog);
        $this->assertArrayNotHasKey('update__progress', $catalog);
        $this->assertArrayNotHasKey('update__remaining', $catalog);
    }

    public function testMissingNewSchemaValuesAreIgnoredDuringModuleUpdateWindow(): void
    {
        [$iid, $Debug] = $this->createTestInstance('RTCGQ01LM.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];

        $this->removeStubProperties($iid, [
            'DisableMeteredSwitchTile',
            'DisableHeatingTile',
            'DisableSecurityTile',
            'DisableWindowHandleTile',
            'DisableActionTile',
            'UseSensorTile',
            'TemperaturePresentationFallbackMin',
            'TemperaturePresentationFallbackMax',
            'ColorTemperaturePresentationMin',
            'ColorTemperaturePresentationMax',
            'HeatingTilePreset1',
            'HeatingTilePreset2',
            'HeatingTilePreset3'
        ]);
        $this->removeStubAttributes($iid, [
            'VariableCatalog',
            'DisabledVariables',
            'DeletedVariables',
            'DeviceSupportsOTA'
        ]);

        $payload = $Debug['LastPayload'];
        $payload['exposes'] = $Debug['Exposes'];
        $interface->ReceiveData(self::buildMqttRequest($topic, $payload));

        $this->assertIsString(IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile());
        $this->assertIsArray(json_decode(IPS_GetConfigurationForm($iid), true));
    }

    public function testCustomTileTemplatesUseInheritedThemeColors(): void
    {
        $templates = glob(dirname(__DIR__) . '/libs/Visualization/tiles/*_tile.html');
        $this->assertIsArray($templates);
        $this->assertNotSame([], $templates);

        foreach ($templates as $template) {
            $html = file_get_contents($template);
            $this->assertStringContainsString('__THEME_SUPPORT__', $html, basename($template));
            $this->assertStringNotContainsString('--text: #111111', $html, basename($template));
            $this->assertStringNotContainsString('--muted: #667085', $html, basename($template));
            $this->assertStringNotContainsString('background: transparent !important', $html, basename($template));
            $this->assertStringNotContainsString('background-color: transparent !important', $html, basename($template));
            $this->assertStringNotContainsString('font-family: system-ui', $html, basename($template));
            $this->assertDoesNotMatchRegularExpression('/font-family\s*:/', $html, basename($template));
            $this->assertDoesNotMatchRegularExpression('/font\s*:(?!\s*inherit\s*;)/', $html, basename($template));
        }

        [$iid] = $this->createTestInstance('WHD02.json');
        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('--z2m-font-family: "Roboto", "Noto", sans-serif', $html);
        $this->assertStringContainsString('font-family: var(--z2m-font-family)', $html);
        $this->assertStringContainsString('--text: currentColor', $html);
        $this->assertStringContainsString('--z2m-font-normal', $html);
        $this->assertStringContainsString('font-size: var(--z2m-font-normal)', $html);
        $this->assertStringNotContainsString('__THEME_SUPPORT__', $html);
    }

    public function testTS0203ContactTile()
    {
        [$iid] = $this->createTestInstance('TS0203_contact.json');

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"security"', $html);
        $this->assertStringContainsString('"primary":{"ident":"contact"', $html);
        $this->assertStringContainsString('"tamper"', $html);
        $this->assertStringContainsString('"level":"safe"', $html);
        $this->assertStringContainsString('Geschlossen', $html);
    }

    public function testTRVZB()
    {
        [$iid,$Debug] = $this->createTestInstance('TRVZB.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));
    }

    public function testTRVZBTimerTargetValidityUsesTheVariableCatalog(): void
    {
        [$iid, $debug] = $this->createTestInstance('TRVZB.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $send = static fn (array $payload) => $device->ReceiveData(self::buildMqttRequest($topic, $payload));
        $target = 'timer_mode_target_temp';
        $valid = $target . '_valid';
        $this->writeStubAttributeString($iid, 'Model', 'TRVZB');
        $send([$target => null]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($valid, $iid));
        $send(['exposes' => [...$debug['Exposes'], [
            'property'  => $target, 'type' => 'numeric', 'unit' => '°C', 'access' => 7,
            'value_min' => 4, 'value_max' => 35, 'value_step' => 0.5
        ]], $target => null]);
        $temperatureID = IPS_GetObjectIDByIdent($target, $iid);
        $this->assertSame(VARIABLETYPE_FLOAT, IPS_GetVariable($temperatureID)['VariableType']);
        $this->assertTrue(HasAction($temperatureID));
        $this->assertSame(0, IPS_GetVariable($temperatureID)['VariableUpdated']);
        $validID = @IPS_GetObjectIDByIdent($valid, $iid);
        $this->assertNotFalse($validID);
        $this->assertFalse(GetValue($validID));
        $this->assertGreaterThan(0, IPS_GetVariable($validID)['VariableUpdated']);
        $this->assertFalse(HasAction($validID));
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, IPS_GetVariable($validID)['VariablePresentation']['PRESENTATION']);
        $send([$target => 21.5]);
        $this->assertTrue(GetValue($validID));
        $updated = IPS_GetVariable($temperatureID)['VariableUpdated'];
        $this->assertGreaterThan(0, $updated);
        $send([$target => null]);
        $this->assertFalse(GetValue($validID));
        $this->assertSame(21.5, GetValue($temperatureID));
        $this->assertSame($updated, IPS_GetVariable($temperatureID)['VariableUpdated']);
        $send([$target => 21.5]);
        $send(['battery' => 75]);
        IPS_RequestAction($iid, 'RefreshVariableSelection', true);
        IPS_ApplyChanges($iid);
        $this->assertSame($validID, IPS_GetObjectIDByIdent($valid, $iid));
        $this->assertTrue(GetValue($validID));
        $scan = \Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper::ScanInstance($iid);
        $this->assertSame([], $scan['errors']);
        $this->assertNotContains($valid, array_column(array_merge($scan['clearCandidates'], $scan['reviewCandidates']), 'ident'));

        IPS_RequestAction($iid, 'ToggleVariableCreation', $valid);
        IPS_DeleteVariable($validID);
        $send([$target => null]);
        $send(['battery' => 74]);
        IPS_RequestAction($iid, 'RefreshVariableSelection', true);
        $send([$target => 23]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($valid, $iid));
        IPS_RequestAction($iid, 'ToggleVariableCreation', $valid);
        $restored = IPS_GetObjectIDByIdent($valid, $iid);
        $this->assertTrue(GetValue($restored));
        $this->assertFalse(HasAction($restored));
        $this->assertSame('derived', $this->readStubAttributeArray($iid, 'VariableCatalog')[$valid]['source']);
        IPS_DeleteVariable($restored);
        $send([$target => null]);
        $this->assertFalse(@IPS_GetObjectIDByIdent($valid, $iid));
        IPS_RequestAction($iid, 'ToggleVariableCreation', $valid);
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent($valid, $iid)));
        $this->assertSame($temperatureID, IPS_GetObjectIDByIdent($target, $iid));
        $this->assertSame(23.0, GetValue($temperatureID));
        $this->assertTrue(HasAction($temperatureID));
        $this->assertSame([], self::getExportDebugData($iid)['missingTranslations']);
    }

    public function testTimerValidityIsModelIndependentAndRespectsNativeExposes(): void
    {
        [$iid, $debug] = $this->createTestInstance('TRVZB.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $target = 'timer_mode_target_temp';
        $valid = $target . '_valid';
        $feature = ['property' => $target, 'type' => 'numeric', 'unit' => '°C', 'access' => 7];
        $this->writeStubAttributeString($iid, 'Model', 'Other');
        $device->ReceiveData(self::buildMqttRequest($topic, ['exposes' => [$feature], $target => 19]));
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent($valid, $iid)));
        $this->writeStubAttributeString($iid, 'Model', 'TRVZB');
        $native = ['property' => $valid, 'type' => 'binary', 'access' => 7];
        $device->ReceiveData(self::buildMqttRequest($topic, ['exposes' => [$feature, $native], $valid => true, $target => null]));
        $this->assertTrue(HasAction(IPS_GetObjectIDByIdent($valid, $iid)));
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent($valid, $iid)));
    }

    public function testTRVZBValidityCannotSendDeviceCommands(): void
    {
        $device = $this->createDeviceActionTestDouble();
        $device->setExposesForTest([['property' => 'timer_mode_target_temp', 'type' => 'numeric', 'access' => 7]]);
        $device->registerBooleanVariableForTest('timer_mode_target_temp_valid');
        $device->RequestAction('timer_mode_target_temp_valid', true);
        $this->assertSame([], $device->sentPayload);
    }

    public function testTS0601_thermostat()
    {
        [$iid,$Debug] = $this->createTestInstance('TS0601_thermostat.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        //$Debug['LastPayload'] ist leider unvollständig. Neues Z2M_Debug benötigt
        //$this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload ('.self::count_recursive($Debug['LastPayload']) + $OffestLastPayload.') und Erzeugte Variablen ('.count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs.') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $calibrationID = IPS_GetObjectIDByIdent('local_temperature_calibration', $iid);
        $this->assertNotFalse($calibrationID);
        $presentation = IPS_GetVariable($calibrationID)['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $presentation['PRESENTATION'] ?? null);
        $this->assertSame(-9.0, $presentation['MIN'] ?? null);
        $this->assertSame(9.0, $presentation['MAX'] ?? null);
        $this->assertSame(0.5, $presentation['STEP_SIZE'] ?? null);

        IPS\VariableManager::setVariablePresentation((int) $calibrationID, [
            'PRESENTATION' => VARIABLE_PRESENTATION_LEGACY,
            'PROFILE'      => 'Z2M.local_temperature_calibration_-9_9'
        ]);
        IPS_ApplyChanges($iid);

        $presentation = IPS_GetVariable($calibrationID)['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $presentation['PRESENTATION'] ?? null);
        $this->assertSame(-9.0, $presentation['MIN'] ?? null);
        $this->assertSame(9.0, $presentation['MAX'] ?? null);
        $this->assertSame(0.5, $presentation['STEP_SIZE'] ?? null);
    }

    public function testRTCGQ01LM()
    {
        [$iid,$Debug] = $this->createTestInstance('RTCGQ01LM.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"sensor"', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $status = $this->findFormItemByName($form, 'VisualizationStatus');
        $this->assertNotNull($status);
        $this->assertStringContainsString('Sensor-Kachel', $status['caption']);
    }

    public function testRoomClimateTileOffersAvailableMetricsAndUpdatesAfterApplyAndMqtt(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $co2Expose = ['property' => 'co2', 'type' => 'numeric', 'access' => 1, 'unit' => 'ppm'];
        $device->ReceiveData(self::buildMqttRequest($topic, ['exposes' => [$co2Expose], 'co2' => 400]));
        $this->assertSame(['co2'], array_keys($this->readRoomClimateTileData($device)['values']));

        $device->ReceiveData(self::buildMqttRequest($topic, [
            'exposes' => [
                $co2Expose,
                ['property' => 'temperature', 'type' => 'numeric', 'access' => 1, 'unit' => '°C', 'value_min' => 5, 'value_max' => 45],
                ['property' => 'humidity', 'type' => 'numeric', 'access' => 1, 'unit' => '%'],
                ['property' => 'air_quality', 'type' => 'enum', 'access' => 1, 'values' => ['excellent', 'poor']]
            ],
            'co2'         => 400,
            'temperature' => 22.0,
            'humidity'    => 42,
            'air_quality' => 'excellent'
        ]));

        $tile = $this->readRoomClimateTileData($device);
        $this->assertSame('co2', $tile['primary']);
        $this->assertSame(400, $tile['values']['co2']['value']);
        $this->assertSame([0, 2000], $tile['values']['co2']['range']);
        $this->assertSame([5, 45], $tile['values']['temperature']['range']);
        $this->assertSame('Exzellent', $tile['values']['air_quality']['value']);
        $this->assertNull($tile['values']['air_quality']['range']);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $this->assertFormItemVisible($form, 'RoomClimatePrimary');
        $this->assertStringContainsString('Raumklima-Kachel', $this->findFormItemByName($form, 'VisualizationStatus')['caption']);
        $this->assertSame(
            ['', 'co2', 'temperature', 'humidity', 'air_quality'],
            array_column($this->findFormItemByName($form, 'RoomClimatePrimary')['options'], 'value')
        );

        $messageCount = count($device->getMessages());
        IPS_SetProperty($iid, 'RoomClimatePrimary', 'humidity');
        IPS_ApplyChanges($iid);
        $device->ReceiveData(self::buildMqttRequest($topic, ['humidity' => 57]));
        $device->ReceiveData(self::buildMqttRequest($topic, ['occupancy' => false]));
        $updates = array_values(array_filter(
            array_slice($device->getMessages(), $messageCount),
            static fn (array $message): bool => $message['Message'] === 10541
        ));
        $this->assertCount(2, $updates);
        $applied = json_decode($updates[0]['Data'][0], true);
        $this->assertSame('humidity', $applied['primary']);
        $this->assertSame(42, $applied['values']['humidity']['value']);
        $live = json_decode($updates[1]['Data'][0], true);
        $this->assertSame(57, $live['values']['humidity']['value']);
        $this->assertSame([0, 100], $live['values']['humidity']['range']);
    }

    public function testRoomClimateTileSupportsAirQualityAloneAndFallsBackFromMissingSelection(): void
    {
        [$iid, $debug] = $this->createTestInstance('RTCGQ01LM.json');
        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $device->ReceiveData(self::buildMqttRequest($topic, [
            'exposes' => [
                ['property' => 'air_quality', 'type' => 'enum', 'access' => 1, 'values' => ['excellent', 'poor']]
            ]
        ]));

        IPS_SetProperty($iid, 'RoomClimatePrimary', 'co2');
        IPS_ApplyChanges($iid);
        $tile = $this->readRoomClimateTileData($device);
        $this->assertSame('air_quality', $tile['primary']);
        $this->assertSame(['air_quality'], array_keys($tile['values']));
        $this->assertNull($tile['values']['air_quality']['value']);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertSame(
            ['', 'air_quality'],
            array_column($this->findFormItemByName($form, 'RoomClimatePrimary')['options'], 'value')
        );
    }

    public function testSensorTileTreatsSoilMoistureLikeHumidity(): void
    {
        [$iid] = $this->createTestInstance('RTCGQ01LM.json');
        $this->writeStubAttributeArray($iid, 'Exposes', [
            [
                'name'     => 'soil_moisture',
                'label'    => 'Soil moisture',
                'access'   => 5,
                'type'     => 'numeric',
                'property' => 'soil_moisture'
            ]
        ]);

        $soilMoistureID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($soilMoistureID, $iid);
        IPS_SetIdent($soilMoistureID, 'soil_moisture');
        IPS_SetName($soilMoistureID, 'Bodenfeuchtigkeit');
        SetValue($soilMoistureID, 5.0);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"soil_moisture":{"type":"numeric","unit":"%"', $html);
        $this->assertStringContainsString('"soil_moisture":{"available":true,"value":5,"formatted":"5 %"}', $html);
    }

    public function testMixedLightSensorKeepsStandardVisualization()
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertSame('', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $this->assertFormItemVisible($form, 'UseSensorTile');
        $status = $this->findFormItemByName($form, 'VisualizationStatus');
        $this->assertNotNull($status);
        $this->assertStringContainsString('Standard-Visualisierung', $status['caption']);

        IPS_SetProperty($iid, 'UseSensorTile', true);
        IPS_ApplyChanges($iid);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"sensor"', $html);
    }

    public function testTunableWhiteLightGetsDerivedWhiteColorVariable(): void
    {
        [$iid, $Debug] = $this->createTestInstance('TunableWhiteLight.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];

        $colorID = IPS_GetObjectIDByIdent('color', $iid);
        $this->assertNotFalse($colorID);
        $variable = IPS_GetVariable($colorID);
        $this->assertSame('', $variable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_COLOR, $variable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(0, $variable['VariablePresentation']['ENCODING'] ?? null);
        $this->assertSame(1, $variable['VariablePresentation']['COLOR_SPACE'] ?? null);
        $this->assertSame(0xFF9227, GetValue($colorID));

        $brightnessID = IPS_GetObjectIDByIdent('brightness', $iid);
        $this->assertNotFalse($brightnessID);
        $brightnessVariable = IPS_GetVariable($brightnessID);
        $this->assertSame('', $brightnessVariable['VariableProfile']);
        $brightnessPresentation = $brightnessVariable['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_SLIDER, $brightnessPresentation['PRESENTATION'] ?? null);
        $this->assertSame(0, $brightnessPresentation['MIN'] ?? null);
        $this->assertSame(100, $brightnessPresentation['MAX'] ?? null);
        $this->assertSame(' %', $brightnessPresentation['SUFFIX'] ?? null);
        $this->assertSame(2, $brightnessPresentation['USAGE_TYPE'] ?? null);
        $this->assertTrue($brightnessPresentation['PERCENTAGE'] ?? false);
        $this->assertSame('sun', $brightnessPresentation['ICON'] ?? null);
        $this->assertSame(100, GetValue($brightnessID));

        $kelvinID = IPS_GetObjectIDByIdent('color_temp_kelvin', $iid);
        $this->assertNotFalse($kelvinID);
        $presentation = IPS_GetVariable($kelvinID)['VariablePresentation'];
        $this->assertSame(1801, $presentation['MIN']);
        $this->assertSame(6535, $presentation['MAX']);

        $presetID = IPS_GetObjectIDByIdent('color_temp_presets', $iid);
        $this->assertNotFalse($presetID);
        $presetVariable = IPS_GetVariable($presetID);
        $this->assertSame('', $presetVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, $presetVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $presetOptions = json_decode($presetVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        $this->assertSame([153, 250, 370, 454, 555], array_column($presetOptions, 'Value'));
        $this->assertSame(['Sehr kalt', 'Kalt', 'Neutral', 'Warm', 'Sehr warm'], array_column($presetOptions, 'Caption'));

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'ColorTemperatureVisualization');

        IPS_SetProperty($iid, 'ColorTemperaturePresentationMin', 2202);
        IPS_SetProperty($iid, 'ColorTemperaturePresentationMax', 5000);
        IPS_ApplyChanges($iid);

        $presentation = IPS_GetVariable($kelvinID)['VariablePresentation'];
        $this->assertSame(2202, $presentation['MIN']);
        $this->assertSame(5000, $presentation['MAX']);

        $interface->ReceiveData(self::buildMqttRequest($topic, ['color_temp' => 153]));
        $this->assertNotSame(0xFF9227, GetValue($colorID));
    }

    public function testTunableWhiteLightUsesStandardVisualization(): void
    {
        [$iid, $debug] = $this->createTestInstance('TunableWhiteLight.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);

        $this->assertSame('', $interface->GetVisualizationTile());
        $this->assertNotFalse(IPS_GetObjectIDByIdent('color_temp_kelvin', $iid));
        $this->assertNotFalse(IPS_GetObjectIDByIdent('color_temp_presets', $iid));

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertNull($this->findFormItemByName($form, 'DisableTunableWhiteTile'));
        $this->assertFormItemHidden($form, 'VisualizationSettings');

        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $messageCount = count($interface->getMessages());
        $interface->ReceiveData(self::buildMqttRequest($topic, ['brightness' => 127]));
        $visualizationMessages = array_filter(
            array_slice($interface->getMessages(), $messageCount),
            static fn (array $message): bool => ($message['Message'] ?? null) === 10541
        );
        $this->assertCount(0, $visualizationMessages);
    }

    public function testColorLightUsesStandardVisualizationWithNativeColorPresentation(): void
    {
        [$iid, $debug] = $this->createTestInstance('ColorLight.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $colorID = IPS_GetObjectIDByIdent('color', $iid);
        $this->assertNotFalse($colorID);
        $this->assertSame('', $interface->GetVisualizationTile());
        $this->assertSame(VARIABLE_PRESENTATION_COLOR, IPS_GetVariable($colorID)['VariablePresentation']['PRESENTATION'] ?? null);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertNull($this->findFormItemByName($form, 'DisableColorLightTile'));
        $this->assertFormItemHidden($form, 'VisualizationSettings');

        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $messageCount = count($interface->getMessages());
        $interface->ReceiveData(self::buildMqttRequest($topic, ['color' => ['x' => 0.3, 'y' => 0.6]]));

        $visualizationMessages = array_values(array_filter(
            array_slice($interface->getMessages(), $messageCount),
            static fn (array $message): bool => ($message['Message'] ?? null) === 10541
        ));
        $this->assertCount(0, $visualizationMessages);
    }

    public function testPresetValuesAreDistributedUniquelyWithinExposeRange(): void
    {
        [$iid, $Debug] = $this->createTestInstance('TunableWhiteLight.json');
        $exposes = $Debug['Exposes'];

        foreach ($exposes as &$expose) {
            if (!isset($expose['features']) || !\is_array($expose['features'])) {
                continue;
            }
            foreach ($expose['features'] as &$feature) {
                if (($feature['property'] ?? '') === 'color_temp') {
                    // Z2M liefert fuer "warm" und "warmest" denselben Grenzwert.
                    $feature['value_min'] = 200;
                    $feature['value_max'] = 454;
                    $feature['presets'][0]['value'] = 200;
                    $feature['presets'][4]['value'] = 454;
                    // Sonderwerte ausserhalb des Bereichs duerfen nicht veraendert werden.
                    $feature['presets'][] = ['name' => 'previous', 'value' => 65535];
                }
            }
            unset($feature);
        }
        unset($expose);

        $presetID = IPS_GetObjectIDByIdent('color_temp_presets', $iid);
        $this->assertNotFalse($presetID);
        IPS_DeleteVariable($presetID);

        $this->writeStubAttributeArray($iid, 'Exposes', $exposes);
        IPS_RequestAction($iid, 'RefreshVariableSelection', true);
        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $this->assertSame(454, $catalog['color_temp_presets']['feature']['value_max'] ?? null);
        IPS_RequestAction($iid, 'ToggleVariableCreation', 'color_temp_presets');

        $presetID = IPS_GetObjectIDByIdent('color_temp_presets', $iid);
        $this->assertNotFalse($presetID);
        $presetVariable = IPS_GetVariable($presetID);
        $presetOptions = json_decode($presetVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        $this->assertSame([200, 250, 370, 412, 454, 65535], array_column($presetOptions, 'Value'));
        $this->assertSame(
            ['Sehr kalt', 'Kalt', 'Neutral', 'Warm', 'Sehr warm'],
            array_slice(array_column($presetOptions, 'Caption'), 0, 5)
        );
        $this->assertCount(6, array_unique(array_column($presetOptions, 'Value')));
    }

    public function testBrightnessPresentationRequiresWriteAccess(): void
    {
        [$iid] = $this->createTestInstance('ReadOnlyBrightness.json');

        $brightnessID = IPS_GetObjectIDByIdent('brightness', $iid);
        $this->assertNotFalse($brightnessID);

        $variable = IPS_GetVariable($brightnessID);
        $this->assertSame('', $variable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_VALUE_PRESENTATION, $variable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertNotSame(VARIABLE_PRESENTATION_SLIDER, $variable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(80, GetValue($brightnessID));
    }

    public function testVariableActionFollowsChangingFeatureWriteAccess(): void
    {
        [$iid] = $this->createTestInstance('TunableWhiteLight.json');
        $brightnessID = IPS_GetObjectIDByIdent('brightness', $iid);
        $this->assertNotFalse($brightnessID);
        $this->assertTrue(HasAction($brightnessID));

        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $synchronizeAction = new \ReflectionMethod($interface, 'synchronizeVariableAction');

        // Das aktuelle Feature ist verbindlich, auch wenn die gespeicherten Exposes noch beschreibbar sind.
        $synchronizeAction->invoke($interface, 'brightness', ['access' => 1]);
        $this->assertFalse(HasAction($brightnessID));

        $synchronizeAction->invoke($interface, 'brightness', ['access' => 7]);
        $this->assertTrue(HasAction($brightnessID));
    }

    public function testLocalStateConfigurationCanOnlyRestrictExposeAccess(): void
    {
        [$iid] = $this->createTestInstance('TunableWhiteLight.json');
        $brightnessID = IPS_GetObjectIDByIdent('brightness', $iid);
        $this->assertNotFalse($brightnessID);
        $this->assertTrue(HasAction($brightnessID));

        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $synchronizeStateAction = new \ReflectionMethod($interface, 'synchronizeStateFeatureAction');
        $feature = ['access' => 7];

        $synchronizeStateAction->invoke($interface, ['ident' => 'brightness', 'enableAction' => false], $feature);
        $this->assertFalse(HasAction($brightnessID));

        $synchronizeStateAction->invoke($interface, ['ident' => 'brightness', 'enableAction' => true], $feature);
        $this->assertTrue(HasAction($brightnessID));
        $synchronizeStateAction->invoke($interface, ['ident' => 'brightness', 'enableAction' => true], ['access' => 1]);
        $this->assertFalse(HasAction($brightnessID));
    }

    public function testDeletedPresetVariableIsImmediatelyRestoredFromCatalog(): void
    {
        [$iid] = $this->createTestInstance('TunableWhiteLight.json');

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $this->assertSame('color_temp', $catalog['color_temp_presets']['feature']['preset_property'] ?? null);
        $this->assertCount(5, $catalog['color_temp_presets']['feature']['presets'] ?? []);
        $this->assertSame(7, $catalog['color_temp_presets']['feature']['access'] ?? null);

        $presetID = IPS_GetObjectIDByIdent('color_temp_presets', $iid);
        $this->assertNotFalse($presetID);
        IPS_DeleteVariable($presetID);

        // Die Formularabfrage erkennt die Benutzerloeschung, darf die Variable aber nicht anlegen.
        IPS_GetConfigurationForm($iid);
        $this->assertFalse(@IPS_GetObjectIDByIdent('color_temp_presets', $iid));

        IPS_RequestAction($iid, 'ToggleVariableCreation', 'color_temp_presets');

        $presetID = IPS_GetObjectIDByIdent('color_temp_presets', $iid);
        $this->assertNotFalse($presetID);
        $presetVariable = IPS_GetVariable($presetID);
        $this->assertSame(VARIABLE_PRESENTATION_ENUMERATION, $presetVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame($iid, $presetVariable['VariableAction']);
        $presetOptions = json_decode($presetVariable['VariablePresentation']['OPTIONS'] ?? '[]', true);
        $this->assertSame([153, 250, 370, 454, 555], array_column($presetOptions, 'Value'));
        $this->assertSame(['Sehr kalt', 'Kalt', 'Neutral', 'Warm', 'Sehr warm'], array_column($presetOptions, 'Caption'));
        $this->assertSame(GetValue(IPS_GetObjectIDByIdent('color_temp', $iid)), GetValue($presetID));
    }

    public function testColorTemperatureVisualizationRequiresExposeSupport(): void
    {
        [$iid] = $this->createTestInstance('TunableWhiteLight.json');
        $this->assertNotFalse(IPS_GetObjectIDByIdent('color_temp_kelvin', $iid));

        $this->writeStubAttributeArray($iid, 'Exposes', [
            [
                'type'     => 'light',
                'features' => [
                    [
                        'name'      => 'state',
                        'label'     => 'State',
                        'access'    => 7,
                        'type'      => 'binary',
                        'property'  => 'state',
                        'value_on'  => 'ON',
                        'value_off' => 'OFF'
                    ],
                    [
                        'name'      => 'brightness',
                        'label'     => 'Brightness',
                        'access'    => 7,
                        'type'      => 'numeric',
                        'property'  => 'brightness',
                        'value_min' => 0,
                        'value_max' => 254
                    ]
                ]
            ]
        ]);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemHidden($form, 'ColorTemperatureVisualization');
    }

    public function testDeviceOptionsAreShownInConfigurationForm(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $this->writeStubAttributeArray($iid, 'DeviceOptions', [
            'transition'          => 1,
            'filtered_attributes' => ['battery']
        ]);
        $this->writeStubAttributeArray($iid, 'DeviceOptionDefinitions', [
            [
                'name'        => 'temperature_precision',
                'label'       => 'Temperature precision',
                'type'        => 'numeric',
                'description' => 'Controls the temperature precision.'
            ]
        ]);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'AdvancedDeviceSettings');
        $this->assertFormItemVisible($form, 'DeviceOptionsSettings');

        $editor = $this->findFormItemByName($form, 'DeviceOptionEditor');
        $this->assertSame('Select', $editor['type']);
        $byType = array_column($editor['options'], 'items', 'value');
        $this->assertSame('NumberSpinner', $byType['number'][0]['type']);
        $this->assertSame('CheckBox', $byType['boolean'][0]['type']);
        $this->assertSame('Select', $byType['select'][0]['type']);
        $this->assertSame('ValidationTextBox', $byType['text'][0]['type']);

        $list = $this->findFormItemByName($form, 'DeviceOptionList');
        $this->assertNotNull($list);
        $this->assertNotContains('action', array_column($list['columns'], 'name'));
        $callback = $list['onSelectionChanged'] ?? '';
        $this->assertStringContainsString("IPS_RequestAction(\$id, 'SelectDeviceOption'", $callback);
        $this->assertStringContainsString("\$DeviceOptionList['current']", $callback);
        $this->assertSame(1, substr_count($callback, 'IPS_RequestAction('));

        $filteredAttributes = $this->findDeviceOptionRow($list['values'], 'filtered_attributes');
        $this->assertNotNull($filteredAttributes);
        $this->assertSame('["battery"]', $filteredAttributes['current']);
        $this->assertArrayNotHasKey('action', $filteredAttributes);

        $temperaturePrecision = $this->findDeviceOptionRow($list['values'], 'temperature_precision');
        $this->assertNotNull($temperaturePrecision);
        $this->assertSame('Zahl', $temperaturePrecision['type']);

        $qos = $this->findDeviceOptionRow($list['values'], 'qos');
        $this->assertNotNull($qos);
        $this->assertSame('Auswahl', $qos['type']);

        $disabled = $this->findDeviceOptionRow($list['values'], 'disabled');
        $this->assertNotNull($disabled);
        $this->assertSame('Wahr/Falsch', $disabled['type']);

        $updateCheck = $this->findDeviceOptionRow($list['values'], 'disable_automatic_update_check');
        $this->assertNotNull($updateCheck);

        $homeassistant = $this->findDeviceOptionRow($list['values'], 'homeassistant');
        $this->assertNotNull($homeassistant);
        $this->assertSame('Objekt', $homeassistant['type']);
    }

    public function testSelectingDeviceOptionShowsBooleanEditor(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();

        $device->RequestAction('SelectDeviceOption', json_encode([
            'name'  => 'disabled',
            'value' => 'true'
        ]));

        $this->assertSame('disabled', $device->updatedFields['DeviceOptionName']['value']);
        $this->assertSame('boolean', $device->updatedFields['DeviceOptionEditor']['value']);
        $this->assertArrayNotHasKey('DeviceOptionValue', $device->updatedFields);
        $this->assertSame(true, $device->updatedFields['DeviceOptionBoolean']['value']);
        $this->assertSame('', $device->sentTopic);
        $this->assertSame('', $device->calledBridgeFunction);
    }

    public function testSelectingDeviceOptionShowsSelectEditor(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();

        $device->RequestAction('SelectDeviceOption', json_encode([
            'name'  => 'qos',
            'value' => '1'
        ]));

        $this->assertSame('select', $device->updatedFields['DeviceOptionEditor']['value']);
        $this->assertSame('1', $device->updatedFields['DeviceOptionSelect']['value']);

        $options = json_decode($device->updatedFields['DeviceOptionSelect']['options'], true);
        $this->assertSame(['null', '0', '1', '2'], array_column($options, 'value'));
    }

    public function testSelectingDeviceAttributeOptionShowsAttributeEditor(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    ['property' => 'state'],
                    ['property' => 'brightness'],
                    ['property' => 'color_temp']
                ]
            ]
        ]);

        $device->RequestAction('SelectDeviceOption', json_encode([
            'name'  => 'filtered_attributes',
            'value' => '["brightness"]'
        ]));

        $this->assertSame('attributes', $device->updatedFields['DeviceOptionEditor']['value']);
        $this->assertSame('["brightness"]', $device->updatedFields['DeviceOptionAttributeValue']['value']);

        $listValues = json_decode($device->updatedFields['DeviceOptionAttributeList']['values'], true);
        $this->assertSame(['brightness'], array_column($listValues, 'attribute'));

        $candidateOptions = json_decode($device->updatedFields['DeviceOptionAttributeCandidate']['options'], true);
        $this->assertSame(['color_temp', 'state'], array_column($candidateOptions, 'value'));
    }

    public function testDeviceAttributeOptionEditorAddsAndRemovesAttributes(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    ['property' => 'state'],
                    ['property' => 'brightness']
                ]
            ]
        ]);

        $device->RequestAction('AddDeviceOptionAttribute', json_encode([
            'attribute' => 'state',
            'value'     => '["brightness"]'
        ]));

        $this->assertSame(['brightness', 'state'], json_decode($device->updatedFields['DeviceOptionAttributeValue']['value'], true));

        $device->RequestAction('RemoveDeviceOptionAttribute', json_encode([
            'attribute' => 'brightness',
            'value'     => $device->updatedFields['DeviceOptionAttributeValue']['value']
        ]));

        $this->assertSame(['state'], json_decode($device->updatedFields['DeviceOptionAttributeValue']['value'], true));
    }

    public function testApplyingTypedDeviceOptionsSendsTypedValues(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();

        $device->RequestAction('ApplyDeviceOption', json_encode([
            'name'    => 'disabled',
            'editor'  => 'boolean',
            'boolean' => true
        ]));

        $this->assertSame('/bridge/request/device/options', $device->sentTopic);
        $this->assertSame(['disabled' => true], $device->sentPayload['options']);

        $device->RequestAction('ApplyDeviceOption', json_encode([
            'name'      => 'qos',
            'editor'    => 'select',
            'selection' => 'null'
        ]));

        $this->assertSame(['qos' => null], $device->sentPayload['options']);

        $device->RequestAction('ApplyDeviceOption', json_encode([
            'name'  => 'transition',
            'value' => 1.5
        ]));

        $this->assertSame(['transition' => 1.5], $device->sentPayload['options']);
    }

    public function testSelectingDeviceOptionPrefillsDecimalNumber(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->RequestAction('SelectDeviceOption', json_encode([
            'name'  => 'transition',
            'value' => '2.75'
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('number', $device->updatedFields['DeviceOptionEditor']['value']);
        $this->assertSame(2.75, $device->updatedFields['DeviceOptionNumber']['value']);
        $this->assertArrayNotHasKey('DeviceOptionValue', $device->updatedFields);
    }

    public function testRetentionHintUsesTheZigbee2MqttVersionOnTheMatchingGateway(): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', $library);
        $deviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = $this->createDeviceOptionFormTestDouble($deviceID);
        foreach ([5, 4] as $version) {
            $gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
            $bridge = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
            IPS_SetProperty($bridge, 'MQTTBaseTopic', 'zigbee2mqtt');
            IPS_ApplyChanges($bridge);
            IPS_ConnectInstance($bridge, $gateway);
            $this->writeStubAttributeArray($bridge, 'ReportedMqttProtocol', [
                'baseTopic' => 'zigbee2mqtt', 'gateway' => $gateway, 'version' => $version
            ]);
            if ($version === 4) {
                IPS_ConnectInstance($deviceID, $gateway);
            }
        }

        $retention = '{"name":"retention","value":"60"}';
        $device->RequestAction('SelectDeviceOption', $retention);
        $this->assertTrue($device->updatedFields['DeviceOptionRetentionHint']['visible']);
        $this->assertStringContainsString('last reported MQTT 3', $device->updatedFields['DeviceOptionRetentionHint']['caption']);
        $this->assertSame(60.0, $device->updatedFields['DeviceOptionNumber']['value']);

        $this->writeStubAttributeArray($bridge, 'ReportedMqttProtocol', [
            'baseTopic' => 'zigbee2mqtt', 'gateway' => $gateway, 'version' => 5
        ]);
        $device->RequestAction('SelectDeviceOption', $retention);
        $this->assertStringContainsString('last reported MQTT 5', $device->updatedFields['DeviceOptionRetentionHint']['caption']);
        $this->writeStubAttributeArray($bridge, 'ReportedMqttProtocol', []);
        $device->RequestAction('SelectDeviceOption', $retention);
        $this->assertStringContainsString('unknown', $device->updatedFields['DeviceOptionRetentionHint']['caption']);
        $device->RequestAction('SelectDeviceOption', '{"name":"retain"}');
        $this->assertFalse($device->updatedFields['DeviceOptionRetentionHint']['visible']);
        $this->assertSame('', $device->sentTopic);
    }

    public function testBindingAndReportingEndpointsAreShownInConfigurationForm(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $this->writeStubAttributeArray($iid, 'DeviceEndpoints', [
            '1' => [
                'id'                    => '1',
                'name'                  => 'left',
                'bindings'              => [
                    ['cluster' => 'genOnOff', 'target' => ['type' => 'group', 'id' => 1]],
                    ['cluster' => ['name' => 'genLevelCtrl'], 'target' => ['type' => 'endpoint', 'deviceIeeeAddress' => '0xabcd', 'endpointID' => 2]]
                ],
                'configured_reportings' => [
                    [
                        'cluster'                 => 'genOnOff',
                        'attribute'               => 'onOff',
                        'minimum_report_interval' => 5,
                        'maximum_report_interval' => 3600,
                        'reportable_change'       => 1
                    ],
                    [
                        'cluster'               => ['name' => 'msTemperatureMeasurement'],
                        'attributeName'         => 'measuredValue',
                        'minimumReportInterval' => 10,
                        'maximumReportInterval' => 600,
                        'reportableChange'      => 25
                    ]
                ],
                'clusters'              => [
                    'input'  => ['genOnOff', 'genBasic'],
                    'output' => ['genLevelCtrl'],
                    'scenes' => []
                ]
            ]
        ]);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'BindingReportingSettings');
        $this->assertFormItemHidden($form, 'EndpointDataHint');

        $list = $this->findFormItemByName($form, 'EndpointList');
        $this->assertNotNull($list);

        $endpoint = $this->findEndpointRow($list['values'], '1');
        $this->assertNotNull($endpoint);
        $this->assertSame('left', $endpoint['name']);
        $this->assertSame('genOnOff, genBasic', $endpoint['input']);
        $this->assertSame('genLevelCtrl', $endpoint['output']);
        $this->assertSame('2', $endpoint['bindings']);
        $this->assertSame('2', $endpoint['reportings']);

        $bindingList = $this->findFormItemByName($form, 'BindingOverviewList');
        $this->assertNotNull($bindingList);
        $this->assertTrue($bindingList['visible']);
        $this->assertCount(2, $bindingList['values']);
        $this->assertSame('1', $bindingList['values'][0]['source_endpoint']);
        $this->assertSame('genOnOff', $bindingList['values'][0]['cluster']);
        $this->assertSame('1', $bindingList['values'][0]['target']);
        $this->assertSame('', $bindingList['values'][0]['target_endpoint']);
        $this->assertSame('genLevelCtrl', $bindingList['values'][1]['cluster']);
        $this->assertSame('0xabcd', $bindingList['values'][1]['target']);
        $this->assertSame('2', $bindingList['values'][1]['target_endpoint']);

        $reportingList = $this->findFormItemByName($form, 'ReportingOverviewList');
        $this->assertNotNull($reportingList);
        $this->assertTrue($reportingList['visible']);
        $this->assertCount(2, $reportingList['values']);
        $this->assertSame('1', $reportingList['values'][0]['endpoint']);
        $this->assertSame('genOnOff', $reportingList['values'][0]['cluster']);
        $this->assertSame('onOff', $reportingList['values'][0]['attribute']);
        $this->assertSame('5 s', $reportingList['values'][0]['minimum_interval']);
        $this->assertSame('3600 s', $reportingList['values'][0]['maximum_interval']);
        $this->assertSame('1', $reportingList['values'][0]['reportable_change']);
        $this->assertSame('msTemperatureMeasurement', $reportingList['values'][1]['cluster']);
        $this->assertSame('measuredValue', $reportingList['values'][1]['attribute']);
    }

    public function testBindingAndReportingRowSelectionOnlyPrefillsFormFields(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $endpoints = [
            '1' => [
                'id'                    => '1',
                'clusters'              => ['input' => ['6'], 'output' => []],
                'bindings'              => [
                    ['cluster' => 8, 'target' => ['type' => 'endpoint', 'ieee_address' => '0x00124b0000000002', 'endpoint' => 2]],
                    ['cluster' => 6, 'target' => ['type' => 'group', 'id' => 901]],
                    ['cluster' => 6, 'target' => ['type' => 'group', 'id' => 27]]
                ],
                'configured_reportings' => [
                    ['cluster' => 6, 'attribute' => 'onOff', 'minimumReportInterval' => 0, 'maximum_report_interval' => 300, 'reportableChange' => 0]
                ]
            ]
        ];
        $this->writeStubAttributeArray($iid, 'DeviceEndpoints', $endpoints);
        $form = json_decode(IPS_GetConfigurationForm($iid), true, 512, JSON_THROW_ON_ERROR);
        $binding = $this->findFormItemByName($form, 'BindingOverviewList');
        $reporting = $this->findFormItemByName($form, 'ReportingOverviewList');
        $this->assertStringContainsString("'SelectExistingBinding'", $binding['onSelectionChanged'] ?? '');
        $this->assertStringContainsString("'SelectExistingReporting'", $reporting['onSelectionChanged'] ?? '');

        $device = $this->createDeviceOptionFormTestDouble();
        $device->setAttributeArrayForTest('DeviceEndpoints', $endpoints);
        $device->RequestAction('SelectExistingBinding', $binding['values'][0]['selection']);
        $this->assertSame('1', $device->updatedFields['BindingWizardEndpoint']['value']);
        $this->assertSame('0x00124b0000000002', $device->updatedFields['BindingWizardTarget']['value']);
        $this->assertSame('2', $device->updatedFields['BindingWizardTargetEndpoint']['value']);
        $this->assertSame('genLevelCtrl', $device->updatedFields['BindingWizardCluster']['value']);
        $this->assertSame('1', $device->updatedFields['BindingSourceEndpoint']['value']);
        $this->assertSame('0x00124b0000000002', $device->updatedFields['BindingTarget']['value']);
        $this->assertSame('2', $device->updatedFields['BindingTargetEndpoint']['value']);
        $this->assertSame('genLevelCtrl', $device->updatedFields['BindingClusters']['value']);
        $this->assertContains('genLevelCtrl', array_column(json_decode($device->updatedFields['BindingClusters']['options'], true), 'value'));
        $this->assertContains('0x00124b0000000002', array_column(json_decode($device->updatedFields['BindingTarget']['options'], true), 'value'));

        $device->RequestAction('SelectExistingBinding', $binding['values'][1]['selection']);
        $this->assertSame('default_bind_group', $device->updatedFields['BindingTarget']['value']);
        $this->assertSame('', $device->updatedFields['BindingTargetEndpoint']['value']);

        $device->RequestAction('SelectExistingBinding', $binding['values'][2]['selection']);
        $this->assertSame('', $device->updatedFields['BindingTarget']['value']);
        $this->assertSame('genOnOff', $device->updatedFields['BindingClusters']['value']);

        $device->RequestAction('SelectExistingReporting', $reporting['values'][0]['selection']);
        $this->assertSame('1', $device->updatedFields['ReportingEndpoint']['value']);
        $this->assertSame('genOnOff', $device->updatedFields['ReportingCluster']['value']);
        $this->assertSame('onOff', $device->updatedFields['ReportingAttribute']['value']);
        $this->assertSame(0, $device->updatedFields['ReportingMinimumInterval']['value']);
        $this->assertSame(300, $device->updatedFields['ReportingMaximumInterval']['value']);
        $this->assertSame('0', $device->updatedFields['ReportingReportableChange']['value']);
        $this->assertFalse($device->updatedFields['ReportingUseOptions']['value']);
        $this->assertSame('', $device->updatedFields['ReportingOptions']['value']);

        $updatedFields = $device->updatedFields;
        $device->RequestAction('SelectExistingBinding', '');
        $device->RequestAction('SelectExistingReporting', '');
        $this->assertSame($updatedFields, $device->updatedFields);
        $this->assertSame('', $device->calledBridgeFunction);
        $this->assertSame('', $device->sentTopic);
    }

    public function testBindingFormProvidesEndpointAndTargetSelections(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $baseTopic = IPS_GetProperty($iid, 'MQTTBaseTopic');
        $this->writeStubAttributeArray($iid, 'DeviceEndpoints', [
            '1'   => [
                'id'       => '1',
                'name'     => 'left',
                'clusters' => ['input' => ['6'], 'output' => []]
            ],
            '242' => [
                'id'       => '242',
                'name'     => 'green-power',
                'clusters' => ['input' => [], 'output' => ['greenPower']]
            ]
        ]);

        $targetDeviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetName($targetDeviceID, 'Target Device');
        IPS_SetProperty($targetDeviceID, 'MQTTBaseTopic', $baseTopic);
        IPS_SetProperty($targetDeviceID, 'MQTTTopic', 'Binding/Target/Device');
        IPS_ApplyChanges($targetDeviceID);

        $targetGroupID = IPS_CreateInstance('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}');
        IPS_SetName($targetGroupID, 'Target Group');
        IPS_SetProperty($targetGroupID, 'MQTTBaseTopic', $baseTopic);
        IPS_SetProperty($targetGroupID, 'MQTTTopic', 'Binding/Target/Group');
        IPS_ApplyChanges($targetGroupID);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);

        $endpointSelect = $this->findFormItemByName($form, 'BindingSourceEndpoint');
        $this->assertNotNull($endpointSelect);
        $this->assertSame('Select', $endpointSelect['type']);
        $endpointValues = array_column($endpointSelect['options'], 'value');
        $this->assertContains('', $endpointValues);
        $this->assertContains('1', $endpointValues);
        $this->assertContains('242', $endpointValues);
        $this->assertStringContainsString('UpdateBindingClusters', $endpointSelect['onChange'] ?? '');

        $targetSelect = $this->findFormItemByName($form, 'BindingTarget');
        $this->assertNotNull($targetSelect);
        $this->assertSame('Select', $targetSelect['type']);
        $targetValues = array_column($targetSelect['options'], 'value');
        $this->assertContains('', $targetValues);
        $this->assertContains('Binding/Target/Device', $targetValues);
        $this->assertContains('Binding/Target/Group', $targetValues);
        $this->assertStringContainsString('UpdateBindingClusters', $targetSelect['onChange'] ?? '');

        $clusterSelect = $this->findFormItemByName($form, 'BindingClusters');
        $this->assertNotNull($clusterSelect);
        $this->assertSame('Select', $clusterSelect['type']);
        $clusterValues = array_column($clusterSelect['options'], 'value');
        $this->assertContains('', $clusterValues);
        $this->assertContains('genOnOff', $clusterValues);
        $this->assertNotContains('greenPower', $clusterValues);

        $wizardEndpoint = $this->findFormItemByName($form, 'BindingWizardEndpoint');
        $wizardTarget = $this->findFormItemByName($form, 'BindingWizardTarget');
        $this->assertSame($endpointSelect['options'], $wizardEndpoint['options']);
        $this->assertSame($targetSelect['options'], $wizardTarget['options']);
        $this->assertStringContainsString('UpdateBindingWizardClusters', $wizardTarget['onChange']);

        $reportingEndpointSelect = $this->findFormItemByName($form, 'ReportingEndpoint');
        $this->assertNotNull($reportingEndpointSelect);
        $this->assertSame('Select', $reportingEndpointSelect['type']);
        $this->assertContains('1', array_column($reportingEndpointSelect['options'], 'value'));
        $this->assertStringContainsString('UpdateReportingSelection', $reportingEndpointSelect['onChange'] ?? '');

        $reportingClusterSelect = $this->findFormItemByName($form, 'ReportingCluster');
        $this->assertNotNull($reportingClusterSelect);
        $this->assertSame('Select', $reportingClusterSelect['type']);
        $reportingClusterValues = array_column($reportingClusterSelect['options'], 'value');
        $this->assertContains('genOnOff', $reportingClusterValues);
        $this->assertNotContains('greenPower', $reportingClusterValues);
        $this->assertStringContainsString('UpdateReportingSelection', $reportingClusterSelect['onChange'] ?? '');

        $reportingAttributeSelect = $this->findFormItemByName($form, 'ReportingAttribute');
        $this->assertNotNull($reportingAttributeSelect);
        $this->assertSame('Select', $reportingAttributeSelect['type']);
        $this->assertContains('onOff', array_column($reportingAttributeSelect['options'], 'value'));

        $bindingList = $this->findFormItemByName($form, 'BindingOverviewList');
        $this->assertNotNull($bindingList);
        $this->assertTrue($bindingList['visible']);
        $this->assertSame('Keine Bindungen vorhanden', $bindingList['values'][0]['target']);

        $reportingList = $this->findFormItemByName($form, 'ReportingOverviewList');
        $this->assertNotNull($reportingList);
        $this->assertTrue($reportingList['visible']);
        $this->assertSame('Keine Reportings vorhanden', $reportingList['values'][0]['attribute']);
    }

    public function testBindingTargetOptionsDoNotRequestLiveLists(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();

        $method = new \ReflectionMethod($device, 'BuildBindingTargetOptions');
        $options = $method->invoke($device);

        $this->assertIsArray($options);
        $this->assertSame('', $device->sentTopic);
    }

    public function testBridgeLookupAndBindingTargetsRequireSameSplitter(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $baseTopic = IPS_GetProperty($iid, 'MQTTBaseTopic');
        $splitterID = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $otherSplitterID = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        IPS_ConnectInstance($iid, $splitterID);

        $foreignBridgeID = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS_SetProperty($foreignBridgeID, 'MQTTBaseTopic', $baseTopic);
        IPS_ApplyChanges($foreignBridgeID);
        IPS_ConnectInstance($foreignBridgeID, $otherSplitterID);

        $ownedBridgeID = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
        IPS_SetProperty($ownedBridgeID, 'MQTTBaseTopic', $baseTopic);
        IPS_ApplyChanges($ownedBridgeID);
        IPS_ConnectInstance($ownedBridgeID, $splitterID);

        $ownedDeviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetConfiguration($ownedDeviceID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => 'Binding/Owned/Device'
        ]));
        IPS_ApplyChanges($ownedDeviceID);
        IPS_ConnectInstance($ownedDeviceID, $splitterID);

        $foreignDeviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        IPS_SetConfiguration($foreignDeviceID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => 'Binding/Foreign/Device'
        ]));
        IPS_ApplyChanges($foreignDeviceID);
        IPS_ConnectInstance($foreignDeviceID, $otherSplitterID);

        $ownedGroupID = IPS_CreateInstance('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}');
        IPS_SetConfiguration($ownedGroupID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => 'Binding/Owned/Group'
        ]));
        IPS_ApplyChanges($ownedGroupID);
        IPS_ConnectInstance($ownedGroupID, $splitterID);

        $foreignGroupID = IPS_CreateInstance('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}');
        IPS_SetConfiguration($foreignGroupID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => 'Binding/Foreign/Group'
        ]));
        IPS_ApplyChanges($foreignGroupID);
        IPS_ConnectInstance($foreignGroupID, $otherSplitterID);

        $device = IPS\InstanceManager::getInstanceInterface($iid);
        $bridgeMethod = new \ReflectionMethod($device, 'FindMatchingBridgeInstanceID');
        $this->assertSame($ownedBridgeID, $bridgeMethod->invoke($device));

        $targetMethod = new \ReflectionMethod($device, 'BuildBindingTargetOptions');
        $targetValues = array_column($targetMethod->invoke($device), 'value');
        $this->assertContains('Binding/Owned/Device', $targetValues);
        $this->assertContains('Binding/Owned/Group', $targetValues);
        $this->assertNotContains('Binding/Foreign/Device', $targetValues);
        $this->assertNotContains('Binding/Foreign/Group', $targetValues);
    }

    public function testBindingClusterSelectionUpdatesForSelectedEndpoint(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setAttributeArrayForTest('DeviceEndpoints', [
            '1'   => [
                'id'       => '1',
                'name'     => 'left',
                'clusters' => ['input' => ['genBasic'], 'output' => ['8']]
            ],
            '242' => [
                'id'       => '242',
                'name'     => 'green-power',
                'clusters' => ['input' => [], 'output' => ['greenPower']]
            ]
        ]);

        $device->RequestAction('UpdateBindingClusters', json_encode([
            'endpoint' => '1',
            'target'   => '',
            'cluster'  => ''
        ]));

        $options = json_decode($device->updatedFields['BindingClusters']['options'], true);
        $this->assertIsArray($options);
        $clusterValues = array_column($options, 'value');
        $this->assertContains('', $clusterValues);
        $this->assertContains('genLevelCtrl', $clusterValues);
        $this->assertNotContains('genBasic', $clusterValues);
        $this->assertNotContains('greenPower', $clusterValues);

        $device->updatedFields = [];
        $device->RequestAction('UpdateBindingWizardClusters', json_encode([
            'endpoint' => '1',
            'target'   => '',
            'cluster'  => ''
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(['BindingWizardCluster'], array_keys($device->updatedFields));
        $this->assertSame($options, json_decode($device->updatedFields['BindingWizardCluster']['options'], true));
        $this->assertSame('genLevelCtrl', $device->updatedFields['BindingWizardCluster']['value']);
        $this->assertSame('', $device->calledBridgeFunction);
        $this->assertSame('', $device->sentTopic);
    }

    public function testBindingWizardDisablesOnlyProvenClusterMismatches(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setAttributeArrayForTest('DeviceEndpoints', [
            '1' => ['clusters' => ['input' => ['genLevelCtrl'], 'output' => ['genOnOff']]]
        ]);
        $device->cachedNetworkDevices = [[
            'friendly_name' => 'Binding/Target/Device',
            'type'          => 'Router',
            'endpoints'     => [
                '1' => ['clusters' => ['input' => ['genOnOff'], 'output' => ['genLevelCtrl']]],
                '2' => ['clusters' => ['input' => [], 'output' => ['genOnOff']]],
                '3' => ['clusters' => ['input' => []]]
            ]
        ]];

        $selection = ['endpoint' => '1', 'target' => 'Binding/Target/Device', 'cluster' => 'genOnOff'];
        foreach (['1' => [], '2' => ['genLevelCtrl', 'genOnOff'], '3' => ['genOnOff'], '' => []] as $endpoint => $disabled) {
            $device->RequestAction('UpdateBindingWizardClusters', json_encode($selection + ['target_endpoint' => (string) $endpoint], JSON_THROW_ON_ERROR));
            $options = json_decode($device->updatedFields['BindingWizardCluster']['options'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(['', 'genLevelCtrl', 'genOnOff'], array_column($options, 'value'));
            $this->assertSame($disabled, array_column(array_filter($options, static fn (array $option): bool => ($option['enabled'] ?? true) === false), 'value'));
            $this->assertNotContains($device->updatedFields['BindingWizardCluster']['value'], $disabled);
        }

        $device->cachedNetworkDevices[0]['type'] = 'Coordinator';
        $device->RequestAction('UpdateBindingWizardClusters', json_encode($selection + ['target_endpoint' => '2'], JSON_THROW_ON_ERROR));
        $options = json_decode($device->updatedFields['BindingWizardCluster']['options'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], array_column($options, 'enabled'));
        $this->assertSame('', $device->calledBridgeFunction);
        $this->assertSame('', $device->sentTopic);
    }

    public function testBindingWizardOnlyBindsAfterReview(): void
    {
        [$id] = $this->createTestInstance('MixedLightSensor.json');
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = true;
        $form = json_decode(IPS_GetConfigurationForm($id), true, 512, JSON_THROW_ON_ERROR);
        $wizard = $this->findFormItemByName($form, 'BindingWizard');
        $this->assertNotNull($wizard);
        $this->assertSame('PopupButton', $wizard['type']);
        $this->assertArrayNotHasKey('onClick', $wizard);
        $this->assertCount(3, $wizard['popup']['pages']);

        [$sourceAndTarget, $clusters, $review] = $wizard['popup']['pages'];
        $this->assertArrayNotHasKey('onConfirm', $sourceAndTarget);
        $this->assertArrayNotHasKey('onConfirm', $clusters);
        $this->assertArrayNotHasKey('onUndo', $sourceAndTarget);
        $this->assertArrayNotHasKey('onUndo', $clusters);
        $reviewCode = implode("\n", $review['items']);
        foreach (['$BindingWizardEndpoint', '$BindingWizardTarget', '$BindingWizardTargetEndpoint', '$BindingWizardCluster'] as $field) {
            $this->assertStringContainsString($field, $reviewCode);
            $this->assertStringContainsString($field, $review['onConfirm']);
        }
        $this->assertSame(1, substr_count(json_encode($form, JSON_THROW_ON_ERROR), "'ApplyBinding'"));
        $this->assertStringContainsString("'ApplyBinding'", $review['onConfirm']);
        $this->assertStringNotContainsString('ApplyUnbinding', json_encode($wizard, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('ClearBindings', json_encode($wizard, JSON_THROW_ON_ERROR));
        $this->assertSame('', $device->calledBridgeFunction);

        $device->RequestAction('ApplyBinding', json_encode([
            'endpoint'        => '1',
            'target'          => 'Binding/Target/Device',
            'target_endpoint' => '2',
            'clusters'        => 'genOnOff'
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('BindWithOptions', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten', 'Binding/Target/Device', 'genOnOff', false, '1', '2'], $device->calledBridgeArguments);
        $this->assertTrue($device->updatedFields['BindingResult']['visible']);
    }

    public function testClearBindingsFormCallsMatchingBridgeWithDeviceTopic(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = true;

        $device->RequestAction('ClearBindings', true);

        $this->assertSame('ClearBinds', $device->calledBridgeFunction);
        $this->assertSame(['Flur/Beleuchtung/Unten'], $device->calledBridgeArguments);
    }

    public function testBindingClusterSelectionUsesGroupMemberClusters(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->sendDataResponses = [
            'getDevices' => [
                'list' => [
                    [
                        'friendly_name' => 'Binding/Target/Member',
                        'ieeeAddr'      => '0x1234',
                        'endpoints'     => [
                            '1' => [
                                'id'       => '1',
                                'clusters' => ['input' => ['genOnOff'], 'output' => []]
                            ],
                            '2' => [
                                'id'       => '2',
                                'clusters' => ['input' => ['lightingColorCtrl'], 'output' => []]
                            ]
                        ]
                    ]
                ]
            ],
            'getGroups'  => [
                'list' => [
                    [
                        'friendly_name' => 'Binding/Target/Group',
                        'members'       => [
                            ['device' => 'Binding/Target/Member', 'endpoint' => '1']
                        ],
                        'devices'       => []
                    ]
                ]
            ]
        ];

        $device->RequestAction('UpdateBindingClusters', json_encode([
            'endpoint' => '',
            'target'   => 'Binding/Target/Group',
            'cluster'  => ''
        ]));

        $options = json_decode($device->updatedFields['BindingClusters']['options'], true);
        $this->assertIsArray($options);
        $clusterValues = array_column($options, 'value');
        $this->assertContains('genOnOff', $clusterValues);
        $this->assertNotContains('lightingColorCtrl', $clusterValues);
    }

    public function testReportingSelectionUpdatesClusterAndAttributeOptions(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setAttributeArrayForTest('DeviceEndpoints', [
            '1' => [
                'id'                    => '1',
                'name'                  => 'power',
                'clusters'              => ['input' => ['2820', '1794'], 'output' => []],
                'configured_reportings' => [
                    [
                        'cluster'   => 'haElectricalMeasurement',
                        'attribute' => 'activePower'
                    ]
                ]
            ],
            '2' => [
                'id'       => '2',
                'name'     => 'switch',
                'clusters' => ['input' => ['6'], 'output' => []]
            ]
        ]);

        $device->RequestAction('UpdateReportingSelection', json_encode([
            'endpoint'  => '1',
            'cluster'   => 'haElectricalMeasurement',
            'attribute' => 'activePower'
        ]));

        $clusterOptions = json_decode($device->updatedFields['ReportingCluster']['options'], true);
        $this->assertIsArray($clusterOptions);
        $clusterValues = array_column($clusterOptions, 'value');
        $this->assertContains('haElectricalMeasurement', $clusterValues);
        $this->assertContains('seMetering', $clusterValues);
        $this->assertNotContains('genOnOff', $clusterValues);
        $this->assertSame('haElectricalMeasurement', $device->updatedFields['ReportingCluster']['value']);

        $attributeOptions = json_decode($device->updatedFields['ReportingAttribute']['options'], true);
        $this->assertIsArray($attributeOptions);
        $attributeValues = array_column($attributeOptions, 'value');
        $this->assertContains('activePower', $attributeValues);
        $this->assertContains('rmsVoltage', $attributeValues);
        $this->assertSame('activePower', $device->updatedFields['ReportingAttribute']['value']);
        $this->assertSame('', $device->calledBridgeFunction);
        $this->assertSame('', $device->sentTopic);
    }

    public function testReportingWizardConfiguresReportingOnFinalConfirmation(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');
        $device = $this->createDeviceOptionFormTestDouble();
        $device->bridgeFunctionResult = true;
        $form = json_decode(IPS_GetConfigurationForm($iid), true, 512, JSON_THROW_ON_ERROR);
        $wizard = $this->findFormItemByName($form, 'ReportingWizard');
        $this->assertNotNull($wizard);
        $this->assertSame('PopupButton', $wizard['type']);
        $this->assertArrayNotHasKey('onClick', $wizard);
        $this->assertCount(2, $wizard['popup']['pages']);

        [$target, $settings] = $wizard['popup']['pages'];
        $this->assertArrayNotHasKey('onConfirm', $target);
        $this->assertStringNotContainsString('ConfigureReporting', json_encode($target, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('ReadReporting', json_encode($target, JSON_THROW_ON_ERROR));
        $advancedOptions = $this->findFormItemByName($settings, 'ReportingUseOptions');
        $this->assertSame('CheckBox', $advancedOptions['type'] ?? null);
        $this->assertFalse($advancedOptions['value']);
        $this->assertNotNull($this->findFormItemByName($advancedOptions['items'], 'ReportingOptions'));
        $this->assertArrayNotHasKey('onChange', $advancedOptions);
        $this->assertStringContainsString("IPS_RequestAction(\$id, 'ConfigureReporting'", $settings['onConfirm']);
        $this->assertSame(1, substr_count(json_encode($form, JSON_THROW_ON_ERROR), "'ConfigureReporting'"));
        $this->assertSame('', $device->calledBridgeFunction);

        $device->RequestAction('ConfigureReporting', json_encode([
            'endpoint'  => '1',
            'cluster'   => 'haElectricalMeasurement',
            'attribute' => 'activePower',
            'minimum'   => 10,
            'maximum'   => 300,
            'change'    => '5',
            'options'   => '{"timeout":1000}'
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('ConfigureReporting', $device->calledBridgeFunction);
        $this->assertSame([
            'Flur/Beleuchtung/Unten', '1', 'haElectricalMeasurement', 'activePower', 10, 300, '5', '{"timeout":1000}'
        ], $device->calledBridgeArguments);
        $this->assertSame(true, $device->updatedFields['ReportingConfigurationResult']['visible']);
        $this->assertSame(
            $device->Translate('Zigbee2MQTT confirmed the reporting configuration.'),
            $device->updatedFields['ReportingConfigurationResult']['caption']
        );
    }

    public function testReportingConfigurationRejectsInvalidOptionsBeforeCallingBridge(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $notices = [];
        set_error_handler(static function (int $severity, string $message) use (&$notices): bool
        {
            $notices[] = $message;
            return true;
        }, E_USER_NOTICE);
        try {
            $device->RequestAction('ConfigureReporting', json_encode([
                'endpoint'  => '1',
                'cluster'   => 'haElectricalMeasurement',
                'attribute' => 'activePower',
                'options'   => '[]'
            ], JSON_THROW_ON_ERROR));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([$device->Translate('Options must be a JSON object.')], $notices);
        $this->assertSame('', $device->calledBridgeFunction);
        $this->assertSame('', $device->sentTopic);
        $this->assertSame(
            $device->Translate('Zigbee2MQTT did not confirm the reporting configuration.'),
            $device->updatedFields['ReportingConfigurationResult']['caption']
        );
    }

    public function testBindingAndReportingSectionShowsEndpointHintWhenEndpointDataIsMissing(): void
    {
        [$iid] = $this->createTestInstance('MixedLightSensor.json');

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'BindingReportingSettings');
        $this->assertFormItemVisible($form, 'EndpointDataHint');

        $list = $this->findFormItemByName($form, 'EndpointList');
        $this->assertNotNull($list);
        $this->assertSame([], $list['values']);
    }

    public function testObservedRouteShowsOnlyTheLatestMatchingDevicePath(): void
    {
        $id = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $ieee = '0x00124b0000000123';
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'house/z2m', 'MQTTTopic' => 'Kitchen/Sensor', 'IEEE' => $ieee]));
        IPS_ApplyChanges($id);
        $device = IPS\InstanceManager::getInstanceInterface($id);
        $device->BUFFER_MQTT_SUSPENDED = false;
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($this->findFormItemByName($form, 'DeviceObservedRoutePanel')['visible']);
        $this->assertSame('No path observed yet.', $this->findFormItemByName($form, 'DeviceObservedRoute')['caption']);

        $topic = 'house/z2m/SymconExtension/route/' . $ieee;
        $payload = [
            'ieee_address' => $ieee,
            'observed_at'  => 1795767600000,
            'hops'         => [
                ['network_address' => 0x2222, 'name' => 'Kitchen/Plug'],
                ['network_address' => 0x3333, 'name' => '']
            ]
        ];
        $send = static function (string $topic, array $payload) use ($device): void
        {
            $device->ReceiveData(json_encode(['Topic' => $topic, 'Payload' => bin2hex(json_encode($payload))]));
        };
        $send('other/z2m/SymconExtension/route/' . $ieee, $payload);
        $send($topic, ['ieee_address' => '0x00124b0000000999'] + $payload);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('No path observed yet.', $this->findFormItemByName($form, 'DeviceObservedRoute')['caption']);
        $send($topic, $payload);
        $send($topic, ['observed_at' => $payload['observed_at'] - 1, 'hops' => []] + $payload);
        $send($topic, ['observed_at' => $payload['observed_at'] + 1, 'hops' => [$payload['hops'][0], $payload['hops'][0]]] + $payload);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Kitchen/Sensor → Kitchen/Plug → 0x3333 → Koordinator', $this->findFormItemByName($form, 'DeviceObservedRoute')['caption']);
        $this->assertSame(
            sprintf('Beobachtet am %s', date('d.m.Y H:i:s', 1795767600)),
            $this->findFormItemByName($form, 'DeviceObservedRouteTime')['caption']
        );

        $send($topic, ['observed_at' => $payload['observed_at'] + 1, 'hops' => []] + $payload);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Kitchen/Sensor → Koordinator', $this->findFormItemByName($form, 'DeviceObservedRoute')['caption']);

        IPS_SetProperty($id, 'IEEE', '0x00124b0000000999');
        IPS_ApplyChanges($id);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('No path observed yet.', $this->findFormItemByName($form, 'DeviceObservedRoute')['caption']);
    }

    public function testDeviceRoutingTableUsesTheMatchingRouterAndDisplaysAllEntries(): void
    {
        $device = $this->createDeviceOptionFormTestDouble(IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}'));
        $device->deviceIeee = '0x00124b0000000123';
        $device->BUFFER_MQTT_SUSPENDED = false;
        $device->cachedNetworkDevices = [[
            'ieee_address' => $device->deviceIeee, 'type' => 'EndDevice', 'networkAddress' => 0x1234
        ]];
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($this->findFormItemByName($form, 'DeviceRoutingTablePanel')['visible']);
        $device->RequestAction('RefreshDeviceRoutingTable', true);
        $this->assertSame('', $device->sentTopic);

        $device->cachedNetworkDevices[0]['type'] = 'Router';
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($this->findFormItemByName($form, 'DeviceRoutingTablePanel')['visible']);
        $this->assertSame('', $device->sentTopic);
        $device->RequestAction('RefreshDeviceRoutingTable', true);
        $this->assertSame('/bridge/request/action', $device->sentTopic);
        $this->assertSame($device->deviceIeee, $device->sentPayload['params']['ieee_address']);
        $this->assertSame(0x1234, $device->sentPayload['params']['network_address']);
        $this->assertFalse($device->updatedFields['RefreshDeviceRoutingTable']['enabled']);

        $response = [
            'transaction' => $device->sentPayload['transaction'],
            'status'      => 'ok',
            'data'        => [0, ['routingTableEntries' => 2, 'startIndex' => 0, 'entryList' => [
                ['destinationAddress' => 0x91, 'nextHopAddress' => 0x1357, 'status' => 'INACTIVE'],
                ['destinationAddress' => 0x92, 'nextHopAddress' => 0x2468, 'status' => 'ACTIVE']
            ]]]
        ];
        $frame = ['Topic' => 'different-network/bridge/response/action', 'Payload' => bin2hex(json_encode($response))];
        $device->ReceiveData(json_encode($frame));
        $this->assertArrayNotHasKey('DeviceRoutingTableList', $device->updatedFields);
        $frame['Topic'] = 'zigbee2mqtt/bridge/response/action';
        $device->ReceiveData(json_encode($frame));

        $rows = [
            ['destination' => '0x0091', 'next_hop' => '0x1357', 'status' => $device->Translate('Inactive')],
            ['destination' => '0x0092', 'next_hop' => '0x2468', 'status' => $device->Translate('Active')]
        ];
        $this->assertSame($rows, json_decode($device->updatedFields['DeviceRoutingTableList']['values'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertTrue($device->updatedFields['RefreshDeviceRoutingTable']['enabled']);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($rows, $this->findFormItemByName($form, 'DeviceRoutingTableList')['values']);
        $this->assertFalse($device->updateDeviceInfoCalled);

        $device->RequestAction('RefreshDeviceRoutingTable', true);
        $frame['Payload'] = bin2hex(json_encode([
            'transaction' => $device->sentPayload['transaction'],
            'status'      => 'error',
            'error'       => '{"target":4660,"zdoResponseClusterId":32818} timed out after 15000ms',
            'data'        => []
        ]));
        $device->ReceiveData(json_encode($frame));
        $this->assertSame(
            $device->Translate('The router did not respond to the routing table request.'),
            $device->updatedFields['DeviceMaintenanceMessageText']['caption']
        );
        $this->assertTrue($device->updatedFields['RefreshDeviceRoutingTable']['enabled']);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($rows, $this->findFormItemByName($form, 'DeviceRoutingTableList')['values']);
    }

    public function testInterviewReportingMeterShowsSixMeasurementsFromTenRows(): void
    {
        $deviceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = $this->createDeviceOptionFormTestDouble($deviceID);
        $rows = [];
        foreach ([
            ['genOnOff', 'onOff', 1],
            ['haElectricalMeasurement', 'activePower', 5],
            ['haElectricalMeasurement', 'rmsCurrent', 50],
            ['haElectricalMeasurement', 'rmsVoltage', 5],
            ['seMetering', 'currentSummDelivered', [0, 10]],
            ['seMetering', 'currentSummDelivered', 100]
        ] as [$cluster, $attribute, $change]) {
            $rows[] = [
                'cluster'               => ['name' => $cluster],
                'attribute'             => ['name' => $attribute],
                'minimumReportInterval' => $cluster === 'genOnOff' ? 0 : 10,
                'maximumReportInterval' => 65000,
                'reportableChange'      => $change
            ];
        }
        $rows = array_merge($rows, \array_slice($rows, 0, 4));
        $device->setAttributeArrayForTest('DeviceEndpoints', [1 => ['configured_reportings' => $rows]]);
        $form = json_decode($device->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $overview = $this->findFormItemByName($form, 'ReportingOverviewList')['values'];
        $this->assertSame(['onOff', 'activePower', 'rmsCurrent', 'rmsVoltage', 'currentSummDelivered', 'currentSummDelivered'], array_column($overview, 'attribute'));
        $this->assertSame('6', $this->findFormItemByName($form, 'EndpointList')['values'][0]['reportings']);
        $this->assertSame($rows, $device->getAttributeArrayForTest('DeviceEndpoints')[1]['configured_reportings']);
    }

    public function testInterviewReportingKeepsUnknownAttributesAndDistinctMeasurements(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $row = [
            'cluster'               => ['name' => 'haElectricalMeasurement', 'ID' => 2820],
            'minimumReportInterval' => 10,
            'maximumReportInterval' => 65000,
            'reportableChange'      => 5
        ];
        $power = $row + ['attribute' => ['name' => 'activePower', 'ID' => 1291]];
        $voltage = $row + ['attribute' => ['name' => 'rmsVoltage', 'ID' => 1285]];
        $meter = ['cluster' => 'seMetering', 'attribute' => 0];
        $rows = [$power, $voltage, array_reverse($power), $row, $row,
            $meter + ['reportable_change' => [0, 10]], $meter + ['reportable_change' => 100]];
        $device->setAttributeArrayForTest('DeviceEndpoints', [1 => ['configured_reportings' => $rows]]);
        $device->RequestAction('RefreshBindingReportingInfo', true);
        $overview = json_decode($device->updatedFields['ReportingOverviewList']['values'], true);
        $this->assertSame(['activePower', 'rmsVoltage', '', '', '0', '0'], array_column($overview, 'attribute'));
        $this->assertSame('rmsVoltage', json_decode($overview[1]['selection'], true)['attribute']);
        $this->assertSame(['[0,10]', '100'], array_column(\array_slice($overview, -2), 'reportable_change'));
        $endpoints = json_decode($device->updatedFields['EndpointList']['values'], true);
        $this->assertSame('6', $endpoints[0]['reportings']);
        $this->assertSame($rows, $device->getAttributeArrayForTest('DeviceEndpoints')[1]['configured_reportings']);
    }

    public function testInterviewReportingIgnoresOnlyIdenticalRowsWithoutManufacturerCode(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $row = ['cluster' => 'genOnOff', 'attribute' => 'onOff', 'minimum_report_interval' => 1, 'maximum_report_interval' => 60];
        $rows = [$row, $row + ['manufacturerCode'                                              => null], $row + ['manufacturer_code' => null], $row + ['manufacturer_code' => 0],
            $row + ['manufacturerCode' => 123], array_replace($row, ['maximum_report_interval' => 120])];
        $device->setAttributeArrayForTest('DeviceEndpoints', [
            1 => ['id' => '1', 'configured_reportings' => $rows],
            2 => ['id' => '2', 'configured_reportings' => [$row]]
        ]);
        $device->RequestAction('RefreshBindingReportingInfo', true);
        $reportings = json_decode($device->updatedFields['ReportingOverviewList']['values'], true);
        $this->assertSame(['1', '1', '1', '1', '2'], array_column($reportings, 'endpoint'));
        $endpoints = json_decode($device->updatedFields['EndpointList']['values'], true);
        $this->assertSame(['4', '1'], array_column($endpoints, 'reportings'));
        $this->assertSame($rows, $device->getAttributeArrayForTest('DeviceEndpoints')[1]['configured_reportings']);
    }

    public function testRefreshBindingReportingUsesBridgeCacheWithoutDeviceInfoRequest(): void
    {
        $device = $this->createDeviceOptionFormTestDouble();
        $device->setAttributeArrayForTest('DeviceEndpoints', [
            '11' => [
                'id'       => '11',
                'bindings' => [],
                'clusters' => [
                    'input'  => ['genOnOff'],
                    'output' => ['genOnOff']
                ]
            ]
        ]);
        $device->cachedEndpoints = [
            '11' => [
                'id'       => '11',
                'bindings' => [
                    ['cluster' => 'genOnOff', 'target' => ['type' => 'endpoint', 'deviceIeeeAddress' => '0xabcd', 'endpointID' => 1]]
                ]
            ]
        ];

        $device->RequestAction('RefreshBindingReportingInfo', true);

        $endpoints = $device->getAttributeArrayForTest('DeviceEndpoints');
        $this->assertSame('genOnOff', $endpoints['11']['bindings'][0]['cluster']);

        $bindingRows = json_decode($device->updatedFields['BindingOverviewList']['values'], true);
        $this->assertIsArray($bindingRows);
        $this->assertSame('genOnOff', $bindingRows[0]['cluster']);
        $this->assertSame('0xabcd', $bindingRows[0]['target']);
        $this->assertFalse($device->updateDeviceInfoCalled);
    }

    public function testColorCompositeCatalogUsesSingleColorVariable()
    {
        [$iid, $Debug] = $this->createTestInstance('MixedLightSensor.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];

        $exposes = $Debug['Exposes'];
        $exposes[0]['features'][] = [
            'name'     => 'color_xy',
            'label'    => 'Color (X/Y)',
            'access'   => 7,
            'type'     => 'composite',
            'property' => 'color',
            'features' => [
                ['name' => 'x', 'label' => 'X', 'access' => 7, 'type' => 'numeric', 'property' => 'x'],
                ['name' => 'y', 'label' => 'Y', 'access' => 7, 'type' => 'numeric', 'property' => 'y']
            ]
        ];
        $exposes[0]['features'][] = [
            'name'     => 'color_hs',
            'label'    => 'Color (HS)',
            'access'   => 7,
            'type'     => 'composite',
            'property' => 'color',
            'features' => [
                ['name' => 'hue', 'label' => 'Hue', 'access' => 7, 'type' => 'numeric', 'property' => 'hue'],
                ['name' => 'saturation', 'label' => 'Saturation', 'access' => 7, 'type' => 'numeric', 'property' => 'saturation']
            ]
        ];

        $staleColorSubFeatures = [
            'color__x',
            'color__y',
            'color__hue',
            'color__saturation'
        ];

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        foreach ($staleColorSubFeatures as $ident) {
            $catalog[$ident] = [
                'ident'    => $ident,
                'property' => $ident,
                'label'    => $ident,
                'source'   => 'expose',
                'type'     => 'numeric',
                'created'  => false
            ];
        }
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);
        $this->writeStubAttributeArray($iid, 'DisabledVariables', ['color__x']);
        $this->writeStubAttributeArray($iid, 'DeletedVariables', ['color__y']);

        $interface->ReceiveData(self::buildMqttRequest($topic, ['exposes' => $exposes]));

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        $this->assertArrayHasKey('color', $catalog);
        $colorID = @IPS_GetObjectIDByIdent('color', $iid);
        $this->assertNotFalse($colorID);
        $colorVariable = IPS_GetVariable($colorID);
        $this->assertSame('', $colorVariable['VariableProfile']);
        $this->assertSame(VARIABLE_PRESENTATION_COLOR, $colorVariable['VariablePresentation']['PRESENTATION'] ?? null);
        $this->assertSame(0, $colorVariable['VariablePresentation']['ENCODING'] ?? null);
        $this->assertSame(1, $colorVariable['VariablePresentation']['COLOR_SPACE'] ?? null);
        foreach ($staleColorSubFeatures as $ident) {
            $this->assertArrayNotHasKey($ident, $catalog, 'Technical color subfeature must not stay in catalog: ' . $ident);
            $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $iid), 'Technical color subfeature must not be created: ' . $ident);
        }
        $this->assertSame([], $this->readStubAttributeArray($iid, 'DisabledVariables'));
        $this->assertSame([], $this->readStubAttributeArray($iid, 'DeletedVariables'));
    }

    public function testMTD285_ZB()
    {
        [$iid,$Debug] = $this->createTestInstance('MTD285-ZB.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"sensor"', $html);
        $this->assertStringContainsString('"target_distance":{"available":true', $html);
        $this->assertStringContainsString('"presence_threshold":{"available":true', $html);
        $this->assertStringContainsString('"move_sensitivity":{"available":true', $html);
    }

    public function testAB3257001NJ()
    {
        [$iid,$Debug] = $this->createTestInstance('AB3257001NJ.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));
    }

    public function testPS_S04D()
    {
        [$iid,$Debug] = $this->createTestInstance('PS-S04D.json');
        // detection_range_prefix & schedule_time_raw fehlen im Expose, sind aber im Payload
        $OffestLastPayload = -2;
        // identify und device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -2;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $list = $this->findFormItemByName($form, 'VariableSelectionList');
        $this->assertNotNull($list);
        $this->assertNull($this->findVariableSelectionRow($list['values'], 'detection_range_composite'));
        $this->assertNull($this->findVariableSelectionRow($list['values'], 'detection_range_0'));

        $row = $this->findVariableSelectionRow($list['values'], 'detection_range_composite__detection_range_0');
        $this->assertNotNull($row);
        $this->assertSame('Angelegt', $row['state']);
        $this->assertSame('Deaktivieren', $row['action']);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"sensor"', $html);
        $this->assertStringContainsString('"target_distance":{"available":true', $html);
        $this->assertStringContainsString('"presence_detection_options":{"available":true', $html);
        $this->assertStringContainsString('"ai_sensitivity_adaptive":{"available":true', $html);
        $this->assertStringContainsString('"track_target_distance":{"available":true', $html);
    }

    public function test501_40()
    {
        [$iid,$Debug] = $this->createTestInstance('501.40.json');
        $OffestLastPayload = 0;
        $OffsetChildrenIDs = 0;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        //$Debug['LastPayload'] ist leider unvollständig. Neues Z2M_Debug benötigt
        //$this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload ('.self::count_recursive($Debug['LastPayload']) + $OffestLastPayload.') und Erzeugte Variablen ('.count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs.') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"action"', $html);
        $this->assertStringContainsString('"primary":{"ident":"action"', $html);
        $this->assertStringContainsString('Bereit', $html);
        $this->assertStringContainsString('Helligkeit hoch', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $this->assertFormItemVisible($form, 'DisableActionTile');
        $this->assertFormItemHidden($form, 'DisableMeteredSwitchTile');
        $this->assertFormItemHidden($form, 'DisableHeatingTile');
        $this->assertFormItemHidden($form, 'DisableSecurityTile');
        $this->assertFormItemHidden($form, 'DisableWindowHandleTile');
    }

    public function testBMCT_SLZ()
    {
        [$iid,$Debug] = $this->createTestInstance('BMCT-SLZ.json');
        $OffestLastPayload = 0;
        $OffsetChildrenIDs = 0;
        // remaining und progress aus den DebugChilds abziehen
        $OffsetDebugChild = -2;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        // Irgendwie fehlen Variablen aus dem Payload...
        // $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload ('.self::count_recursive($Debug['LastPayload']) + $OffestLastPayload.') und Erzeugte Variablen ('.count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs.') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"meteredSwitch"', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $this->assertFormItemVisible($form, 'DisableMeteredSwitchTile');
        $this->assertFormItemHidden($form, 'DisableActionTile');
        $this->assertFormItemHidden($form, 'DisableHeatingTile');
        $this->assertFormItemHidden($form, 'DisableSecurityTile');
        $this->assertFormItemHidden($form, 'DisableWindowHandleTile');
    }

    public function testOTARemainingUsesDurationPresentation(): void
    {
        [$iid, $Debug] = $this->createTestInstance('BMCT-SLZ.json');
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $topic = $Debug['Config']['MQTTBaseTopic'] . '/' . $Debug['Config']['MQTTTopic'];

        $interface->ReceiveData(self::buildMqttRequest($topic, [
            'update' => [
                'state'     => 'updating',
                'progress'  => 3.2,
                'remaining' => 3285
            ]
        ]));

        $remainingID = IPS_GetObjectIDByIdent('update__remaining', $iid);
        $this->assertNotFalse($remainingID);
        $this->assertSame(3285.0, GetValue($remainingID));

        $presentation = IPS_GetVariable($remainingID)['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_DURATION, $presentation['PRESENTATION']);
        $this->assertSame(0, $presentation['COUNTDOWN_TYPE']);
        $this->assertSame(2, $presentation['FORMAT']);
        $this->assertFalse($presentation['MILLISECONDS']);

        IPS_SetVariableCustomPresentation($remainingID, []);
        IPS_ApplyChanges($iid);

        $presentation = IPS_GetVariable($remainingID)['VariableCustomPresentation'];
        $this->assertSame([], $presentation);

        $presentation = IPS_GetVariable($remainingID)['VariableCustomPresentation'];
        $this->assertSame([], $presentation);
    }

    public function testLastSeenUsesDateTimePresentation(): void
    {
        [$iid] = $this->createTestInstance('BMCT-SLZ.json');

        $lastSeenID = IPS_GetObjectIDByIdent('last_seen', $iid);
        $this->assertNotFalse($lastSeenID);

        $presentation = IPS_GetVariable($lastSeenID)['VariablePresentation'];
        $this->assertSame(VARIABLE_PRESENTATION_DATE_TIME, $presentation['PRESENTATION']);
    }

    public function testS4SW001P8EUMeteredSwitchShowsExtendedMeasurements()
    {
        [$iid] = $this->createTestInstance('S4SW-001P8EU.json');

        $powerFactorID = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetParent($powerFactorID, $iid);
        IPS_SetIdent($powerFactorID, 'power_factor');
        IPS_SetName($powerFactorID, 'Power Factor');
        SetValue($powerFactorID, 0.97);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"meteredSwitch"', $html);
        $this->assertStringContainsString('"ac_frequency":{"available":true', $html);
        $this->assertStringContainsString('"label":"Frequenz"', $html);
        $this->assertStringContainsString('"unit":"Hz"', $html);
        $this->assertStringContainsString('"produced_energy":{"available":true', $html);
        $this->assertStringContainsString('"label":"Erzeugte Energie"', $html);
        $this->assertStringContainsString('"power_factor":{"available":true,"label":"Leistungsfaktor"', $html);
        $this->assertStringContainsString('"formatted":"0.97"', $html);
        $this->assertStringContainsString('power_factor: "Leistungsfaktor"', $html);
    }

    public function testMeteredSwitchArchiveButtonRequiresActiveLogging(): void
    {
        [$iid] = $this->createTestInstance('BMCT-SLZ.json');
        $archiveID = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}');
        $powerID = IPS_GetObjectIDByIdent('power', $iid);

        AC_SetGraphStatus($archiveID, $powerID, true);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"power":{"available":true', $html);
        $this->assertStringContainsString('"power":{"available":true,"label":"Leistung","unit":"W","value":0,"formatted":"0.0 W","archived":false}', $html);

        AC_SetLoggingStatus($archiveID, $powerID, true);

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"power":{"available":true,"label":"Leistung","unit":"W","value":0,"formatted":"0.0 W","archived":true}', $html);
    }

    public function testWT_A03E()
    {
        [$iid,$Debug] = $this->createTestInstance('WT-A03E.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        // 4x Update Variablen abziehen (remaining, progress, Latest Source und Release Notes)
        $OffsetDebugChild = -4;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));
    }

    public function testS8()
    {
        [$iid,$Debug] = $this->createTestInstance('S8.json');
        $OffestLastPayload = 0;
        // device_status und duration_presets bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -2;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"windowHandle"', $html);
        $this->assertStringContainsString('"ident":"position"', $html);
        $this->assertStringContainsString('"button_left"', $html);
        $this->assertStringContainsString('"button_right"', $html);
        $this->assertStringContainsString('Gekippt', $html);
        $this->assertStringNotContainsString('Oben gekippt', $html);

        $form = json_decode(IPS_GetConfigurationForm($iid), true);
        $this->assertFormItemVisible($form, 'VisualizationSettings');
        $this->assertFormItemVisible($form, 'DisableWindowHandleTile');
        $this->assertFormItemVisible($form, 'DisableSecurityTile');
        $this->assertFormItemHidden($form, 'DisableActionTile');
        $this->assertFormItemHidden($form, 'DisableMeteredSwitchTile');
        $this->assertFormItemHidden($form, 'DisableHeatingTile');
        $this->assertFormItemHidden($form, 'TemperatureVisualization');
    }
    public function testSenoroWinv2()
    {
        [$iid,$Debug] = $this->createTestInstance('Senoro.Win_v2.json');
        $OffestLastPayload = 0;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));

        $html = IPS\InstanceManager::getInstanceInterface($iid)->GetVisualizationTile();
        $this->assertStringContainsString('"type":"security"', $html);
        $this->assertStringContainsString('"primary":{"ident":"opening_state"', $html);
        $this->assertStringContainsString('Geschlossen', $html);
        $this->assertStringContainsString('"alarm_state":{"available":true', $html);
        $this->assertStringContainsString('"alarm_siren":{"available":true', $html);
    }
    public function testS4PL00416EU()
    {
        [$iid,$Debug] = $this->createTestInstance('S4PL-00416EU.json');
        /** Fehlen im LastPayload (nur lesbar, keine Events)
         * led_mode
         * led_colors_* (8 Stück)
         * led_power_brightness
         * led_night_mode_* (4 Stück)
         * buttons_enabled_* (4 Stück)
         * wifi_config__ssid
         * wifi_config__password
         * wifi_config__static_ip
         * wifi_config__net_mask
         * wifi_config__gateway
         * wifi_config__name_server
         */
        $OffestLastPayload = +24;
        /** Fehlen im expose und werden somit nicht als Variablen angelegt
         * ac_frequency_* (4 Stück)
         * power_apparent_* (4 Stück)
         * power_factor_* (4 Stück)
         * produced_energy_* (4 Stück)
         * power_reactive_* (4 Stück)
         */
        $OffestLastPayload -= 20;
        // device_status bei den IPS_GetChildrenIDs abziehen
        $OffsetChildrenIDs = -1;
        $OffsetDebugChild = 0;
        $this->assertSame(count($Debug['Childs']) + $OffsetDebugChild, count(IPS_GetChildrenIDs($iid)), 'Anzahl Variablen aus dem Debug (' . count($Debug['Childs']) . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) . ') vom Test unterscheiden sich');
        $this->assertSame(self::count_recursive($Debug['LastPayload']) + $OffestLastPayload, count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs, 'Anzahl LastPayload (' . self::count_recursive($Debug['LastPayload']) + $OffestLastPayload . ') und Erzeugte Variablen (' . count(IPS_GetChildrenIDs($iid)) + $OffsetChildrenIDs . ') unterscheiden sich');
        $this->assertCount(0, self::getExportDebugData($iid)['missingTranslations'], 'Fehlende übersetzungen gefunden:' . var_export(self::getExportDebugData($iid)['missingTranslations'], true));
    }

    public function testStaleCompositeCatalogParentsAreCleanedOnApplyChanges()
    {
        [$iid] = $this->createTestInstance('S4PL-00416EU.json');

        $staleParents = [
            'led_colors',
            'led_night_mode',
            'buttons_enabled',
            'wifi_config'
        ];

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        foreach ($staleParents as $ident) {
            $catalog[$ident] = [
                'ident'    => $ident,
                'property' => $ident,
                'label'    => $ident,
                'source'   => 'expose',
                'type'     => 'composite',
                'created'  => false
            ];
        }
        $this->writeStubAttributeArray($iid, 'VariableCatalog', $catalog);
        $this->writeStubAttributeArray($iid, 'DisabledVariables', ['buttons_enabled']);
        $this->writeStubAttributeArray($iid, 'DeletedVariables', ['wifi_config']);

        IPS_ApplyChanges($iid);

        $catalog = $this->readStubAttributeArray($iid, 'VariableCatalog');
        foreach ($staleParents as $ident) {
            $this->assertArrayNotHasKey($ident, $catalog, 'Stale composite parent must be removed from catalog: ' . $ident);
        }
        $this->assertArrayHasKey('led_colors__on_r', $catalog);
        $this->assertArrayHasKey('wifi_config__enabled', $catalog);
        $this->assertSame([], $this->readStubAttributeArray($iid, 'DisabledVariables'));
        $this->assertSame([], $this->readStubAttributeArray($iid, 'DeletedVariables'));
    }

    private function createTransactionDevice(string $topic): Zigbee2MQTTDevice
    {
        $id = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = new class($id) extends Zigbee2MQTTDevice {
            public array $published = [];
            public string $mode = 'current';

            protected function HasActiveParent(): bool
            {
                return true;
            }

            protected function SendDataToParent(string $data): string
            {
                $frame = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                $topic = $frame['Topic'];
                $payload = json_decode(hex2bin($frame['Payload']), true, 512, JSON_THROW_ON_ERROR);
                $this->published[] = [$topic, $payload];
                if (!isset($payload['transaction']) || $this->mode === 'legacy' || $this->mode === 'timeout') {
                    return '';
                }

                $responseTopic = preg_replace('~/request/(set|get)$~', '/response/$1', $topic);
                $response = ['transaction' => $payload['transaction'], 'status' => 'ok', 'data' => []];
                $deliver = function (string $replyTopic, array $reply, bool $retain = false): void
                {
                    $this->ReceiveData(json_encode(['Topic' => $replyTopic, 'Payload' => bin2hex(json_encode($reply)), 'Retain' => $retain]));
                };
                if (isset($payload['brightness'])) {
                    $deliver(str_replace('/response/set', '/response/get', $responseTopic), $response);
                    $deliver($responseTopic, $response, true);
                    $deliver($responseTopic, ['transaction' => $payload['transaction'] + 1] + $response);
                    $deliver($responseTopic, ['status' => 'error', 'error_details' => ['brightness' => 'Rejected']] + $response);
                    $deliver($responseTopic, $response);
                } else {
                    $deliver($responseTopic, $response);
                }
                return '';
            }
        };
        $device->Create();
        $device->SetProperty('MQTTBaseTopic', 'home/z2m');
        $device->SetProperty('MQTTTopic', $topic);
        $device->ApplyChanges();
        $device->BUFFER_MQTT_SUSPENDED = false;
        return $device;
    }

    private function readRoomClimateTileData(Zigbee2MQTTDevice $device): array
    {
        $html = $device->GetVisualizationTile();
        $this->assertSame(1, preg_match('/const initialData = (.+);/', $html, $matches));
        $tile = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('roomClimate', $tile['type']);
        return $tile;
    }

    private function assertFormItemVisible(array $form, string $name): void
    {
        $item = $this->findFormItemByName($form, $name);
        $this->assertNotNull($item, 'Form item not found: ' . $name);
        $this->assertTrue($item['visible'] ?? true, 'Form item should be visible: ' . $name);
    }

    private function assertFormItemHidden(array $form, string $name): void
    {
        $item = $this->findFormItemByName($form, $name);
        $this->assertNotNull($item, 'Form item not found: ' . $name);
        $this->assertFalse($item['visible'] ?? true, 'Form item should be hidden: ' . $name);
    }

    private function findFormItemByName(array $node, string $name): ?array
    {
        if (($node['name'] ?? null) === $name) {
            return $node;
        }

        foreach ($node as $child) {
            if (!\is_array($child)) {
                continue;
            }

            $match = $this->findFormItemByName($child, $name);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    private function readStubAttributeArray(int $iid, string $name): array
    {
        $attributes = $this->readStubAttributes($iid);
        $value = (string) ($attributes[$name]['Current'] ?? '');
        $value = \Zigbee2MQTT\DataCompressionHelper::Decode($value);
        if ($value === null) {
            return [];
        }
        $decoded = json_decode($value, true);
        return \is_array($decoded) ? $decoded : [];
    }

    private function writeStubAttributeArray(int $iid, string $name, array $value): void
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $attributeProperty = $reflection->getProperty('attributes');

        $attributes = $attributeProperty->getValue($module);
        $this->assertArrayHasKey($name, $attributes, 'Attribute not found: ' . $name);
        $attributes[$name]['Current'] = json_encode($value);
        $attributeProperty->setValue($module, $attributes);
    }

    private function writeStubAttributeBoolean(int $iid, string $name, bool $value): void
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $attributeProperty = $reflection->getProperty('attributes');

        $attributes = $attributeProperty->getValue($module);
        $this->assertArrayHasKey($name, $attributes, 'Attribute not found: ' . $name);
        $attributes[$name]['Current'] = $value;
        $attributeProperty->setValue($module, $attributes);
    }

    private function readStubAttributeString(int $iid, string $name): string
    {
        $attributes = $this->readStubAttributes($iid);
        return (string) ($attributes[$name]['Current'] ?? '');
    }

    private function writeStubAttributeString(int $iid, string $name, string $value): void
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $attributeProperty = $reflection->getProperty('attributes');

        $attributes = $attributeProperty->getValue($module);
        $this->assertArrayHasKey($name, $attributes, 'Attribute not found: ' . $name);
        $attributes[$name]['Current'] = $value;
        $attributeProperty->setValue($module, $attributes);
    }

    private function removeStubProperties(int $iid, array $names): void
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $property = $reflection->getProperty('properties');

        $properties = $property->getValue($module);
        foreach ($names as $name) {
            unset($properties[$name]);
        }
        $property->setValue($module, $properties);
    }

    private function removeStubAttributes(int $iid, array $names): void
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $property = $reflection->getProperty('attributes');

        $attributes = $property->getValue($module);
        foreach ($names as $name) {
            unset($attributes[$name]);
        }
        $property->setValue($module, $attributes);
    }

    private function readStubAttributes(int $iid): array
    {
        $module = $this->getStubModule($iid);
        $reflection = new \ReflectionClass(IPSModule::class);
        $attributeProperty = $reflection->getProperty('attributes');
        $attributes = $attributeProperty->getValue($module);
        return \is_array($attributes) ? $attributes : [];
    }

    private function getStubModule(int $iid): object
    {
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $reflection = new \ReflectionClass(IPSModuleStrict::class);
        $moduleProperty = $reflection->getProperty('module');
        return $moduleProperty->getValue($interface);
    }

    private function findVariableSelectionRow(array $rows, string $ident): ?array
    {
        foreach ($rows as $row) {
            if (($row['ident'] ?? null) === $ident) {
                return $row;
            }
        }

        return null;
    }

    private function findDeviceOptionRow(array $rows, string $name): ?array
    {
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === $name) {
                return $row;
            }
        }

        return null;
    }

    private function findEndpointRow(array $rows, string $endpoint): ?array
    {
        foreach ($rows as $row) {
            if (($row['endpoint'] ?? null) === $endpoint) {
                return $row;
            }
        }

        return null;
    }

    private function createDeviceOptionFormTestDouble(int $instanceID = 990004): Zigbee2MQTTDevice
    {
        $device = new class($instanceID) extends Zigbee2MQTTDevice {
            public array $updatedFields = [];
            public string $sentTopic = '';
            public array $sentPayload = [];
            public array $sendDataResponses = [];
            public array $cachedEndpoints = [];
            public ?array $cachedNetworkDevices = null;
            public ?string $deviceIeee = null;
            public bool $updateDeviceInfoCalled = false;
            public string $calledBridgeFunction = '';
            public array $calledBridgeArguments = [];
            public bool $bridgeFunctionResult = false;

            protected function SendAsyncMqttRequest(string $Topic, array $Payload): array|bool
            {
                return $this->SendData($Topic, $Payload, 0);
            }

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sentTopic = $Topic;
                $this->sentPayload = $Payload;
                $key = str_replace(self::SYMCON_EXTENSION_LIST_REQUEST, '', $Topic);
                if (\array_key_exists($key, $this->sendDataResponses)) {
                    return $this->sendDataResponses[$key];
                }

                return true;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_TOPIC      => 'Flur/Beleuchtung/Unten',
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    'IEEE'                => $this->deviceIeee ?? parent::ReadPropertyString($Name),
                    default               => parent::ReadPropertyString($Name)
                };
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }

            protected function HasActiveParent(): bool
            {
                return true;
            }

            protected function GetStatus(): int
            {
                return $this->deviceIeee !== null ? IS_ACTIVE : parent::GetStatus();
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }

            public function setExposesForTest(array $exposes): void
            {
                $this->WriteAttributeArray(self::ATTRIBUTE_EXPOSES, $exposes);
            }

            public function setAttributeArrayForTest(string $name, array $value): void
            {
                $this->WriteAttributeArray($name, $value);
            }

            public function getAttributeArrayForTest(string $name): array
            {
                return $this->ReadAttributeArray($name);
            }

            protected function UpdateDeviceInfo(): bool
            {
                $this->updateDeviceInfoCalled = true;
                return parent::UpdateDeviceInfo();
            }

            protected function ReadBridgeCachedDeviceEndpoints(): array
            {
                return $this->cachedEndpoints;
            }

            protected function ReadBridgeCachedNetworkDevices(): array
            {
                return $this->cachedNetworkDevices ?? parent::ReadBridgeCachedNetworkDevices();
            }

            protected function CallMatchingBridgeFunction(string $function, array $arguments): mixed
            {
                $this->calledBridgeFunction = $function;
                $this->calledBridgeArguments = $arguments;

                return $this->bridgeFunctionResult;
            }
        };
        $device->Create();

        return $device;
    }

    private function createVariableMaintenanceTestDouble(int $instanceID, int $variableID): Zigbee2MQTTDevice
    {
        $device = new class($instanceID) extends Zigbee2MQTTDevice {
            public array $updatedFields = [];

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }

            public function prepareDeletion(array $candidate): void
            {
                $this->WriteAttributeArray('LocalStaleVariableScan', [
                    'instanceCount'    => 1,
                    'keptCount'        => 0,
                    'clearCandidates'  => [$candidate],
                    'reviewCandidates' => [],
                    'errors'           => [],
                ]);
                $this->WriteAttributeArray('PendingLocalStaleVariableDelete', $candidate);
            }
        };
        $device->Create();
        $device->prepareDeletion([
            'variableID' => $variableID,
            'instanceID' => $instanceID,
            'ident'      => 'stale_test_variable',
            'archived'   => false,
            'references' => [],
        ]);

        return $device;
    }

    private function receiveActionTestPayload(Zigbee2MQTTDevice $device, array $payload): void
    {
        $device->BUFFER_MQTT_SUSPENDED = false;
        $device->ReceiveData(self::buildMqttRequest('zigbee2mqtt/Wohnbereich/Beschattung/Terrassenfenster', $payload));
    }

    private function createInchingDevice(int $min = 1, int $max = 65535, int $step = 1): Zigbee2MQTTDevice
    {
        $device = $this->createDeviceActionTestDouble();
        $this->receiveActionTestPayload($device, [
            'exposes' => [[
                'property' => 'inching_control_set', 'type' => 'composite', 'access' => 2,
                'features' => [
                    ['name' => 'inching_control', 'property' => 'inching_control_1', 'type' => 'binary', 'access' => 2, 'value_on' => 'ENABLE', 'value_off' => 'DISABLE'],
                    ['name' => 'inching_time', 'property' => 'inching_time_1', 'type' => 'numeric', 'access' => 2, 'unit' => 'seconds', 'value_min' => $min, 'value_max' => $max, 'value_step' => $step]
                ]
            ]]
        ]);
        return $device;
    }

    private function createDeviceActionTestDouble(): Zigbee2MQTTDevice
    {
        $instanceID = IPS_CreateInstance('{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}');
        $device = new class($instanceID) extends Zigbee2MQTTDevice {
            public bool $failIdentifyRegistration = false;
            public bool $failSend = false;

            public function variableIDForTest(string $ident): int
            {
                return $this->GetIDForIdent($ident);
            }

            protected function RegisterVariableString(string $Ident, string $Name, string|array $ProfileOrPresentation = '', int $Position = 0): bool
            {
                if ($this->failIdentifyRegistration && $Ident === 'identify') {
                    throw new \RuntimeException('Simulated identify registration failure');
                }
                return parent::RegisterVariableString($Ident, $Name, $ProfileOrPresentation, $Position);
            }
            public string $sentTopic = '';
            public array $sentPayload = [];

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sentTopic = $Topic;
                $this->sentPayload = $Payload;
                return !$this->failSend;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_TOPIC      => 'Wohnbereich/Beschattung/Terrassenfenster',
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    default               => parent::ReadPropertyString($Name)
                };
            }

            protected function SendDebug(string $Message, string $Data, int $Format): bool
            {
                return true;
            }

            public function setExposesForTest(array $exposes): void
            {
                $this->WriteAttributeArray(self::ATTRIBUTE_EXPOSES, $exposes);
            }

            public function setFilteredAttributesForTest(array $filtered): void
            {
                $this->WriteAttributeArray(self::ATTRIBUTE_FILTERED, $filtered);
            }

            public function registerBooleanVariableForTest(string $ident): int
            {
                $this->RegisterVariableBoolean($ident, $ident);
                return $this->GetIDForIdent($ident);
            }

            public function registerIntegerVariableForTest(string $ident): int
            {
                $this->RegisterVariableInteger($ident, $ident);
                return $this->GetIDForIdent($ident);
            }

            public function registerStringVariableForTest(string $ident): int
            {
                $this->RegisterVariableString($ident, $ident);
                return $this->GetIDForIdent($ident);
            }

            public function setColorModeForTest(string $colorMode): void
            {
                $this->RegisterVariableString('color_mode', 'Color Mode');
                SetValue($this->GetIDForIdent('color_mode'), $colorMode);
            }
        };
        $device->Create();

        return $device;
    }

    private static function buildMqttRequest(string $topic, array $payload): string
    {
        return json_encode(
            [
                'DataID'           => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}',
                'PacketType'       => 3,
                'QualityOfService' => 0,
                'Retain'           => false,
                'Topic'            => $topic,
                'Payload'          => bin2hex(json_encode($payload))
            ],
            JSON_UNESCAPED_SLASHES
        );
    }

    private function getMinimalPng(): string
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        $this->assertIsString($png);
        return $png;
    }
}
