<?php

declare(strict_types=1);

include_once __DIR__ . '/DumpInclude.php';
require_once __DIR__ . '/../Group/module.php';
require_once __DIR__ . '/../libs/Maintenance/StaleVariableCleanupHelper.php';

use Zigbee2MQTT\Maintenance\StaleVariableCleanupHelper;

final class GroupSnapshotFixture extends Zigbee2MQTTGroup
{
    public array $reply = [];
    public array $commands = [];
    public ?Closure $duringQuery = null;
    public ?array $inventoryMembers = null;
    public array $memberRoutes = [];
    public array $writes = [];
    public array $sent = [];
    public bool $useTestClient = false;

    public function id(): int
    {
        return $this->InstanceID;
    }

    public function refresh(): bool
    {
        return $this->UpdateDeviceInfo();
    }

    public function scenesAndOptions(): array
    {
        return [$this->ReadAttributeArray(self::ATTRIBUTE_GROUP_SCENES), $this->ReadAttributeArray(self::ATTRIBUTE_GROUP_OPTIONS)];
    }

    public function restorePreviousLightSnapshot(): void
    {
        $snapshot = $this->ReadAttributeArray('GroupLightSnapshot');
        unset($snapshot['writable']);
        $this->WriteAttributeArray('GroupLightSnapshot', $snapshot);
        $this->EnableAction('color');
    }

    protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
    {
        if ($this->useTestClient) {
            return parent::SendData($Topic, $Payload, $Timeout);
        }
        $this->sent[] = [$Topic, $Payload];
        return true;
    }

    protected function SetValueDirect(string $ident, mixed $value): void
    {
        parent::SetValueDirect($ident, $value);
        $this->writes[] = $ident;
    }

    protected function ReadMQTTRoutes(): array
    {
        return $this->memberRoutes ?: parent::ReadMQTTRoutes();
    }

    protected function CachedGroupMembers(): ?array
    {
        return $this->inventoryMembers;
    }

    protected function LoadDeviceInfo()
    {
        if ($this->duringQuery !== null) {
            ($this->duringQuery)();
        }
        return $this->reply;
    }

    protected function CallMatchingBridgeFunction(string $function, array $arguments): mixed
    {
        $this->commands[] = [$function, $arguments];
        return true;
    }
}

/**
 * Prüft Gruppenkonfiguration, Mitgliederverwaltung, Optionen und Szenen.
 */
class GroupTest extends DumpInclude
{
    private const DEVICE_MODULE_ID = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const GROUP_MODULE_ID = '{11BF3773-E940-469B-9DD7-FB9ACD7199A2}';
    private const VIRTUAL_IO_MODULE_ID = '{6179ED6A-FC31-413C-BB8E-1204150CF376}';

    public function testGroupConfigurationFormContainsOwnerScopedVariableMaintenance(): void
    {
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Test/Group');
        $form = json_decode(IPS_GetConfigurationForm($groupID), true);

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
            ['LocalVariableMaintenance'],
            array_values(array_intersect($expertItemKeys, ['LocalVariableMaintenance']))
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

    public function testGroupInformationRefreshIsTopLevelAction(): void
    {
        $form = json_decode(file_get_contents(__DIR__ . '/../Group/form.json'), true);
        $topLevelNames = array_column($form['elements'], 'name');

        $this->assertSame('RefreshGroupInfoButton', $form['elements'][3]['name']);
        $this->assertSame('Refresh group information', $form['elements'][3]['caption']);
        $this->assertContains('GroupOptionsSettings', $topLevelNames);
        $this->assertNotContains('AdvancedGroupSettings', $topLevelNames);
    }

    public function testTunableWhiteGroupUsesStandardVisualization(): void
    {
        [$groupID, $debug] = $this->createTunableWhiteGroup();
        $group = IPS\InstanceManager::getInstanceInterface($groupID);

        $this->assertFalse(method_exists($group, 'GetVisualizationTile'));
        $this->assertNotFalse(IPS_GetObjectIDByIdent('color_temp_kelvin', $groupID));
        $this->assertNotFalse(IPS_GetObjectIDByIdent('color_temp_presets', $groupID));

        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $messageCount = count($group->getMessages());
        $group->ReceiveData(self::buildMqttRequest($topic, ['brightness' => 127]));

        $visualizationMessages = array_values(array_filter(
            array_slice($group->getMessages(), $messageCount),
            static fn (array $message): bool => ($message['Message'] ?? null) === 10541
        ));
        $this->assertCount(0, $visualizationMessages);
    }

    public function testColorLightGroupUsesStandardVisualizationWithNativeColorPresentation(): void
    {
        $debug = json_decode(file_get_contents(__DIR__ . '/TestDumps/ColorLight.json'), true, 512, JSON_THROW_ON_ERROR);
        $debug['Config']['MQTTTopic'] = 'Test/ColorLightGroup';
        $groupID = $this->createConfiguredGroup($debug['Config']['MQTTBaseTopic'], $debug['Config']['MQTTTopic']);
        $group = IPS\InstanceManager::getInstanceInterface($groupID);
        $group->BUFFER_MQTT_SUSPENDED = false;
        $payload = $debug['LastPayload'];
        $payload['exposes'] = $debug['Exposes'];
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $group->ReceiveData(self::buildMqttRequest($topic, $payload));

        $colorID = IPS_GetObjectIDByIdent('color', $groupID);
        $this->assertNotFalse($colorID);
        $this->assertFalse(method_exists($group, 'GetVisualizationTile'));
        $this->assertSame(VARIABLE_PRESENTATION_COLOR, IPS_GetVariable($colorID)['VariablePresentation']['PRESENTATION'] ?? null);
    }

    public function testGroupColorActionsPreserveSeparateBrightnessAndIgnoreBlack(): void
    {
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Test/ColorLightGroup');
        $group = new class($groupID) extends Zigbee2MQTTGroup {
            public array $sentPayloads = [];
            public string $sentTopic = '';

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    self::MQTT_TOPIC      => 'Test/ColorLightGroup',
                    default               => parent::ReadPropertyString($Name)
                };
            }

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                $this->sentTopic = $Topic;
                $this->sentPayloads[] = $Payload;
                return true;
            }

            public function setColorModeForTest(string $mode): void
            {
                $this->RegisterVariableString('color_mode', 'Color Mode');
                SetValue($this->GetIDForIdent('color_mode'), $mode);
            }
        };
        $group->Create();
        $group->BUFFER_MQTT_SUSPENDED = false;
        $debug = json_decode(file_get_contents(__DIR__ . '/TestDumps/ColorLight.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload = $debug['LastPayload'];
        $payload['exposes'] = $debug['Exposes'];
        $group->ReceiveData(self::buildMqttRequest('zigbee2mqtt/Test/ColorLightGroup', $payload));
        $colorID = IPS_GetObjectIDByIdent('color', $groupID);
        $brightnessID = IPS_GetObjectIDByIdent('brightness', $groupID);
        $previousColor = GetValue($colorID);
        $previousBrightness = GetValue($brightnessID);

        foreach (['XY', 'HS', 'HSV'] as $mode) {
            $group->setColorModeForTest($mode);
            $group->sentPayloads = [];
            $group->RequestAction('color', 0xC59F5A);
            $this->assertTrue($group->SetColorExt(0xC59F5A, 2));

            $this->assertSame('/Test/ColorLightGroup/set', $group->sentTopic);
            $this->assertCount(2, $group->sentPayloads);
            foreach ($group->sentPayloads as $sentPayload) {
                $this->assertArrayHasKey('color', $sentPayload);
                $this->assertArrayNotHasKey('brightness', $sentPayload);
            }
            $this->assertSame(2, $group->sentPayloads[1]['transition']);
            $this->assertSame($previousColor, GetValue($colorID));
            $this->assertSame($previousBrightness, GetValue($brightnessID));

            $group->sentPayloads = [];
            $group->RequestAction('color', 0x000000);
            $this->assertTrue($group->SetColorExt(0x000000, 2));
            $this->assertSame([], $group->sentPayloads);
            $this->assertSame($previousColor, GetValue($colorID));
            $this->assertSame($previousBrightness, GetValue($brightnessID));
        }
    }

    public function testGroupAvailableDeviceListIsFilledFromExistingDeviceInstances(): void
    {
        $this->createConfiguredDevice('zigbee2mqtt', 'Flur/Beleuchtung/Deckenlicht');
        $this->createConfiguredDevice('zigbee2mqtt', 'Bad/Beleuchtung/Spiegel');
        $this->createConfiguredDevice('other_base', 'Darf/Nicht/Erscheinen');

        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Flur/Beleuchtung/Deckenlicht/Gruppe');
        $form = json_decode(IPS_GetConfigurationForm($groupID), true);

        $list = $this->findFormItemByName($form, 'GroupAvailableDeviceList');
        $this->assertNotNull($list);
        $this->assertSame('List', $list['type']);

        $values = array_column($list['values'], 'topic');
        $this->assertContains('Flur/Beleuchtung/Deckenlicht', $values);
        $this->assertContains('Bad/Beleuchtung/Spiegel', $values);
        $this->assertNotContains('Darf/Nicht/Erscheinen', $values);

        $input = $this->findFormItemByName($form, 'GroupMemberDevice');
        $this->assertNotNull($input);
        $this->assertSame('ValidationTextBox', $input['type']);
    }

    public function testGroupAvailableDeviceListOnlyUsesDevicesFromSameSplitter(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);

        $this->createConfiguredDevice('zigbee2mqtt', 'Flur/Beleuchtung/Richtig', $splitterID);
        $this->createConfiguredDevice('zigbee2mqtt', 'Flur/Beleuchtung/Fremd', $otherSplitterID);
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Flur/Beleuchtung/Gruppe', $splitterID);

        $group = IPS\InstanceManager::getInstanceInterface($groupID);
        $method = new ReflectionMethod($group, 'LoadGroupMemberDevicesFromInstances');
        $values = array_column($method->invoke($group), 'value');

        $this->assertContains('Flur/Beleuchtung/Richtig', $values);
        $this->assertNotContains('Flur/Beleuchtung/Fremd', $values);
    }

    public function testGroupAvailableDeviceListKeepsUnknownExistingMembersSelectable(): void
    {
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Flur/Beleuchtung/Deckenlicht/Gruppe');
        $this->writeStubAttributeArray($groupID, 'GroupMembers', [
            [
                'device'   => 'Extern/Nur/In/Gruppe',
                'endpoint' => '1'
            ]
        ]);

        $form = json_decode(IPS_GetConfigurationForm($groupID), true);
        $list = $this->findFormItemByName($form, 'GroupAvailableDeviceList');

        $values = array_column($list['values'], 'topic');
        $this->assertContains('Extern/Nur/In/Gruppe', $values);
        $this->assertSame('1', $list['values'][0]['endpoints']);
    }

    public function testSelectingAvailableDevicePopulatesEndpointOptionsFromBridgeCacheWithoutMqtt(): void
    {
        $group = $this->createGroupFormTestDouble([
            [
                'friendly_name' => 'Flur/Beleuchtung/Treppe',
                'model'         => '929001821618',
                'type'          => 'Router',
                'endpoints'     => [
                    '11'  => ['id' => '11'],
                    '242' => ['id' => '242']
                ]
            ]
        ]);
        $form = json_decode($group->GetConfigurationForm(), true);
        $list = $this->findFormItemByName($form, 'GroupAvailableDeviceList');

        $this->assertGroupSelectionAction($list, 'SelectGroupMemberDevice', 'topic');
        $this->assertSame('11, 242', $list['values'][0]['endpoints']);

        $group->RequestAction('SelectGroupMemberDevice', json_encode([
            'device'   => 'Flur/Beleuchtung/Treppe',
            'endpoint' => ''
        ]));

        $this->assertSame('Flur/Beleuchtung/Treppe', $group->updatedFields['GroupMemberDevice']['value']);
        $endpointOptions = json_decode($group->updatedFields['GroupMemberEndpoint']['options'], true);
        $this->assertSame(['11', '242'], array_column($endpointOptions, 'value'));
        $this->assertSame('11', $group->updatedFields['GroupMemberEndpoint']['value']);
    }

    public function testSelectingGroupMemberPrefillsItsEndpointWithoutChangingMembers(): void
    {
        $group = $this->createGroupFormTestDouble([
            ['friendly_name' => 'Flur/Treppe', 'type' => 'Router', 'endpoints' => [11 => ['id' => 11], 242 => ['id' => 242]]]
        ]);
        $group->setGroupInfoForRefreshTest([
            'members' => [
                ['friendly_name' => 'Flur/Treppe', 'endpoint' => '242'],
                ['friendly_name' => 'Flur/Treppe', 'endpoint' => '']
            ]
        ]);
        $group->RequestAction('RefreshGroupInfo', true);
        $group->updatedFields = [];

        $form = json_decode($group->GetConfigurationForm(), true);
        $list = $this->findFormItemByName($form, 'GroupMemberList');
        $this->assertGroupSelectionAction($list, 'SelectGroupMember', 'device');

        foreach ($list['values'] as $row) {
            $group->RequestAction('SelectGroupMember', json_encode(['device' => $row['device'], 'endpoint' => $row['endpoint']]));

            $this->assertSame(['GroupMemberDevice', 'GroupMemberEndpoint'], array_keys($group->updatedFields));
            $this->assertSame('Flur/Treppe', $group->updatedFields['GroupMemberDevice']['value']);
            $this->assertSame($row['endpoint'], $group->updatedFields['GroupMemberEndpoint']['value']);
            $options = json_decode($group->updatedFields['GroupMemberEndpoint']['options'], true);
            $this->assertContains($row['endpoint'], array_column($options, 'value'));
        }
    }

    public function testGroupDeviceCacheUsesMatchingTopicAndSplitterWhileOffline(): void
    {
        $splitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        $otherSplitterID = IPS_CreateInstance(self::VIRTUAL_IO_MODULE_ID);
        IPS\InstanceManager::setStatus($splitterID, IS_INACTIVE);
        IPS\InstanceManager::setStatus($otherSplitterID, IS_INACTIVE);
        foreach ([
            ['zigbee2mqtt', $otherSplitterID, 'Wrong/Splitter'],
            ['other-z2m', $splitterID, 'Wrong/Topic'],
            ['zigbee2mqtt', $splitterID, 'External/Without/SymconInstance']
        ] as [$baseTopic, $parentID, $topic]) {
            $bridgeID = IPS_CreateInstance('{00160D82-9E2F-D1BD-6D0B-952F945332C5}');
            IPS_SetConfiguration($bridgeID, json_encode(['MQTTBaseTopic' => $baseTopic]));
            IPS_ConnectInstance($bridgeID, $parentID);
            IPS_ApplyChanges($bridgeID);
            $this->writeStubAttributeArray($bridgeID, 'NetworkDevices', [
                ['friendly_name' => $topic, 'type' => 'Router', 'model' => 'Test', 'endpoints' => [11 => ['id' => 11], 242 => ['id' => 242]]],
                ['friendly_name' => 'Coordinator', 'type' => 'Coordinator', 'endpoints' => [1 => ['id' => 1]]]
            ]);
        }
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Test/Group', $splitterID);
        $form = json_decode(IPS_GetConfigurationForm($groupID), true);
        $list = $this->findFormItemByName($form, 'GroupAvailableDeviceList')['values'];
        $this->assertSame(['External/Without/SymconInstance'], array_column($list, 'topic'));
        $this->assertSame('11, 242', $list[0]['endpoints']);
    }

    public function testRefreshingGroupInfoUpdatesExternalMembersOptionsAndScenes(): void
    {
        $group = $this->createGroupFormTestDouble([
            [
                'friendly_name' => 'WC/Beleuchtung/Licht1',
                'model'         => 'Leuchtmittel',
                'type'          => 'Router',
                'endpoints'     => [
                    '11' => ['id' => '11']
                ]
            ]
        ]);
        $group->setGroupInfoForRefreshTest([
            'members' => [
                [
                    'friendly_name' => 'WC/Beleuchtung/Licht1',
                    'endpoint'      => '11'
                ],
                [
                    'friendly_name' => 'WC/Beleuchtung/Licht2',
                    'endpoint'      => '11'
                ]
            ],
            'options' => [
                'retain' => true
            ],
            'scenes' => [
                [
                    'id'   => 1,
                    'name' => 'Abend'
                ]
            ]
        ]);

        $group->RequestAction('RefreshGroupInfo', true);

        $members = json_decode($group->updatedFields['GroupMemberList']['values'], true);
        $this->assertSame(['WC/Beleuchtung/Licht1', 'WC/Beleuchtung/Licht2'], array_column($members, 'device'));
        $this->assertSame(4, $group->updatedFields['GroupMemberList']['rowCount']);

        $availableDevices = json_decode($group->updatedFields['GroupAvailableDeviceList']['values'], true);
        $this->assertContains('WC/Beleuchtung/Licht2', array_column($availableDevices, 'topic'));

        $options = json_decode($group->updatedFields['GroupOptionList']['values'], true);
        $retainOption = array_values(array_filter($options, static fn (array $option): bool => $option['name'] === 'retain'))[0];
        $this->assertSame('true', $retainOption['current']);

        $scenes = json_decode($group->updatedFields['GroupSceneList']['values'], true);
        $this->assertSame([['id' => '1', 'name' => 'Abend']], $scenes);
    }

    public function testSelectingGroupScenePrefillsSceneFields(): void
    {
        $group = $this->createGroupFormTestDouble([]);
        $group->setGroupInfoForRefreshTest(['scenes' => [['id' => 1, 'name' => 'Abend']]]);
        $group->RequestAction('RefreshGroupInfo', true);
        $group->updatedFields = [];

        $form = json_decode($group->GetConfigurationForm(), true);
        $list = $this->findFormItemByName($form, 'GroupSceneList');
        $this->assertGroupSelectionAction($list, 'SelectGroupScene', 'id');
        $group->RequestAction('SelectGroupScene', json_encode($list['values'][0]));

        $this->assertSame([
            'GroupSceneID'   => ['value' => 1],
            'GroupSceneName' => ['value' => 'Abend'],
            'GroupSceneJson' => ['value' => '{"ID":1,"name":"Abend"}']
        ], $group->updatedFields);
    }

    public function testOfflineGroupMemberRequestShowsPopupInsteadOfNotice(): void
    {
        $group = $this->createFailingGroupBridgeTestDouble(
            "Failed to add to group (ZCL command 0x142d41fffe507d64/1 genGroups.add failed (Delivery failed for '10979'.))"
        );

        $group->RequestAction('AddGroupMember', json_encode([
            'device'   => 'Flur/Beleuchtung/Treppe',
            'endpoint' => '11'
        ]));

        $this->assertSame(true, $group->updatedFields['GroupMemberRequestError']['visible']);
        $this->assertSame('Device offline', $group->updatedFields['GroupMemberRequestErrorTitle']['caption']);
        $this->assertStringContainsString('did not respond', $group->updatedFields['GroupMemberRequestErrorText']['caption']);
    }

    public function testGroupOptionListContainsKnownOptionsWhenUnset(): void
    {
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Flur/Beleuchtung/Deckenlicht/Gruppe');
        $form = json_decode(IPS_GetConfigurationForm($groupID), true);
        $groupOptions = $this->findFormItemByName($form, 'GroupOptionsSettings');
        $this->assertNotNull($groupOptions);
        $this->assertTrue($groupOptions['visible']);

        $editor = $this->findFormItemByName($form, 'GroupOptionEditor');
        $this->assertSame('Select', $editor['type']);
        $byType = array_column($editor['options'], 'items', 'value');
        $this->assertSame('NumberSpinner', $byType['number'][0]['type']);
        $this->assertSame('CheckBox', $byType['boolean'][0]['type']);
        $this->assertSame('Select', $byType['select'][0]['type']);
        $this->assertSame('ValidationTextBox', $byType['text'][0]['type']);
        $list = $this->findFormItemByName($form, 'GroupOptionList');

        $this->assertNotNull($list);
        $this->assertGroupSelectionAction($list, 'SelectGroupOption', 'current');
        $this->assertStringContainsString("['default_value']", $list['onSelectionChanged']);
        $values = [];
        foreach ($list['values'] as $value) {
            $values[$value['name']] = $value;
        }

        $this->assertArrayHasKey('retain', $values);
        $this->assertArrayHasKey('transition', $values);
        $this->assertArrayHasKey('optimistic', $values);
        $this->assertArrayHasKey('qos', $values);
        $this->assertArrayHasKey('off_state', $values);
        $this->assertArrayHasKey('filtered_attributes', $values);
        $this->assertArrayHasKey('homeassistant', $values);
        $this->assertSame('', $values['transition']['current']);
        $this->assertSame('0', $values['transition']['default_value']);
        $this->assertSame('Auswahl', $values['off_state']['type']);
    }

    public function testGroupOptionListMergesConfiguredAndUnknownOptions(): void
    {
        $groupID = $this->createConfiguredGroup('zigbee2mqtt', 'Flur/Beleuchtung/Deckenlicht/Gruppe');
        $this->writeStubAttributeArray($groupID, 'GroupOptions', [
            'transition'    => 2,
            'custom_option' => 'abc'
        ]);

        $form = json_decode(IPS_GetConfigurationForm($groupID), true);
        $list = $this->findFormItemByName($form, 'GroupOptionList');
        $values = [];
        foreach ($list['values'] as $value) {
            $values[$value['name']] = $value;
        }

        $this->assertSame('2', $values['transition']['current']);
        $this->assertSame('abc', $values['custom_option']['current']);
        $this->assertSame('', $values['custom_option']['default_value']);
    }

    public function testSelectingGroupOptionShowsBooleanEditor(): void
    {
        $group = $this->createGroupFormTestDouble([]);

        $group->RequestAction('SelectGroupOption', json_encode([
            'name'  => 'retain',
            'value' => 'true'
        ]));

        $this->assertSame('retain', $group->updatedFields['GroupOptionName']['value']);
        $this->assertSame('boolean', $group->updatedFields['GroupOptionEditor']['value']);
        $this->assertArrayNotHasKey('GroupOptionValue', $group->updatedFields);
        $this->assertSame(true, $group->updatedFields['GroupOptionBoolean']['value']);
    }

    public function testSelectingGroupOptionShowsSelectEditor(): void
    {
        $group = $this->createGroupFormTestDouble([]);

        $group->RequestAction('SelectGroupOption', json_encode([
            'name'  => 'off_state',
            'value' => 'last_member_state'
        ]));

        $this->assertSame('select', $group->updatedFields['GroupOptionEditor']['value']);
        $this->assertSame('last_member_state', $group->updatedFields['GroupOptionSelect']['value']);

        $options = json_decode($group->updatedFields['GroupOptionSelect']['options'], true);
        $this->assertSame(['all_members_off', 'last_member_state'], array_column($options, 'value'));
    }

    public function testSelectingFilteredAttributesShowsAttributeEditor(): void
    {
        $group = $this->createGroupFormTestDouble([]);
        $group->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    ['property' => 'state'],
                    ['property' => 'brightness'],
                    ['property' => 'color_temp']
                ]
            ]
        ]);

        $group->RequestAction('SelectGroupOption', json_encode([
            'name'  => 'filtered_attributes',
            'value' => '["brightness"]'
        ]));

        $this->assertSame('filtered_attributes', $group->updatedFields['GroupOptionEditor']['value']);
        $this->assertSame('["brightness"]', $group->updatedFields['GroupOptionAttributeValue']['value']);

        $listValues = json_decode($group->updatedFields['GroupFilteredAttributeList']['values'], true);
        $this->assertSame(['brightness'], array_column($listValues, 'attribute'));

        $candidateOptions = json_decode($group->updatedFields['GroupFilteredAttributeCandidate']['options'], true);
        $this->assertSame(['color_temp', 'state'], array_column($candidateOptions, 'value'));
    }

    public function testFilteredAttributeEditorAddsAndRemovesAttributes(): void
    {
        $group = $this->createGroupFormTestDouble([]);
        $group->setExposesForTest([
            [
                'type'     => 'light',
                'features' => [
                    ['property' => 'state'],
                    ['property' => 'brightness']
                ]
            ]
        ]);

        $group->RequestAction('AddGroupFilteredAttribute', json_encode([
            'attribute' => 'state',
            'value'     => '["brightness"]'
        ]));

        $this->assertSame(['brightness', 'state'], json_decode($group->updatedFields['GroupOptionAttributeValue']['value'], true));

        $group->RequestAction('RemoveGroupFilteredAttribute', json_encode([
            'attribute' => 'brightness',
            'value'     => $group->updatedFields['GroupOptionAttributeValue']['value']
        ]));

        $this->assertSame(['state'], json_decode($group->updatedFields['GroupOptionAttributeValue']['value'], true));
    }

    public function testSelectingGroupOptionPrefillsDecimalNumber(): void
    {
        $group = $this->createGroupFormTestDouble([]);
        $group->RequestAction('SelectGroupOption', json_encode([
            'name'  => 'transition',
            'value' => '2.75'
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('number', $group->updatedFields['GroupOptionEditor']['value']);
        $this->assertSame(2.75, $group->updatedFields['GroupOptionNumber']['value']);
        $this->assertArrayNotHasKey('GroupOptionValue', $group->updatedFields);
    }

    public function testGroupTransitionRejectsNegativeAndPreservesDecimalSeconds(): void
    {
        $group = $this->createGroupOptionBridgeTestDouble();
        foreach (['-1', '1e999', 'invalid'] as $value) {
            @$group->RequestAction('ApplyGroupOption', json_encode(['name' => 'transition', 'value' => $value]));
            $this->assertSame('', $group->calledFunction);
        }
        foreach (['0' => 0, '0,5' => 0.5, '1e-1' => 0.1] as $input => $seconds) {
            $group->RequestAction('ApplyGroupOption', json_encode(['name' => 'transition', 'value' => $input]));
            $this->assertSame(['transition' => $seconds], json_decode($group->calledArguments[1], true));
        }
    }

    public function testGroupMembershipChangeRetiresOnlyUnsupportedLightingState(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        $colorID = IPS_GetObjectIDByIdent('color', $group->id());
        $value = GetValue($colorID);
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['brightness' => 127, 'linkquality' => 80]));
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        $expected = ['state' => 'ON', 'brightness' => 127, 'linkquality' => 80];
        $this->assertEquals($expected, $group->GetVariableMaintenanceInputs()['LastPayload']);
        $this->assertSame(['brightness' => 127, 'linkquality' => 80], $group->GetVariableMaintenanceInputs()['LatestPayload']);
        IPS_ApplyChanges($group->id());
        $group->BUFFER_MQTT_SUSPENDED = false;
        foreach ([true, false] as $retain) {
            $frame = json_decode(self::buildMqttRequest('test/Lights', ['brightness' => 99, 'color' => ['x' => 0.2, 'y' => 0.4], 'color_mode' => 'xy', 'color_temp' => 300]), true);
            $frame['Retain'] = $retain;
            $group->ReceiveData(json_encode($frame));
            $data = $group->GetVariableMaintenanceInputs();
            $this->assertSame(['brightness' => 99], $data['LatestPayload']);
            $this->assertArrayNotHasKey('color', $data['LastPayload']);
            $this->assertSame($value, GetValue($colorID));
        }
        $scan = StaleVariableCleanupHelper::ScanInstance($group->id());
        $this->assertSame([], $scan['errors']);
        $this->assertNotContains($colorID, array_column(array_merge($scan['clearCandidates'], $scan['reviewCandidates']), 'variableID'));
        $old = ['clearCandidates' => [['variableID' => $colorID, 'instanceID' => $group->id()]]];
        $this->assertEmpty(StaleVariableCleanupHelper::DeleteSelected($old, [$colorID])['deleted']);
        $group->reply = $original;
        $this->assertTrue($group->refresh());
        $this->assertArrayNotHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['color' => ['x' => 0.1, 'y' => 0.4]]));
        $this->assertSame($colorID, IPS_GetObjectIDByIdent('color', $group->id()));
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testGroupLightActionsFollowConfirmedChangesAndKeepCustomActions(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        $ids = [];
        $values = [];
        foreach (['color', 'color_temp', 'color_temp_kelvin', 'color_temp_presets', 'brightness'] as $ident) {
            $ids[$ident] = IPS_GetObjectIDByIdent($ident, $group->id());
            $values[$ident] = GetValue($ids[$ident]);
            $this->assertSame($group->id(), IPS_GetVariable($ids[$ident])['VariableAction'], $ident);
        }
        $script = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($ids['color'], $script);
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        $group->WriteValueInteger('color', 0x663399);
        $group->RequestAction('color_temp_presets', 250);
        $this->assertSame([], $group->sent);
        $this->assertSame(0, IPS_GetVariable($ids['color'])['VariableAction']);
        $this->assertTrue(HasAction($ids['brightness']));
        $this->assertTrue($group->SendSetCommand(['brightness' => 80]));
        $group->sent = [];

        $group->reply['switch'] = ['type' => 'switch', 'features' => [$group->reply['light']['features'][0]]];
        $group->reply['light']['features'] = [];
        $group->reply['light']['group_capabilities'] = [];
        $this->assertTrue($group->refresh());
        IPS_ApplyChanges($group->id());
        $group->BUFFER_MQTT_SUSPENDED = false;
        foreach ($ids as $ident => $id) {
            $this->assertSame(0, IPS_GetVariable($id)['VariableAction'], $ident);
            $group->RequestAction($ident, 50);
            $this->assertSame($values[$ident], GetValue($id));
        }
        $this->assertFalse($group->SendSetCommand(['state' => 'ON', 'brightness' => 80]));
        $this->assertFalse($group->SetColorExt(0x663399, 2));
        $this->assertSame([], $group->sent);
        $this->assertSame($script, IPS_GetVariable($ids['color'])['VariableCustomAction']);
        $this->assertTrue($group->SendSetCommand(['state' => 'ON']));
        $group->reply = $original;
        $this->assertTrue($group->refresh());
        foreach ($ids as $ident => $id) {
            $this->assertSame($id, IPS_GetObjectIDByIdent($ident, $group->id()));
            $this->assertSame($group->id(), IPS_GetVariable($id)['VariableAction'], $ident);
        }
        $this->assertSame($script, IPS_GetVariable($ids['color'])['VariableCustomAction']);
        $group->WriteValueInteger('color', 0x663399);
        $this->assertArrayHasKey('color', end($group->sent)[1]);
    }

    public function testGroupLightExistingSnapshotProtectsOldActionsOnApply(): void
    {
        $group = $this->lightingGroup();
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        $group->restorePreviousLightSnapshot();
        $color = IPS_GetObjectIDByIdent('color', $group->id());
        $this->assertTrue(HasAction($color));
        IPS_ApplyChanges($group->id());
        $group->BUFFER_MQTT_SUSPENDED = false;
        $this->assertFalse(HasAction($color));
        $group->WriteValueInteger('color', 0x663399);
        $this->assertSame([], $group->sent);
        $this->assertTrue($group->SendSetCommand(['brightness' => 80]));
    }

    public function testGroupLightPartialRepliesAndNewReportsCannotRestoreWrites(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        $this->dimmerOnly($group);
        $group->reply['light']['group_capabilities'] = null;
        $this->assertTrue($group->refresh());
        $this->assertTrue($group->SetColorExt(0x663399, 1));
        $group->sent = [];
        $group->reply['light']['group_capabilities'] = ['brightness'];
        $this->assertTrue($group->refresh());
        $group->inventoryMembers = $original['members'];
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['color' => ['x' => 0.1, 'y' => 0.4]]));
        $group->reply = $original;
        unset($group->reply['light']['group_capabilities']);
        $this->assertTrue($group->refresh());
        $group->RequestAction('color', 0x663399);
        $this->assertFalse($group->SetColorExt(0x663399, 1));
        $this->assertFalse(HasAction(IPS_GetObjectIDByIdent('color', $group->id())));
        $this->assertSame([], $group->sent);
    }

    public function testGroupLightRawCommandsCheckOnlyTheConfiguredGroup(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        IPS_ApplyChanges($gateway);
        $client = IPS\InstanceManager::getInstanceInterface($gateway);
        $group = $this->lightingGroup('Floor/Lights');
        IPS_ConnectInstance($group->id(), $gateway);
        $group->useTestClient = true;
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        $client->publications = [];
        $this->assertFalse($group->Command('set', '{"color_temp":300}'));
        $this->assertFalse($group->CommandExt('Floor/Lights/set/color', '{"x":0.1,"y":0.4}'));
        $this->assertFalse($group->CommandExt('9/set', '{"color_temp":300}'));
        $this->assertSame([], $client->publications);
        $this->assertTrue($group->CommandExt('Other/set', '{"color_temp":300}'));
        $this->assertTrue($group->Command('set', '{"brightness":80}'));
        $this->assertSame(['test/Other/set', 'test/Floor/Lights/set'], array_column($client->publications, 'Topic'));
    }

    public function testGroupLightReadOnlyFeaturesKeepReportingAndCannotBeWritten(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        foreach ($group->reply['light']['features'] as &$feature) {
            if ($feature['property'] !== 'state') {
                $feature['access'] = 1;
            }
        }
        unset($feature);
        $this->assertTrue($group->refresh());
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['brightness' => 80, 'color_temp' => 300]));
        $this->assertSame(300, GetValue(IPS_GetObjectIDByIdent('color_temp', $group->id())));
        foreach (['brightness', 'color', 'color_temp', 'color_temp_presets', 'color_temp_kelvin'] as $ident) {
            $this->assertFalse(HasAction(IPS_GetObjectIDByIdent($ident, $group->id())), $ident);
            $group->RequestAction($ident, 50);
        }
        $this->assertFalse($group->SendSetCommand(['color' => ['x' => 0.1, 'y' => 0.4]]));
        $this->assertSame([], $group->sent);
        $group->reply = $original;
        $group->reply['light']['group_capabilities'] = ['color_xy', 'color_temp'];
        $group->reply['light']['features'] = array_values(array_filter(
            $original['light']['features'],
            static fn ($feature) => $feature['property'] !== 'brightness'
        ));
        $this->assertTrue($group->refresh());
        $group->RequestAction('color', 0x663399);
        $this->assertSame(['color'], array_keys($group->sent[0][1]));
    }

    public function testGroupLightColorWithoutModeUsesSupportedColorSpace(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        IPS_DeleteVariable(IPS_GetObjectIDByIdent('color_mode', $group->id()));
        $group->RequestAction('color', 0x663399);
        $this->assertArrayHasKey('x', end($group->sent)[1]['color']);
        $group->reply['light']['group_capabilities'] = ['brightness', 'color_hs', 'color_temp'];
        foreach ($group->reply['light']['features'] as &$feature) {
            if ($feature['name'] === 'color_xy') {
                $feature['name'] = 'color_hs';
                $feature['features'][0]['name'] = $feature['features'][0]['property'] = 'hue';
                $feature['features'][1]['name'] = $feature['features'][1]['property'] = 'saturation';
            }
        }
        unset($feature);
        $this->assertTrue($group->refresh());
        $this->assertTrue($group->SetColorExt(0x663399, 2));
        $this->assertArrayHasKey('hue', end($group->sent)[1]['color']);
        $color = IPS_GetObjectIDByIdent('color', $group->id());
        $this->assertTrue(HasAction($color));
        $group->reply = $original;
        $this->assertTrue($group->refresh());
        $this->assertSame($color, IPS_GetObjectIDByIdent('color', $group->id()));
        $group->sent = [];
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        foreach (['color_hs', 'color_rgb', 'color'] as $ident) {
            $group->WriteValueInteger($ident, 0x663399);
        }
        $this->assertSame([], $group->sent);
    }

    public function testGroupUnknownMemberLegacyAndMismatchedRepliesDoNotRetireColor(): void
    {
        $group = $this->lightingGroup();
        $previous = $group->GetVariableMaintenanceInputs();
        $this->dimmerOnly($group);
        $group->reply['ID'] = 7;
        $this->assertFalse($group->refresh());
        $group->reply['ID'] = 9;
        $group->reply['light']['group_capabilities'] = null;
        $this->assertTrue($group->refresh());
        $this->assertEquals($previous['Exposes'], $group->GetVariableMaintenanceInputs()['Exposes']);
        unset($group->reply['light']['group_capabilities']);
        $this->assertTrue($group->refresh());
        $this->assertEquals($previous['LastPayload'], $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->reply['light']['group_capabilities'] = ['brightness'];
        $group->duringQuery = static fn () => $group->MessageSink(time(), $group->id(), FM_CONNECT, []);
        $this->assertFalse($group->refresh());
        $group->duringQuery = static fn () => IPS_ApplyChanges($group->id());
        $this->assertFalse($group->refresh());
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testGroupConfirmedEmptyIsDifferentFromMissingOrMalformedMembers(): void
    {
        $group = $this->lightingGroup();
        $group->reply['light']['features'] = [];
        $group->reply['light']['group_capabilities'] = [];
        unset($group->reply['members']);
        $this->assertTrue($group->refresh());
        $this->assertArrayHasKey('brightness', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->reply['members'] = [['ieee_address' => 'bad', 'endpoint' => 'unknown']];
        $this->assertTrue($group->refresh());
        $this->assertArrayHasKey('brightness', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->reply['members'] = [];
        $this->assertTrue($group->refresh());
        $this->assertSame(['state' => 'ON'], $group->GetVariableMaintenanceInputs()['LastPayload']);
        $this->assertSame(['state' => 'ON'], $group->GetVariableMaintenanceInputs()['LatestPayload']);
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['state' => 'OFF', 'brightness' => 80]));
        $this->assertSame(['state' => 'OFF'], $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testGroupWhiteAndColorModesRemainIndependent(): void
    {
        $group = $this->lightingGroup();
        $original = $group->reply;
        $group->reply['light']['features'] = array_values(array_filter(
            $original['light']['features'],
            static fn ($feature) => $feature['property'] !== 'color'
        ));
        $group->reply['light']['group_capabilities'] = ['brightness', 'color_temp'];
        $this->assertTrue($group->refresh());
        $data = $group->GetVariableMaintenanceInputs();
        $this->assertArrayNotHasKey('color', $data['LastPayload']);
        $this->assertArrayNotHasKey('color_mode', $data['LastPayload']);
        $this->assertSame(370, $data['LastPayload']['color_temp']);
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['color_mode' => 'color_temp', 'color_temp' => 255]));
        $this->assertSame('color_temp', $group->GetVariableMaintenanceInputs()['LastPayload']['color_mode']);
        $group->reply = $original;
        $group->reply['light']['features'] = array_values(array_filter(
            $original['light']['features'],
            static fn ($feature) => $feature['property'] !== 'color_temp'
        ));
        $group->reply['light']['group_capabilities'] = ['brightness', 'color_xy'];
        $this->assertTrue($group->refresh());
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['color_mode' => 'hs', 'color' => ['hue' => 20]]));
        $data = $group->GetVariableMaintenanceInputs();
        $this->assertArrayNotHasKey('color', $data['LastPayload']);
        $this->assertArrayNotHasKey('color_mode', $data['LastPayload']);
        $this->assertArrayNotHasKey('color_temp', $data['LastPayload']);
    }

    public function testStableAndDevelopmentSceneReportsKeepEverySupportedUpdate(): void
    {
        $group = $this->lightingGroup();
        $this->dimmerOnly($group);
        $group->writes = [];
        $this->assertTrue($group->refresh());
        $this->assertSame([], $group->writes);
        // Mit alten Farbwerten im Cache (2.14.4) und bereits gefiltert (dev).
        $base = ['brightness' => 80];
        $cached = $base + ['color_mode' => 'xy', 'color' => ['x' => 0.1, 'y' => 0.2], 'color_temp' => 270];
        foreach ([$cached, $base, $base] as $report) {
            $group->ReceiveData(self::buildMqttRequest('test/Lights', $report));
            $this->assertSame($base, $group->GetVariableMaintenanceInputs()['LatestPayload']);
        }
        $this->assertSame(['brightness', 'brightness', 'brightness'], $group->writes);
        $this->assertSame([], $group->commands);
    }

    public function testGroupDifferentBridgeMembersOrEndpointsDoNotConfirmLoss(): void
    {
        $group = $this->lightingGroup();
        $group->inventoryMembers = array_reverse($group->reply['members']);
        $this->assertTrue($group->refresh());
        $this->dimmerOnly($group);
        $this->assertFalse($group->refresh());
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->inventoryMembers = $group->reply['members'];
        $group->inventoryMembers[0]['endpoint'] = 1;
        $this->assertTrue($group->refresh());
        $group->inventoryMembers[0]['endpoint'] = 2;
        $group->ReceiveData(self::buildMqttRequest('test/Lights', ['color' => ['x' => 0.1, 'y' => 0.3]]));
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testPartialRefreshAfterEndpointChangeCannotSuppressNewLiveColor(): void
    {
        $group = $this->lightingGroup();
        $this->dimmerOnly($group);
        $this->assertTrue($group->refresh());
        $group->reply['members'][0]['endpoint'] = '2';
        $group->inventoryMembers = $group->reply['members'];
        $group->reply['light']['group_capabilities'] = null;
        $this->assertTrue($group->refresh());
        $frame = json_decode(self::buildMqttRequest('test/Lights', ['color' => ['x' => 0.1, 'y' => 0.3]]), true);
        $frame['Retain'] = true;
        $group->ReceiveData(json_encode($frame));
        $this->assertArrayNotHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $frame['Retain'] = false;
        $group->ReceiveData(json_encode($frame));
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testInterviewOlderGroupReplyMustMatchConfirmedMemberEndpoints(): void
    {
        $group = $this->lightingGroup();
        $this->dimmerOnly($group);
        $address = $group->reply['members'][0]['ieee_address'];
        $group->memberRoutes = ['targets' => [$address => ['interview_state' => 'FAILED']]];
        $this->assertFalse($group->refresh());
        $group->memberRoutes['targets'][$address] = ['interview_state' => 'SUCCESSFUL', 'endpoint_ids' => [2]];
        $this->assertFalse($group->refresh());
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $group->reply['members'][0]['endpoint'] = '2';
        $this->assertTrue($group->refresh());
        $this->assertArrayNotHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testInterviewIncompleteMemberPreservesGroupSnapshotAndScenes(): void
    {
        $group = $this->lightingGroup();
        $before = $group->GetVariableMaintenanceInputs();
        $settings = $group->scenesAndOptions();
        $this->dimmerOnly($group);
        $group->reply['interview_incomplete'] = true;
        $group->reply['scenes'] = [];
        $group->reply['options'] = ['optimistic' => false];
        $this->assertFalse($group->refresh());
        $this->assertSame($settings, $group->scenesAndOptions());
        $this->assertSame($before, $group->GetVariableMaintenanceInputs());
        unset($group->reply['interview_incomplete']);
        $this->assertTrue($group->refresh());
        $this->assertArrayNotHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
        $this->assertSame([], $group->sent);
    }

    public function testNewerGroupRefreshWinsWhenAnOlderResponseArrivesLate(): void
    {
        $group = $this->lightingGroup();
        $group->duringQuery = function () use ($group): void
        {
            $group->duringQuery = null;
            $this->assertTrue($group->refresh());
            $this->dimmerOnly($group);
        };
        $this->assertFalse($group->refresh());
        $this->assertArrayHasKey('color', $group->GetVariableMaintenanceInputs()['LastPayload']);
    }

    public function testDeviceUpdateGroupTransitionNeverLeaksIntoSceneRecall(): void
    {
        $group = $this->lightingGroup();
        $group->reply['options'] = ['transition' => 3];
        $this->assertTrue($group->refresh());
        $before = $group->scenesAndOptions();
        foreach ([['state' => 'ON'], ['state' => 'OFF'], ['brightness' => 128]] as $change) {
            foreach ([0, 0.5, 3] as $seconds) {
                $command = $change + ['transition' => $seconds];
                $this->assertTrue($group->SendSetCommand($command));
                $this->assertSame(['/Lights/set', $command], end($group->sent));
                $group->RequestAction('RecallGroupScene', 3);
                $this->assertSame(['RecallScene', ['Lights', 3]], end($group->commands));
            }
        }
        $this->assertSame($before, $group->scenesAndOptions());
    }

    public function testGroupSceneRecallAndOverlappingGroupsWaitForIndependentReports(): void
    {
        $one = $this->lightingGroup();
        $other = $this->lightingGroup('Other', 10);
        $this->dimmerOnly($one);
        $one->reply['options'] = ['transition' => 0.5];
        $this->assertTrue($one->refresh());
        $one->RequestAction('StoreGroupScene', json_encode(['id' => 3, 'name' => 'Evening']));
        $saved = $one->scenesAndOptions();
        $this->assertSame(['transition' => 0.5], $saved[1]);
        foreach ([90, 110] as $brightness) {
            $command = ['brightness' => $brightness];
            if ($brightness === 110) {
                $command['transition'] = 0;
            }
            $this->assertTrue($one->SendSetCommand($command));
            $this->assertSame(['/Lights/set', $command], end($one->sent));
            $one->ReceiveData(self::buildMqttRequest('test/Lights', ['brightness' => $brightness]));
            $one->RequestAction('RecallGroupScene', 3);
            $this->assertSame($brightness, $one->GetVariableMaintenanceInputs()['LastPayload']['brightness']);
            $one->ReceiveData(self::buildMqttRequest('test/Lights', ['brightness' => 85, 'color_mode' => 'xy']));
            $this->assertArrayNotHasKey('color_mode', $one->GetVariableMaintenanceInputs()['LastPayload']);
        }
        $this->assertSame($saved, $one->scenesAndOptions());
        $this->assertCount(2, $one->sent);
        $this->assertSame(['StoreScene', 'RecallScene', 'RecallScene'], array_column($one->commands, 0));
        $this->assertSame(['Lights', 3], $one->commands[2][1]);
        $this->assertSame(200, $other->GetVariableMaintenanceInputs()['LastPayload']['brightness']);
        $this->assertArrayHasKey('color', $other->GetVariableMaintenanceInputs()['LastPayload']);
        $this->assertSame([], $other->commands);
    }

    public function testApplyingTypedGroupOptionsSendsTypedValues(): void
    {
        $group = $this->createGroupOptionBridgeTestDouble();

        $group->RequestAction('ApplyGroupOption', json_encode([
            'name'    => 'retain',
            'editor'  => 'boolean',
            'boolean' => true
        ]));

        $this->assertSame('SetGroupOptions', $group->calledFunction);
        $this->assertSame(['retain' => true], json_decode($group->calledArguments[1], true));

        $group->RequestAction('ApplyGroupOption', json_encode([
            'name'      => 'qos',
            'editor'    => 'select',
            'selection' => 'null'
        ]));

        $this->assertSame(['qos' => null], json_decode($group->calledArguments[1], true));

        $group->RequestAction('ApplyGroupOption', json_encode([
            'name'  => 'retain',
            'value' => 'false'
        ]));

        $this->assertSame(['retain' => false], json_decode($group->calledArguments[1], true));
    }

    private function lightingGroup(string $topic = 'Lights', int $id = 9): GroupSnapshotFixture
    {
        $instance = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($instance, array_replace(
            IPS\ModuleLoader::getModule(self::GROUP_MODULE_ID),
            ['Class' => GroupSnapshotFixture::class]
        ));
        IPS_SetConfiguration($instance, json_encode(['MQTTBaseTopic' => 'test', 'MQTTTopic' => $topic, 'GroupId' => $id]));
        IPS_ApplyChanges($instance);
        $group = IPS\InstanceManager::getInstanceInterface($instance);
        $group->BUFFER_MQTT_SUSPENDED = false;
        $debug = json_decode(file_get_contents(__DIR__ . '/TestDumps/ColorLight.json'), true, 512, JSON_THROW_ON_ERROR);
        $light = array_values(array_filter($debug['Exposes'], static fn ($e) => $e['type'] === 'light'))[0];
        $light['group_capabilities'] = ['brightness', 'color_xy', 'color_temp'];
        $group->reply = [
            'foundGroup' => true, 'ID' => $id, 'friendly_name' => $topic,
            'members'    => [['ieee_address' => '0x00124b0000000001', 'endpoint' => '1'], ['ieee_address' => '0x00124b0000000002', 'endpoint' => '1']],
            'light'      => $light, 'scenes' => [['id' => 3, 'name' => 'Evening']]
        ];
        $this->assertTrue($group->refresh());
        $group->ReceiveData(self::buildMqttRequest('test/' . $topic, $debug['LastPayload']));
        return $group;
    }

    private function dimmerOnly(GroupSnapshotFixture $group): void
    {
        array_pop($group->reply['members']);
        $group->reply['light']['features'] = array_values(array_filter(
            $group->reply['light']['features'],
            static fn ($feature) => \in_array($feature['name'], ['state', 'brightness'], true)
        ));
        $group->reply['light']['group_capabilities'] = ['brightness'];
    }

    private function createConfiguredDevice(string $baseTopic, string $mqttTopic, int $splitterID = 0): int
    {
        $instanceID = IPS_CreateInstance(self::DEVICE_MODULE_ID);
        IPS_SetName($instanceID, basename(str_replace('\\', '/', $mqttTopic)));
        IPS_SetConfiguration($instanceID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => $mqttTopic,
            'IEEE'          => '0x' . substr(sha1($mqttTopic), 0, 16)
        ]));
        if ($splitterID > 0) {
            IPS_ConnectInstance($instanceID, $splitterID);
        }
        IPS_ApplyChanges($instanceID);

        return $instanceID;
    }

    private function createConfiguredGroup(string $baseTopic, string $mqttTopic, int $splitterID = 0): int
    {
        $instanceID = IPS_CreateInstance(self::GROUP_MODULE_ID);
        IPS_SetConfiguration($instanceID, json_encode([
            'MQTTBaseTopic' => $baseTopic,
            'MQTTTopic'     => $mqttTopic,
            'GroupId'       => 9
        ]));
        if ($splitterID > 0) {
            IPS_ConnectInstance($instanceID, $splitterID);
        }
        IPS_ApplyChanges($instanceID);

        return $instanceID;
    }

    private function createTunableWhiteGroup(): array
    {
        $debug = json_decode(
            file_get_contents(__DIR__ . '/TestDumps/TunableWhiteLight.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $debug['Config']['MQTTTopic'] = 'Test/TunableWhiteGroup';
        foreach ($debug['Exposes'] as $exposeIndex => $expose) {
            foreach ($expose['features'] ?? [] as $featureIndex => $feature) {
                if (($feature['property'] ?? '') === 'color_temp') {
                    // Gemeinsamer Bereich einer gemischten Gruppe, z. B. 153..555 und 200..454 Mired.
                    $debug['Exposes'][$exposeIndex]['features'][$featureIndex]['value_min'] = 200;
                    $debug['Exposes'][$exposeIndex]['features'][$featureIndex]['value_max'] = 454;
                }
            }
        }
        $groupID = $this->createConfiguredGroup(
            $debug['Config']['MQTTBaseTopic'],
            $debug['Config']['MQTTTopic']
        );
        $group = IPS\InstanceManager::getInstanceInterface($groupID);
        $group->BUFFER_MQTT_SUSPENDED = false;

        $payload = $debug['LastPayload'];
        $payload['exposes'] = $debug['Exposes'];
        $topic = $debug['Config']['MQTTBaseTopic'] . '/' . $debug['Config']['MQTTTopic'];
        $group->ReceiveData(self::buildMqttRequest($topic . '/availability', ['state' => 'online']));
        $group->ReceiveData(self::buildMqttRequest($topic, $payload));

        return [$groupID, $debug];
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

    private function createGroupFormTestDouble(array $devices): Zigbee2MQTTGroup
    {
        $group = new class(990001, $devices) extends Zigbee2MQTTGroup {
            public array $updatedFields = [];
            private ?array $groupInfoForRefreshTest = null;

            public function __construct(int $InstanceID, private array $devices)
            {
                parent::__construct($InstanceID);
            }

            protected function SendData(string $Topic, array $Payload = [], int $Timeout = 5000): array|bool
            {
                throw new \RuntimeException('Group forms must not send synchronous MQTT requests');
            }

            protected function ReadGroupMemberDevicesFromBridgeCache(): array
            {
                return $this->devices;
            }

            protected function UpdateDeviceInfo(): bool
            {
                if ($this->groupInfoForRefreshTest === null) {
                    return false;
                }

                $this->WriteAttributeArray(self::ATTRIBUTE_GROUP_OPTIONS, $this->groupInfoForRefreshTest['options'] ?? []);
                $this->WriteAttributeArray(self::ATTRIBUTE_GROUP_MEMBERS, $this->groupInfoForRefreshTest['members'] ?? []);
                $this->WriteAttributeArray(self::ATTRIBUTE_GROUP_SCENES, $this->groupInfoForRefreshTest['scenes'] ?? []);

                return true;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    self::MQTT_TOPIC      => 'Flur/Beleuchtung/Deckenlicht/Gruppe',
                    default               => parent::ReadPropertyString($Name)
                };
            }

            protected function HasActiveParent(): bool
            {
                return true;
            }

            protected function GetStatus(): int
            {
                return IS_ACTIVE;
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

            public function setExposesForTest(array $exposes): void
            {
                $this->WriteAttributeArray(self::ATTRIBUTE_EXPOSES, $exposes);
            }

            public function setGroupInfoForRefreshTest(array $groupInfo): void
            {
                $this->groupInfoForRefreshTest = $groupInfo;
            }
        };
        $group->Create();

        return $group;
    }

    private function createFailingGroupBridgeTestDouble(string $errorMessage): Zigbee2MQTTGroup
    {
        $group = new class(990002, $errorMessage) extends Zigbee2MQTTGroup {
            public array $updatedFields = [];

            public function __construct(int $InstanceID, private string $errorMessage)
            {
                parent::__construct($InstanceID);
            }

            protected function CallMatchingBridgeFunction(string $function, array $arguments): mixed
            {
                trigger_error($this->errorMessage, E_USER_NOTICE);
                return false;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    self::MQTT_TOPIC      => 'Flur/Beleuchtung/Deckenlicht/Gruppe',
                    default               => parent::ReadPropertyString($Name)
                };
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
        $group->Create();

        return $group;
    }

    private function createGroupOptionBridgeTestDouble(): Zigbee2MQTTGroup
    {
        $group = new class(990003) extends Zigbee2MQTTGroup {
            public string $calledFunction = '';
            public array $calledArguments = [];
            public array $updatedFields = [];

            protected function CallMatchingBridgeFunction(string $function, array $arguments): mixed
            {
                $this->calledFunction = $function;
                $this->calledArguments = $arguments;
                return true;
            }

            protected function ReadPropertyString(string $Name): string
            {
                return match ($Name) {
                    self::MQTT_BASE_TOPIC => 'zigbee2mqtt',
                    self::MQTT_TOPIC      => 'Flur/Beleuchtung/Deckenlicht/Gruppe',
                    default               => parent::ReadPropertyString($Name)
                };
            }

            protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
            {
                $this->updatedFields[$Field][$Parameter] = $Value;
                return true;
            }
        };
        $group->Create();

        return $group;
    }

    private function assertGroupSelectionAction(array $list, string $action, string $column): void
    {
        $this->assertNotContains('action', array_column($list['columns'], 'name'));
        $callback = $list['onSelectionChanged'] ?? '';

        $this->assertStringContainsString("IPS_RequestAction(\$id, '$action'", $callback);
        $this->assertStringContainsString("['$column']", $callback);
        $this->assertSame(1, substr_count($callback, 'IPS_RequestAction('));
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

    private function getStubModule(int $iid): object
    {
        $interface = IPS\InstanceManager::getInstanceInterface($iid);
        $reflection = new \ReflectionClass(IPSModuleStrict::class);
        $moduleProperty = $reflection->getProperty('module');
        return $moduleProperty->getValue($interface);
    }
}
