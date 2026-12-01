<?php

declare(strict_types=1);

include_once __DIR__ . '/DumpInclude.php';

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

    public function testDockerSetupWizardDownloadsZipWithSeparateMqttCredentials(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $wizard = array_column($form['actions'], null, 'name')['Zigbee2MQTTSetupWizard'];
        $this->assertCount(4, $wizard['popup']['pages']);
        $fields = array_column($wizard['popup']['pages'][0]['items'], null, 'name');
        $this->assertSame('PasswordTextBox', $fields['SetupPassword']['type']);
        $button = $wizard['popup']['pages'][2]['items'][1];
        $this->assertSame('zigbee2mqtt-docker.zip', $button['download']);
        $this->assertStringContainsString('Z2M_UIExportDockerSetup', $button['onClick']);
        $this->assertStringContainsString('$SetupUsername, $SetupPassword', $button['onClick']);

        $username = '007';
        $password = '  ä😊${user}: # "quotes" \\  ';
        $files = $this->readDockerSetupZip($discovery->UIExportDockerSetup('mqtt://broker:1883', 'lab$zigbee', 'zstack', '/dev/serial/by-id/usb-adapter', $username, $password));
        $this->assertSame(['compose.yaml', 'data/configuration.yaml', 'data/secret.yaml'], array_keys($files));
        $this->assertStringContainsString('"/dev/serial/by-id/usb-adapter:/dev/ttyACM0"', $files['compose.yaml']);
        $this->assertStringNotContainsString('environment:', $files['compose.yaml']);
        $this->assertStringContainsString('base_topic: "lab$zigbee"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('port: "/dev/ttyACM0"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('user: "!secret.yaml user"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('password: "!secret.yaml password"', $files['data/configuration.yaml']);
        foreach (['compose.yaml', 'data/configuration.yaml'] as $filename) {
            $this->assertStringNotContainsString($username, $files[$filename]);
            $this->assertStringNotContainsString('quotes', $files[$filename]);
        }
        preg_match('/^user: (.+)\npassword: (.+)\n$/D', $files['data/secret.yaml'], $secrets);
        $this->assertSame($username, json_decode($secrets[1], true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($password, json_decode($secrets[2], true, 512, JSON_THROW_ON_ERROR));

        $files = $this->readDockerSetupZip($discovery->UIExportDockerSetup('mqtts://[fd00::10]:8883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'));
        $this->assertSame(['compose.yaml', 'data/configuration.yaml'], array_keys($files));
        $this->assertStringNotContainsString('devices:', $files['compose.yaml']);
        $this->assertStringContainsString('server: "mqtts://[fd00::10]:8883"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('port: "tcp://coordinator:6638"', $files['data/configuration.yaml']);
        $this->assertStringNotContainsString('!secret', $files['data/configuration.yaml']);

        $files = $this->readDockerSetupZip($discovery->UIExportDockerSetup('mqtt://broker', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638', 'username-only'));
        $this->assertSame("user: \"username-only\"\n", $files['data/secret.yaml']);
        $this->assertStringNotContainsString('password:', $files['data/configuration.yaml']);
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

    public function testNativeSetupExportsInstallerAndHostConfiguration(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $wizard = array_column($form['actions'], null, 'name')['Zigbee2MQTTSetupWizard'];
        $pages = $wizard['popup']['pages'];
        $this->assertSame(['docker', 'native'], array_column($pages[0]['items'][0]['options'], 'value'));
        $this->assertStringContainsString("'native' : 'docker'", $pages[1]['nextPage']);
        $this->assertSame(-1, $pages[2]['nextPage']);
        $button = $pages[3]['items'][1];
        $this->assertSame('zigbee2mqtt-native.zip', $button['download']);
        $this->assertStringContainsString('Z2M_UIExportNativeSetup', $button['onClick']);

        $usbDevice = '/dev/serial/by-id/usb-adapter';
        $files = $this->readDockerSetupZip($discovery->UIExportNativeSetup('mqtt://broker:1883', 'zigbee2mqtt', 'zstack', $usbDevice, 'test-user', 'test-secret'));
        $this->assertSame(['apply-update.sh', 'data/configuration.yaml', 'data/secret.yaml', 'enable-updates.sh', 'install.sh', 'native-update.cjs'], array_keys($files));
        $this->assertStringContainsString('port: "' . $usbDevice . '"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('host: "127.0.0.1"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('password: "!secret.yaml password"', $files['data/configuration.yaml']);
        $this->assertStringContainsString('password: "test-secret"', $files['data/secret.yaml']);
        $this->assertStringContainsString("usb_device='$usbDevice'", $files['install.sh']);
        $this->assertStringNotContainsString('test-secret', $files['install.sh']);
        $this->assertStringNotContainsString("\r", $files['install.sh']);
        $this->assertStringNotContainsString('test-secret', $files['native-update.cjs']);

        $files = $this->readDockerSetupZip($discovery->UIExportNativeSetup('mqtts://broker:8883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638'));
        $this->assertSame(['apply-update.sh', 'data/configuration.yaml', 'enable-updates.sh', 'install.sh', 'native-update.cjs'], array_keys($files));
        $this->assertStringContainsString('port: "tcp://coordinator:6638"', $files['data/configuration.yaml']);
        $this->assertStringContainsString("usb_device=''", $files['install.sh']);
    }

    public function testSetupWizardsExportMqtt5OnlyWhenSelected(): void
    {
        $discovery = $this->createMoveDiscovery([]);
        $arguments = ['mqtt://broker:1883', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638', 'demo-user', 'demo-password'];
        foreach (['UIExportDockerSetup', 'UIExportNativeSetup'] as $export) {
            $default = $this->readDockerSetupZip($discovery->$export(...$arguments));
            $mqtt5 = $this->readDockerSetupZip($discovery->$export(...[...$arguments, true]));
            $this->assertStringStartsWith("version: 5\nmqtt:\n", $default['data/configuration.yaml']);
            $this->assertStringNotContainsString('  version:', $default['data/configuration.yaml']);
            $this->assertMatchesRegularExpression('/^mqtt:\n(?:  [^\n]*\n)*  version: 5\n/m', $mqtt5['data/configuration.yaml']);
            $this->assertSame($default['data/secret.yaml'], $mqtt5['data/secret.yaml']);
        }

        $form = json_decode($discovery->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
        $pages = array_column($form['actions'], null, 'name')['Zigbee2MQTTSetupWizard']['popup']['pages'];
        $fields = array_column($pages[0]['items'], null, 'name');
        $this->assertSame('CheckBox', $fields['SetupMqtt5']['type']);
        $this->assertFalse($fields['SetupMqtt5']['value']);
        $pagesByName = array_column($pages, null, 'name');
        foreach (['docker', 'native'] as $name) {
            $this->assertStringContainsString('$SetupMqtt5', $pagesByName[$name]['items'][1]['onClick']);
        }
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
            $this->assertSame($result, $discovery->UIExportNativeSetup(...$input));
        }
        foreach ([['', 'private-password'], ['user', "private-password\xFF"]] as [$username, $password]) {
            $result = $discovery->UIExportDockerSetup('mqtt://broker', 'zigbee2mqtt', 'ember', 'tcp://coordinator:6638', $username, $password);
            $this->assertNotSame('', $result);
            $this->assertStringNotContainsString('data:', $result);
            $this->assertStringNotContainsString('private-password', $result);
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
        $matcher = new \ReflectionMethod($discovery, 'FindConfigurator');
        $known = array_fill_keys($configs, 'shared/z2m');
        $this->assertFalse($matcher->invoke($discovery, 'shared/z2m', $known, 0));
        $this->assertFalse($matcher->invoke($discovery, 'other/z2m', $known, $servers[0]));
        $this->assertFalse($matcher->invoke($discovery, 'shared/z2m', $known));
        $discovery->RequestAction('RefreshDiscoveryCache', true);
        $form = json_decode($discovery->GetConfigurationForm(), true);
        $this->assertSame(array_reverse($configs), array_column($form['actions'][1]['values'], 'instanceID'));
    }

    public function testDiscoveryRecognizesMqtt5GatewayAndDistinguishesTheSameBaseTopic(): void
    {
        $library = '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}';
        foreach (['DiscoveryMqttClient', 'DiscoveryClientSocket', 'DiscoveryMqtt5Client', 'DiscoveryMqtt5Socket'] as $fixture) {
            IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/' . $fixture, $library);
        }
        $client5Module = '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}';
        $socket5Module = '{58114D36-F301-4B65-B1B9-E13219051059}';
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
            $configurator = IPS_CreateInstance('{D30BADA8-F261-4D9F-89A9-2E9961AF021F}');
            IPS_SetConfiguration($configurator, json_encode(['MQTTBaseTopic' => 'shared-fixture']));
            IPS_ApplyChanges($configurator);
            IPS_ConnectInstance($configurator, $client);
            $expected[$configurator] = [$name . ' (' . $protocol . ')', $clientModule, $socketModule];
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
        foreach ($expected as $id => [$gateway, $clientModule, $socketModule]) {
            $this->assertSame($gateway, $rows[$id]['gateway']);
            $this->assertSame($clientModule, $rows[$id]['create'][1]['moduleID']);
            $this->assertSame($socketModule, $rows[$id]['create'][2]['moduleID']);
        }
        $this->assertFalse($discovery->scanned[1883]['UseSSL']);
        $this->assertTrue($discovery->scanned[8883]['UseSSL']);
        $this->assertFalse($discovery->scanned[8883]['VerifyHost']);
        $this->assertSame('/test/ca.pem', $discovery->scanned[8883]['CAFile']);
        $this->assertSame('discovery-user', $discovery->scanned[8883]['UserName']);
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
