<?php

declare(strict_types=1);

include_once __DIR__ . '/DumpInclude.php';
require_once __DIR__ . '/fixtures/Mqtt5Gateways.php';

if (!\function_exists('MQTT_GetRetainedMessageTopicList')) {
    function MQTT_GetRetainedMessageTopicList(int $splitterID): array
    {
        return array_keys($GLOBALS['MQTT_RETAINED_MESSAGES'][$splitterID] ?? []);
    }
}

if (!\function_exists('MQTT_GetRetainedMessage')) {
    function MQTT_GetRetainedMessage(int $splitterID, string $topic): array
    {
        return ['Payload' => $GLOBALS['MQTT_RETAINED_MESSAGES'][$splitterID][$topic] ?? ''];
    }
}

/**
 * Prüft die Erkennung von Zigbee2MQTT-Bridges anhand gespeicherter MQTT-Topics.
 */
class DiscoveryTest extends DumpInclude
{
    protected function tearDown(): void
    {
        unset($GLOBALS['MQTT_RETAINED_MESSAGES']);
    }

    public function testOneShotDiscoveryReadsAllBufferedMessagesAndStopsAtEof(): void
    {
        [$mqtt, $peer] = $this->createDiscoverySocket();
        for ($i = 1; $i <= 8; ++$i) {
            $topic = $i . '/bridge/state';
            $body = pack('n', \strlen($topic)) . $topic . 'online';
            fwrite($peer, "\x30" . \chr(\strlen($body)) . $body);
        }
        fclose($peer);
        $mqtt->limitDuration(1.0);
        for ($i = 1; $i <= 8; ++$i) {
            $this->assertSame([$i . '/bridge/state', 'online'], $mqtt->proc(false));
        }
        $this->assertFalse($mqtt->proc(false));
        $mqtt->close();
    }

    public function testOneShotDiscoveryBoundsIdleAndPartialReads(): void
    {
        [$mqtt, $peer] = $this->createDiscoverySocket();
        $mqtt->limitDuration(0.05);
        $start = hrtime(true);
        $this->assertFalse($mqtt->proc(false));
        $this->assertLessThan(1e9, hrtime(true) - $start);
        $mqtt->close();
        fclose($peer);

        [$mqtt, $peer] = $this->createDiscoverySocket();
        fwrite($peer, "\x30\x12\x00");
        $mqtt->limitDuration(0.05);
        $this->expectException(RuntimeException::class);
        try {
            $mqtt->proc(false);
        } finally {
            $mqtt->close();
            fclose($peer);
        }
    }

    public function testDockerSetupWizardDownloadsZipWithoutMqttCredentials(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $wizard = array_column($form['actions'], null, 'name')['Zigbee2MQTTSetupWizard'];
        $this->assertCount(3, $wizard['popup']['pages']);
        $fields = array_column($wizard['popup']['pages'][0]['items'], null, 'name');
        $this->assertArrayNotHasKey('SetupMethod', $fields);
        $this->assertArrayNotHasKey('SetupUsername', $fields);
        $this->assertArrayNotHasKey('SetupPassword', $fields);
        $this->assertFalse(method_exists($discovery, 'UIExportNativeSetup'));
        $button = $wizard['popup']['pages'][2]['items'][1];
        $this->assertSame('zigbee2mqtt-docker.zip', $button['download']);
        $this->assertStringContainsString('Z2M_UIExportDockerSetup', $button['onClick']);

        $setup = ['mqtt://broker:1883', 'lab$zigbee', 'zstack', '/dev/serial/by-id/usb-adapter'];
        $files = $this->readDockerSetupZip($discovery->UIExportDockerSetup(...$setup));
        $this->assertSame(['compose.yaml', 'data/configuration.yaml'], array_keys($files));
        $this->assertSame($files, $this->readDockerSetupZip($discovery->UIExportDockerSetup(...[...$setup, 'legacy-user', 'legacy-password'])));
        $this->assertStringContainsString('"/dev/serial/by-id/usb-adapter:/dev/ttyACM0"', $files['compose.yaml']);
        $this->assertStringNotContainsString('environment:', $files['compose.yaml']);
        $this->assertStringContainsString('base_topic: "lab$zigbee"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('port: "/dev/ttyACM0"', $files['data/configuration.yaml']);
        $this->assertStringNotContainsString('user:', $files['data/configuration.yaml']);
        $this->assertStringNotContainsString('password:', $files['data/configuration.yaml']);

        $files = $this->readDockerSetupZip($discovery->UIExportDockerSetup('mqtts://[fd00::10]:8883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'));
        $this->assertSame(['compose.yaml', 'data/configuration.yaml'], array_keys($files));
        $this->assertStringNotContainsString('devices:', $files['compose.yaml']);
        $this->assertStringContainsString('server: "mqtts://[fd00::10]:8883"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('port: "tcp://coordinator:6638"', $files['data/configuration.yaml']);
    }

    public function testExistingDockerComposeExportSupportsUsbAndNetworkCoordinators(): void
    {
        $discovery = $this->createMoveDiscovery([]);

        $prefix = 'data:text/yaml;base64,';
        $usb = $discovery->UIExportDockerCompose('mqtt://broker:1883', 'lab$zigbee', 'zstack', '/dev/serial/by-id/usb-adapter');
        $this->assertStringStartsWith($prefix, $usb);
        $usb = base64_decode(substr($usb, strlen($prefix)), true);
        $this->assertStringContainsString('image: ghcr.io/koenkk/zigbee2mqtt:2', $usb);
        $this->assertStringContainsString('"lab$$zigbee"', $usb);
        $this->assertStringContainsString('"/dev/serial/by-id/usb-adapter:/dev/ttyACM0"', $usb);
        $this->assertStringContainsString('ZIGBEE2MQTT_CONFIG_SERIAL_PORT: "/dev/ttyACM0"', $usb);

        $network = $discovery->UIExportDockerCompose('mqtts://[fd00::10]:8883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638');
        $this->assertStringStartsWith($prefix, $network);
        $network = base64_decode(substr($network, strlen($prefix)), true);
        $this->assertStringContainsString('"mqtts://[fd00::10]:8883"', $network);
        $this->assertStringContainsString('"tcp://coordinator:6638"', $network);
        $this->assertStringNotContainsString('devices:', $network);
    }

    public function testDockerSetupExportsMqtt5OnlyWhenSelected(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        $setup = ['mqtt://broker:1883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'];
        $default = $this->readDockerSetupZip($discovery->UIExportDockerSetup(...$setup));
        $mqtt5 = $this->readDockerSetupZip($discovery->UIExportDockerSetup(...[...$setup, '', '', true]));
        $this->assertStringStartsWith("version: 5\nmqtt:\n", $default['data/configuration.yaml']);
        $this->assertStringNotContainsString('  version:', $default['data/configuration.yaml']);
        $this->assertMatchesRegularExpression('/^mqtt:\n(?:  [^\n]*\n)*  version: 5\n/m', $mqtt5['data/configuration.yaml']);

        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $pages = array_column($form['actions'], null, 'name')['Zigbee2MQTTSetupWizard']['popup']['pages'];
        $fields = array_column($pages[0]['items'], null, 'name');
        $this->assertSame('CheckBox', $fields['SetupMqtt5']['type']);
        $this->assertFalse($fields['SetupMqtt5']['value']);
        $this->assertSame(-1, $pages[2]['nextPage']);
        $this->assertStringContainsString('$SetupMqtt5', $pages[2]['items'][1]['onClick']);
    }

    public function testDockerSetupRejectsInvalidAndSecretBearingInputs(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        foreach ([
            ['mqtt://user:secret@broker', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'],
            ['mqtt://broker:1883extra', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'],
            ['mqtt://broker', 'zigbee/#', 'ember', 'tcp://coordinator:6638'],
            ['mqtt://broker', 'zigbee2mqtt', '', 'tcp://coordinator:6638'],
            ['mqtt://broker', 'zigbee2mqtt', 'ember', 'tcp://coordinator'],
            ['mqtt://broker', 'zigbee2mqtt', 'ember', '/dev/../other'],
            ['mqtt://broker', 'zigbee2mqtt', 'ember', '/dev/ttyACM0:/etc']
        ] as $input) {
            $result = $discovery->UIExportDockerCompose(...$input);
            $this->assertNotSame('', $result);
            $this->assertStringNotContainsString('data:', $result);
            $this->assertStringNotContainsString('secret', $result);
            $this->assertSame($result, $discovery->UIExportDockerSetup(...$input));
        }
    }

    public function testExplicitMoveOptionReusesWronglyConnectedAndDisconnectedConfigurators(): void
    {
        foreach ([true, false] as $connected) {
            $io = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            $old = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            $target = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            IPS_ConnectInstance($old, $io);
            IPS_ConnectInstance($target, $io);
            $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => 'unique-' . $config]));
            if ($connected) {
                IPS_ConnectInstance($config, $old);
            }
            IPS_ApplyChanges($config);
            $discovery = $this->createMoveDiscovery([$target => ['unique-' . $config]]);
            $form = json_decode($discovery->GetConfigurationForm(), true);
            $move = array_values(array_filter($form['actions'], static fn ($field) => ($field['name'] ?? '') === 'ConfiguratorMove'))[0] ?? [];
            $this->assertTrue($move['visible'] ?? false);
            $this->assertCount(2, $move['options']);
            $this->assertSame('', $move['value']);
            $discovery->RequestAction('SelectConfiguratorMove', $move['options'][1]['value']);
            $form = json_decode($discovery->GetConfigurationForm(), true);
            $rows = array_values(array_filter($form['actions'][1]['values'], static fn ($row) => $row['topic'] === 'unique-' . $config));
            $this->assertCount(1, $rows);
            $this->assertSame($config, $rows[0]['instanceID']);
            $this->assertArrayHasKey('create', $rows[0]);
            $this->assertSame($connected ? $old : 0, IPS_GetInstance($config)['ConnectionID']);
            $discovery->RequestAction('SelectConfiguratorMove', '');
            $cancelled = json_decode($discovery->GetConfigurationForm(), true);
            $this->assertSame(0, $cancelled['actions'][1]['values'][0]['instanceID']);
            $this->assertSame($connected ? $old : 0, IPS_GetInstance($config)['ConnectionID']);
            $discovery->RequestAction('SelectConfiguratorMove', 'forged-selection');
            $form = json_decode($discovery->GetConfigurationForm(), true);
            $this->assertSame(0, $form['actions'][1]['values'][0]['instanceID']);
        }
    }

    public function testAmbiguousMoveCandidatesRequireExplicitSelectionAndKeepStableTargets(): void
    {
        $io = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $targets = [];
        $configs = [];
        for ($i = 0; $i < 2; ++$i) {
            $splitter = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            IPS_ConnectInstance($splitter, $io);
            $targets[$splitter] = ['shared/z2m'];
            $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => 'shared/z2m']));
            IPS_ApplyChanges($config);
            $configs[] = $config;
        }
        $discovery = $this->createMoveDiscovery($targets);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $move = array_values(array_filter($form['actions'], static fn ($field) => ($field['name'] ?? '') === 'ConfiguratorMove'))[0] ?? [];
        $this->assertCount(5, $move['options'] ?? []);
        $this->assertSame([0, 0], array_slice(array_column($form['actions'][1]['values'], 'instanceID'), 0, 2));
        $choice = $move['options'][1]['value'];
        $discovery->RequestAction('SelectConfiguratorMove', $choice);
        $discovery->targets = array_reverse($targets, true);
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $ids = array_column($form['actions'][1]['values'], 'instanceID');
        $this->assertSame(0, $ids[0]);
        $this->assertSame($configs[0], $ids[1]);
        $this->assertSame(0, IPS_GetInstance($configs[0])['ConnectionID']);
    }

    public function testMoveSelectionDistinguishesTopicsAndExpiresWithMissingTarget(): void
    {
        $io = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        $target = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        IPS_ConnectInstance($target, $io);
        $configs = [];
        foreach (['first/z2m', 'second/z2m'] as $topic) {
            $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => $topic]));
            IPS_ApplyChanges($config);
            $configs[] = $config;
        }
        $discovery = $this->createMoveDiscovery([$target => ['first/z2m', 'second/z2m']]);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $move = array_values(array_filter($form['actions'], static fn ($field) => ($field['name'] ?? '') === 'ConfiguratorMove'))[0];
        $this->assertCount(3, $move['options']);
        $this->assertNotSame($move['options'][1]['value'], $move['options'][2]['value']);
        $discovery->RequestAction('SelectConfiguratorMove', $move['options'][1]['value']);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame($configs[0], $form['actions'][1]['values'][0]['instanceID']);
        $this->assertSame(0, $form['actions'][1]['values'][1]['instanceID']);
        $discovery->targets = [$target => ['second/z2m']];
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $move = array_values(array_filter($form['actions'], static fn ($field) => ($field['name'] ?? '') === 'ConfiguratorMove'))[0];
        $this->assertSame('', $move['value']);
        $this->assertSame(0, $form['actions'][1]['values'][0]['instanceID']);
        $this->assertSame(0, IPS_GetInstance($configs[0])['ConnectionID']);
    }

    public function testDiscoveryDropsPendingMoveWhenTargetBecomesAmbiguous(): void
    {
        $gateway = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        IPS_ConnectInstance($gateway, IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}'));
        $source = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
        IPS_SetProperty($source, 'MQTTBaseTopic', '/home/');
        IPS_ApplyChanges($source);
        $discovery = $this->createMoveDiscovery([$gateway => ['home']]);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $move = array_column($form['actions'], null, 'name')['ConfiguratorMove'];
        $discovery->RequestAction('SelectConfiguratorMove', $move['options'][1]['value']);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame($source, $form['actions'][1]['values'][0]['instanceID']);
        $this->assertSame('/home/', $form['actions'][1]['values'][0]['create'][0]['configuration']['MQTTBaseTopic']);
        foreach (['home', '/home'] as $topic) {
            $id = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetProperty($id, 'MQTTBaseTopic', $topic);
            IPS_ConnectInstance($id, $gateway);
            IPS_ApplyChanges($id);
        }
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame('', array_column($form['actions'], null, 'name')['ConfiguratorMove']['value']);
        $this->assertSame([$source], array_column($form['actions'][1]['values'], 'instanceID'));
        $this->assertSame([], array_column($form['actions'][1]['values'], 'create'));
        $this->assertSame(0, IPS_GetInstance($source)['ConnectionID']);
    }

    public function testManualBrokerCanExplicitlyReuseExistingConfigurator(): void
    {
        $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
        IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => 'manual/z2m']));
        IPS_ApplyChanges($config);
        $discovery = $this->createMoveDiscovery([]);
        $discovery->ManuelTopics = ['manual/z2m'];
        $discovery->ManuelBrokerConfig = ['Host' => 'broker.test', 'Port' => 1883, 'UseSSL' => false, 'UserName' => '', 'Password' => ''];
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $move = array_values(array_filter($form['actions'], static fn ($field) => ($field['name'] ?? '') === 'ConfiguratorMove'))[0] ?? [];
        $this->assertCount(2, $move['options'] ?? []);
        $discovery->RequestAction('SelectConfiguratorMove', $move['options'][1]['value']);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame($config, $form['actions'][1]['values'][0]['instanceID']);
        $this->assertSame('broker.test', $form['actions'][1]['values'][0]['create'][2]['configuration']['Host']);
        $this->assertSame(0, IPS_GetInstance($config)['ConnectionID']);
    }

    public function testDiscoveryPreventsDuplicateConfiguratorOffersOnSameGateway(): void
    {
        $gateway = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
        IPS_ConnectInstance($gateway, IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}'));
        $discovery = $this->createMoveDiscovery([$gateway => ['home', '/home/', 'Home', '0', '///']]);
        $ids = [];
        foreach (['/home/', 'home'] as $topic) {
            $id = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            $ids[] = $id;
            IPS_SetProperty($id, 'MQTTBaseTopic', $topic);
            IPS_ConnectInstance($id, $gateway);
            IPS_ApplyChanges($id);
            $form = json_decode($discovery->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
            $rows = array_column($form['actions'][1]['values'], null, 'topic');
            $this->assertSame(['Home', '0'], array_column(array_filter($form['actions'][1]['values'], static fn ($row) => !$row['instanceID']), 'topic'));
            if (\count($ids) === 1) {
                $this->assertSame($id, $rows['home']['instanceID']);
                $this->assertSame($topic, $rows['home']['create'][0]['configuration']['MQTTBaseTopic']);
            } else {
                $this->assertArrayNotHasKey('home', $rows);
                $warning = implode(' ', array_column($form['elements'], 'caption'));
                foreach ([$gateway, ...$ids] as $existingID) {
                    $this->assertStringContainsString('#' . $existingID, $warning);
                }
                $this->assertFalse(array_column($form['actions'], null, 'name')['ConfiguratorMove']['visible']);
            }
        }
        IPS_DisconnectInstance($id);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame($ids[0], $form['actions'][1]['values'][0]['instanceID']);
        $this->assertSame([], $form['elements']);
    }

    public function testManualBrokerDuplicatesUseBrokerIdentityAndTopic(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqttClient', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryClientSocket', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $socket = IPS_CreateInstance('{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}');
        IPS_SetConfiguration($socket, json_encode(['Host' => 'broker-a.test', 'Port' => 1883, 'UseSSL' => false]));
        IPS_ApplyChanges($socket);
        $splitter = IPS_CreateInstance('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}');
        IPS_SetConfiguration($splitter, json_encode(['UserName' => 'user', 'Password' => 'secret']));
        IPS_ApplyChanges($splitter);
        IPS_ConnectInstance($splitter, $socket);
        $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
        IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => 'zigbee2mqtt']));
        IPS_ConnectInstance($config, $splitter);
        IPS_ApplyChanges($config);
        $discovery = new class(990008, $splitter) extends Zigbee2MQTTDiscovery {
            public function __construct(int $id, private int $splitter)
            {
                parent::__construct($id);
            }
            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                return [$this->splitter => ['zigbee2mqtt']];
            }
            protected function ReloadForm(): bool
            {
                return true;
            }
            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $broker = ['Host' => 'broker-a.test', 'Port' => 1883, 'UseSSL' => false, 'UserName' => 'user', 'Password' => 'secret'];
        foreach ([$broker, array_replace($broker, ['Host' => 'broker-b.test']), array_replace($broker, ['Port' => 1884]), array_replace($broker, ['UseSSL' => true]), array_replace($broker, ['UserName' => 'other']), array_replace($broker, ['Password' => 'other'])] as $index => $manualBroker) {
            $discovery->ManuelBrokerConfig = $manualBroker;
            $discovery->ManuelTopics = ['zigbee2mqtt'];
            $form = json_decode($discovery->GetConfigurationForm(), true);
            $rows = $form['actions'][1]['values'];
            $this->assertCount($index === 0 ? 1 : 2, $rows);
            $this->assertSame($config, $rows[0]['instanceID']);
            if ($index !== 0) {
                $this->assertSame(0, $rows[1]['instanceID']);
                $this->assertSame($manualBroker['Host'], $rows[1]['create'][2]['configuration']['Host']);
            }
        }
        $discovery->ManuelBrokerConfig = $broker;
        $discovery->ManuelTopics = ['other/z2m'];
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame(['zigbee2mqtt', 'other/z2m'], array_column($form['actions'][1]['values'], 'topic'));

        $manual = $this->createMoveDiscovery([]);
        $manual->ManuelBrokerConfig = $broker;
        $manual->ManuelTopics = ['/zigbee2mqtt/', 'zigbee2mqtt'];
        $form = json_decode($manual->GetConfigurationForm(), true);
        $this->assertSame([$config], array_column($form['actions'][1]['values'], 'instanceID'));
        $second = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
        IPS_SetProperty($second, 'MQTTBaseTopic', 'zigbee2mqtt/');
        IPS_ConnectInstance($second, $splitter);
        IPS_ApplyChanges($second);
        $form = json_decode($manual->GetConfigurationForm(), true);
        $this->assertSame([], $form['actions'][1]['values']);
        $this->assertStringContainsString('#' . $second, $form['elements'][0]['caption']);
        $this->assertStringNotContainsString('secret', json_encode($form['elements']));
    }

    public function testDiscoveryMatchesSameBaseTopicBySplitter(): void
    {
        $servers = [];
        $configs = [];
        for ($i = 0; $i < 2; ++$i) {
            $io = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            $splitter = IPS_CreateInstance('{6179ED6A-FC31-413C-BB8E-1204150CF376}');
            IPS_ConnectInstance($splitter, $io);
            $servers[] = $splitter;
            $config = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($config, json_encode(['MQTTBaseTopic' => 'shared/z2m']));
            IPS_ConnectInstance($config, $splitter);
            IPS_ApplyChanges($config);
            $configs[] = $config;
        }
        $discovery = new class(990005, array_reverse($servers)) extends Zigbee2MQTTDiscovery {
            public function __construct(int $id, private array $servers)
            {
                parent::__construct($id);
            }
            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                return array_fill_keys($this->servers, ['shared/z2m']);
            }
            protected function ReloadForm(): bool
            {
                return true;
            }
            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();
        $matcher = new \ReflectionMethod($discovery, 'MatchingConfigurators');
        $known = array_fill_keys($configs, 'shared/z2m');
        $this->assertSame([], $matcher->invoke($discovery, 'shared/z2m', $known, 0));
        $this->assertSame([], $matcher->invoke($discovery, 'other/z2m', $known, $servers[0]));
        $this->assertSame([], $matcher->invoke($discovery, 'shared/z2m', $known));
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame(array_reverse($configs), array_column($form['actions'][1]['values'], 'instanceID'));
    }

    public function testMqtt5SnapshotReplacesLegacyLookupEvenWhenEmpty(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/StandaloneMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $id = IPS_CreateInstance('{716F9DC4-D5C0-4EA9-9160-48284EF1B719}');
        $client = IPS\InstanceManager::getInstanceInterface($id);
        $client->zigbeeBridgeTopics = ['stale'];
        $client->snapshot = [
            ['Topic' => 'early/bridge/state', 'PayloadHex' => bin2hex('{"state":"online"}')],
            ['Topic' => 'expired/bridge/state', 'PayloadHex' => bin2hex('online'), 'ExpiresAt' => time() - 1],
            ['Topic' => 'other/bridge/state', 'PayloadHex' => bin2hex('offline')],
            ['Topic' => 'removed/bridge/state', 'PayloadHex' => '']
        ];
        $discovery = $this->createMoveDiscovery([]);
        $scan = new ReflectionMethod($discovery, 'checkAllMqttServers');
        $this->assertSame([$id => ['early']], $scan->invoke($discovery));
        $client->snapshot = [];
        $this->assertEmpty($scan->invoke($discovery)[$id] ?? []);
        $this->assertSame(0, $client->legacyReads);
        $client->snapshot = null;
        $client->observations = [['Topic' => 'current/bridge/state', 'PayloadHex' => bin2hex('online')]];
        $this->assertSame([$id => ['current', 'stale']], $scan->invoke($discovery));
        $this->assertSame(1, $client->legacyReads);
        $this->assertSame([], $client->publications);
    }

    public function testMqtt5ObserversDiscoverIndependentGatewaysBeforeCreatingABridge(): void
    {
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/StandaloneMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $first = IPS_CreateInstance('{716F9DC4-D5C0-4EA9-9160-48284EF1B719}');
        $second = IPS_CreateInstance('{716F9DC4-D5C0-4EA9-9160-48284EF1B719}');
        $a = IPS\InstanceManager::getInstanceInterface($first);
        $b = IPS\InstanceManager::getInstanceInterface($second);
        $a->zigbeeBridgeTopics = ['earlier', 'offline', 'removed', 'old', 'bad/base'];
        $discovery = $this->createMoveDiscovery([]);
        $configure = new ReflectionMethod($discovery, 'ConfigureTopicObservers');
        $configure->invoke($discovery, true);
        $this->assertSame(['Z2M.Discovery.990025' => '+/bridge/state'], $a->observers);
        $this->assertSame($a->observers, $b->observers);
        $scan = new ReflectionMethod($discovery, 'checkAllMqttServers');
        $this->assertSame([$first => ['earlier', 'offline', 'removed', 'old']], $scan->invoke($discovery));
        $frame = static fn (string $topic, string $value, int $expiry = 0): array => [
            'Topic' => $topic . '/bridge/state', 'PayloadHex' => bin2hex($value), 'ExpiresAt' => $expiry
        ];
        $a->observations = [
            $frame('shared', '{"state":"online"}'), $frame('offline', '{"state":"offline"}'),
            $frame('removed', ''), $frame('old', 'online', time() - 1), $frame('bad/base', 'online'),
            $frame('invalid', "\xff"), $frame('0', 'online'), ['Topic' => 'bad/bridge/state', 'PayloadHex' => 'zz']
        ];
        $b->observations = [$frame('shared', 'online'), $frame('other', 'online')];
        $this->assertSame([$first => ['shared', '0', 'earlier'], $second => ['shared', 'other']], $scan->invoke($discovery));
        $b->acceptObservers = false;
        $b->zigbeeBridgeTopics = ['fallback'];
        $this->assertSame(['fallback'], $scan->invoke($discovery)[$second]);
        $this->assertSame([], $a->publications);
        $this->assertSame([], $b->publications);
        $configure->invoke($discovery, false);
        $this->assertSame([], $a->observers);
        $this->assertSame([], $b->observers);
        $this->assertSame([], IPS_GetInstanceListByModuleID('{00160D82-9E2F-D1BD-6D0B-952F945332C5}'));
    }

    public function testNativeGatewaysKeepTheirConnectionsWithoutMqtt5(): void
    {
        foreach (Mqtt5Gateways::pairs() as [, $clientModule, $socketModule]) {
            $this->assertFalse(IPS_ModuleExists($clientModule));
            $this->assertFalse(IPS_ModuleExists($socketModule));
        }
        foreach (['DiscoveryMqttServer', 'DiscoveryMqttClient', 'DiscoveryClientSocket'] as $fixture) {
            IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        }
        $server = IPS_CreateInstance('{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}');
        $client = IPS_CreateInstance('{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}');
        $socket = IPS_CreateInstance('{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}');
        IPS_SetProperty($socket, 'Host', 'native.test');
        IPS_ApplyChanges($socket);
        IPS_ConnectInstance($client, $socket);
        IPS_ConnectInstance($server, IPS_CreateInstance('{8062CF2B-600E-41D6-AD4B-1BA66C32D6ED}'));
        $GLOBALS['MQTT_RETAINED_MESSAGES'][$server]['shared/bridge/state'] = '{"state":"online"}';

        $discovery = new class(990010) extends Zigbee2MQTTDiscovery {
            protected function getTime(): int
            {
                return time();
            }

            protected function SearchBridges(array $Config): ?array
            {
                return $Config['Host'] === 'native.test' ? ['shared'] : [];
            }
        };
        $discovery->Create();
        $scan = new ReflectionMethod($discovery, 'ScanMqttServers');
        $instances = IPS_GetInstanceList();
        $this->assertSame([$server => ['shared'], $client => ['shared']], $scan->invoke($discovery));
        $this->assertSame($instances, IPS_GetInstanceList());
        $this->assertSame($socket, IPS_GetInstance($client)['ConnectionID']);
    }

    #[\PHPUnit\Framework\Attributes\DataProviderExternal(Mqtt5Gateways::class, 'pairs')]
    public function testDiscoveryRecognizesMqtt5GatewayAndDistinguishesTheSameBaseTopic(string $pair, string $client5Module, string $socket5Module): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        foreach (['DiscoveryMqttClient', 'DiscoveryClientSocket', $pair . 'Client', $pair . 'Socket'] as $fixture) {
            IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, $library);
        }
        $gatewayTypes = [
            ['{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}', '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}', 'Native gateway', 'MQTT 3.1.1'],
            [$client5Module, $socket5Module, 'New gateway', 'MQTT 5']
        ];
        $expected = [];
        foreach ($gatewayTypes as [$clientModule, $socketModule, $name, $protocol]) {
            $socket = IPS_CreateInstance($socketModule);
            $socketSettings = ['Host' => 'broker.test', 'Port' => 1883];
            if ($clientModule === $client5Module) {
                $socketSettings = array_replace($socketSettings, ['Port' => 8883, 'UseTLS' => true, 'VerifyHost' => false, 'CAFile' => '/test/ca.pem']);
            }
            IPS_SetConfiguration($socket, json_encode($socketSettings));
            IPS_ApplyChanges($socket);
            $client = IPS_CreateInstance($clientModule);
            IPS_SetName($client, $name);
            IPS_SetConfiguration($client, json_encode([$clientModule === $client5Module ? 'Username' : 'UserName' => 'discovery-user', 'Password' => 'discovery-password']));
            IPS_ApplyChanges($client);
            IPS_ConnectInstance($client, $socket);
            if ($clientModule === $client5Module) {
                IPS\InstanceManager::getInstanceInterface($client)->zigbeeBridgeTopics = ['shared-fixture'];
            }
            $configurator = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($configurator, json_encode(['MQTTBaseTopic' => 'shared-fixture']));
            IPS_ApplyChanges($configurator);
            IPS_ConnectInstance($configurator, $client);
            $expected[$configurator] = [$name . ' (' . $protocol . ')', $clientModule, $socketModule, $client, $socket];
        }
        $discovery = new class(990009) extends Zigbee2MQTTDiscovery {
            public array $scanned = [];

            protected function SearchBridges(array $Config): ?array
            {
                $this->scanned[$Config['Port']] = $Config;
                return $Config['Host'] === 'broker.test' ? ['shared-fixture'] : [];
            }

            protected function ReloadForm(): bool
            {
                return true;
            }

            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $list = json_decode($discovery->GetConfigurationForm(), true)['actions'][1];
        $this->assertContains('gateway', array_column($list['columns'], 'name'));
        $rows = array_column($list['values'], null, 'instanceID');
        $this->assertCount(2, $list['values']);
        foreach ($expected as $id => [$gateway, $clientModule, $socketModule, $client, $socket]) {
            $this->assertSame($client, IPS_GetInstance($id)['ConnectionID']);
            $this->assertSame($socket, IPS_GetInstance($client)['ConnectionID']);
            $this->assertSame($gateway, $rows[$id]['gateway']);
            $this->assertSame($clientModule, $rows[$id]['create'][1]['moduleID']);
            $this->assertSame($socketModule, $rows[$id]['create'][2]['moduleID']);
            if ($clientModule === $client5Module) {
                $broker = (new ReflectionMethod($discovery, 'GetMqttClientBroker'))->invoke($discovery, $client);
                $this->assertIsArray($broker);
                $this->assertTrue($broker['UseSSL']);
                $this->assertFalse($broker['VerifyHost']);
                $this->assertSame('/test/ca.pem', $broker['CAFile']);
                $this->assertSame('discovery-user', $broker['UserName']);
            }
        }
        $this->assertFalse($discovery->scanned[1883]['UseSSL']);
        $this->assertArrayNotHasKey(8883, $discovery->scanned);
    }

    public function testRetainedBridgeTopicDiscoveryKeepsAllOnlineBases(): void
    {
        $GLOBALS['MQTT_RETAINED_MESSAGES'][12345] = [
            'zigbee2mqtt/bridge/state'       => '{"state":"online"}',
            'second-z2m/bridge/state'        => '{"state":"online"}',
            'offline-z2m/bridge/state'       => '{"state":"offline"}',
            'zigbee2mqtt/bridge/devices'     => '[]',
            'zigbee2mqtt/device/state'       => '{"state":"online"}'
        ];

        $discovery = new Zigbee2MQTTDiscovery(990004);
        $reflection = new \ReflectionMethod(Zigbee2MQTTDiscovery::class, 'FindRetainedBridgeTopics');

        $this->assertSame(
            ['zigbee2mqtt', 'second-z2m'],
            $reflection->invoke($discovery, 12345)
        );
    }

    public function testConfigurationFormUsesCacheAndSchedulesDiscoveryRefresh(): void
    {
        $discovery = new class(990007) extends Zigbee2MQTTDiscovery {
            public int $reloadCount = 0;
            public int $scanCount = 0;

            public function getRefreshTimerForTest(): int
            {
                return $this->GetTimerInterval('DiscoveryRefresh');
            }

            public function getDiscoveryCacheForTest(): string
            {
                return $this->ReadAttributeString('DiscoveryCache');
            }

            protected function ReloadForm(): bool
            {
                ++$this->reloadCount;
                return true;
            }

            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                ++$this->scanCount;
                return null;
            }

            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();

        $form = json_decode($discovery->GetConfigurationForm(), true);

        $this->assertIsArray($form);
        $this->assertSame('', $discovery->getDiscoveryCacheForTest(), 'Opening the form must not run discovery synchronously.');
        $this->assertSame(0, $discovery->scanCount);
        $this->assertGreaterThan(0, $discovery->getRefreshTimerForTest());

        $discovery->RequestAction('RefreshDiscoveryCache', true);

        $cache = json_decode($discovery->getDiscoveryCacheForTest(), true);
        $this->assertNull($cache['topics']);
        $this->assertGreaterThan(0, $cache['timestamp']);
        $this->assertLessThanOrEqual(0, $discovery->getRefreshTimerForTest());
        $this->assertSame(1, $discovery->reloadCount);
        $this->assertSame(1, $discovery->scanCount);

        $discovery->GetConfigurationForm();
        $this->assertLessThanOrEqual(0, $discovery->getRefreshTimerForTest(), 'A fresh cache must not schedule another discovery scan.');

        $discovery->RequestAction('RefreshDiscovery', true);
        $this->assertGreaterThan(0, $discovery->getRefreshTimerForTest());
        $this->assertSame(1, $discovery->scanCount, 'The manual refresh button must only schedule the asynchronous scan.');

        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $this->assertSame(2, $discovery->scanCount);
    }

    public function testLargeDiscoveryCacheIsCompressedAndRemainsReadable(): void
    {
        $topics = array_map(
            static fn (int $index): string => 'zigbee2mqtt-network-' . $index,
            range(1, 100)
        );
        $discovery = new class(990009, $topics) extends Zigbee2MQTTDiscovery {
            public function __construct(int $instanceID, private array $topics)
            {
                parent::__construct($instanceID);
            }

            public function getDiscoveryCacheForTest(): string
            {
                return $this->ReadAttributeString('DiscoveryCache');
            }

            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                return $this->topics;
            }

            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();

        $discovery->RequestAction('RefreshDiscoveryCache', true);

        $this->assertStringStartsWith('Z2MZ1:', $discovery->getDiscoveryCacheForTest());
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertIsArray($form);
    }

    public function testDiscoveryRefreshIgnoresUnavailableInstanceInterfaceDuringModuleReload(): void
    {
        $discovery = new class(990008) extends Zigbee2MQTTDiscovery {
            public int $scanCount = 0;

            protected function SetTimerInterval(string $Ident, int $Milliseconds): bool
            {
                throw new \RuntimeException('InstanceInterface is not available');
            }

            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                ++$this->scanCount;
                return [];
            }

            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();

        $discovery->RequestAction('RefreshDiscoveryCache', true);

        $this->assertSame(0, $discovery->scanCount, 'Discovery must not continue while its instance interface is unavailable.');
    }

    public function testManualBrokerDebugDoesNotContainCredentials(): void
    {
        $instanceID = 990005;
        $discovery = new Zigbee2MQTTDiscovery($instanceID);

        $discovery->RequestAction('CheckMQTTBroker', json_encode([
            'Url'          => 'invalid://url-debug-user:url-debug-password@broker.test?access_token=url-debug-token',
            'UserName'     => 'manual-debug-user',
            'Password'     => 'manual-debug-password',
            'ClientSecret' => 'manual-client-secret',
            'ApiKey'       => 'manual-api-key'
        ]));

        $debug = json_encode(IPS\DebugServer::getDebugMessages($instanceID));
        $this->assertIsString($debug);
        $this->assertStringNotContainsString('manual-debug-user', $debug);
        $this->assertStringNotContainsString('manual-debug-password', $debug);
        $this->assertStringNotContainsString('manual-client-secret', $debug);
        $this->assertStringNotContainsString('manual-api-key', $debug);
        $this->assertStringNotContainsString('url-debug-user', $debug);
        $this->assertStringNotContainsString('url-debug-password', $debug);
        $this->assertStringNotContainsString('url-debug-token', $debug);
        $this->assertStringContainsString('[redacted]', $debug);
    }

    public function testFormDebugRedactsNestedBrokerCredentialsWithoutChangingForm(): void
    {
        $instanceID = 990006;
        $discovery = new Zigbee2MQTTDiscovery($instanceID);
        $discovery->ManuelTopics = ['zigbee2mqtt'];
        $discovery->ManuelBrokerConfig = [
            'Host'         => 'mqtt.example.test',
            'Port'         => 1883,
            'UseSSL'       => false,
            'UserName'     => 'form-debug-user',
            'Password'     => 'form-debug-password',
            'ClientSecret' => 'nested-debug-secret'
        ];

        $form = $discovery->GetConfigurationForm();
        $this->assertStringContainsString('form-debug-user', $form);
        $this->assertStringContainsString('form-debug-password', $form);

        $debug = json_encode(IPS\DebugServer::getDebugMessages($instanceID));
        $this->assertIsString($debug);
        $this->assertStringNotContainsString('form-debug-user', $debug);
        $this->assertStringNotContainsString('form-debug-password', $debug);
        $this->assertStringNotContainsString('nested-debug-secret', $debug);
        $this->assertStringContainsString('[redacted]', $debug);
    }

    private function createDiscoverySocket(): array
    {
        [$socket, $peer] = PHP_OS_FAMILY === 'Windows'
            ? stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP)
            : stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $mqtt = new \Zigbee2MQTT\phpMQTT('localhost', 0, 'test');
        (new ReflectionProperty($mqtt, 'socket'))->setValue($mqtt, $socket);
        $mqtt->topics = ['+/bridge/state' => 0];
        return [$mqtt, $peer];
    }

    private function readDockerSetupZip(string $download): array
    {
        $prefix = 'data:application/zip;base64,';
        $this->assertStringStartsWith($prefix, $download);
        $path = tempnam(sys_get_temp_dir(), 'z2m-setup-');
        $zip = $path . '.zip';
        rename($path, $zip);
        try {
            file_put_contents($zip, base64_decode(substr($download, strlen($prefix)), true));
            $archive = new PharData($zip);
            $files = [];
            foreach (new RecursiveIteratorIterator($archive) as $entry) {
                $name = substr($entry->getPathname(), strlen('phar://' . str_replace('\\', '/', $zip) . '/'));
                $files[$name] = $entry->getContent();
            }
            return $files;
        } finally {
            unset($archive);
            unlink($zip);
        }
    }

    private function createMoveDiscovery(array $targets): Zigbee2MQTTDiscovery
    {
        $discovery = new class(990025, $targets) extends Zigbee2MQTTDiscovery {
            public function __construct(int $id, public array $targets)
            {
                parent::__construct($id);
            }
            protected function ScanMqttServers(array $fallbackTopics = []): ?array
            {
                return $this->targets;
            }
            protected function ReloadForm(): bool
            {
                return true;
            }
            protected function getTime(): int
            {
                return time();
            }
        };
        $discovery->Create();
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        return $discovery;
    }
}
