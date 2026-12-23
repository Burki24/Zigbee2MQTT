<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Prüft echte MQTT-Empfangswege mit synthetischen Broker- und Zigbee2MQTT-Antworten. */
#[Group('mqtt-transactions')]
final class MQTTTransactionResponseTest extends TestCase
{
    private const BRIDGE = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const CONFIGURATOR = '{D30BADA8-F261-4D9F-89A9-2E9961AF021F}';
    private const OK = ['status' => 'ok', 'data' => []];
    private const ERROR = ['status' => 'error', 'data' => [], 'error' => 'Rejected'];
    private const PROBE = 'home/Desk/request/get';
    private const WRITE = 'home/Desk/request/set';
    private const REPLY = 'home/Desk/response/set';
    private const OPTIONS = 'home/bridge/response/options';
    private const LISTS = 'home/SymconExtension/lists/response/';

    private int $gateway;
    private DiscoveryMqtt5Client $client;
    private Zigbee2MQTTBridge $bridge;
    private Zigbee2MQTTDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadSingleModule(__DIR__ . '/fixtures/DiscoveryMqtt5Client', '{EBDB6E58-DFAC-911B-0EDA-79A9C7CCD0B3}');
        $this->gateway = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
        IPS_ApplyChanges($this->gateway);
        $this->client = IPS\InstanceManager::getInstanceInterface($this->gateway);
        $this->bridge = $this->instance(self::BRIDGE, ['MQTTPublishQoS' => 1]);
        $this->device = $this->instance(self::DEVICE, ['MQTTTopic' => 'Desk']);
        $this->client->publications = [];
    }

    public static function deviceOperations(): iterable
    {
        yield 'set' => ['set', ['state_left' => 'ON', 'state_right' => 'OFF', 'unknown' => 9]];
        yield 'get' => ['get', ['state_left' => '', 'state_right' => '', 'unknown' => '']];
    }

    #[DataProvider('deviceOperations')]
    public function testPartialFailureKeepsAllEndpointErrorsWithoutReplayingSuccessfulKeys(string $operation, array $payload): void
    {
        $error = [
            'status'        => 'error',
            'data'          => [],
            'error'         => "Failed to $operation 'state_right': Rejected; 'unknown': No converter available",
            'error_details' => ['state_right' => 'Rejected', 'unknown' => 'No converter available']
        ];
        $this->afterProbe(function (int|string $id) use ($operation, $error): void
        {
            $topic = 'home/Desk/response/' . $operation;
            $this->receive($this->device, $topic, ['transaction' => $id] + $error);
            $this->receive($this->device, $topic, ['transaction' => $id] + self::OK);
        });
        $result = $operation === 'set' ? $this->device->RequestSet($payload, 500) : $this->device->RequestGet($payload, 500);
        $this->assertEquals($error, $result);
        $this->assertSame($error['error_details'], $result['error_details']);
        $this->assertFalse($this->device->Command('request/' . $operation, json_encode($payload, JSON_THROW_ON_ERROR)));
        $topic = 'home/Desk/request/' . $operation;
        $this->assertSame([self::PROBE, $topic, $topic], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertCount(3, array_unique(array_map(fn (int $i) => $this->payload($i)['transaction'], [0, 1, 2])));
        foreach ([1, 2] as $i) {
            $this->assertSame($payload, array_diff_key($this->payload($i), ['transaction' => true]));
        }
        $this->assertNoPending($this->device);
    }

    public function testOnlyStateReportsUpdateAnExistingVariableEvenWhenTheRequestFails(): void
    {
        $this->receive($this->device, 'home/Desk', [
            'exposes' => [['type' => 'binary', 'name' => 'state', 'property' => 'state', 'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7]],
            'state'   => 'OFF'
        ]);
        $variable = IPS_GetObjectIDByIdent('state', IPS_GetInstanceListByModuleID(self::DEVICE)[0]);
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($variable, $action);
        $before = $this->backdate($variable);
        $this->afterProbe(function (int|string $id) use ($variable, $before): void
        {
            $this->assertSame($before, IPS_GetVariable($variable));
            $this->receive($this->device, 'home/Desk', ['state' => 'ON']);
            $this->assertTrue(GetValue($variable));
            $this->assertGreaterThan($before['VariableChanged'], IPS_GetVariable($variable)['VariableChanged']);
            $this->backdate($variable);
            $this->receive($this->device, self::REPLY, [
                'transaction' => $id, 'error_details' => ['brightness' => 'Rejected']
            ] + self::ERROR);
        });
        $result = $this->device->RequestSet(['state' => 'ON', 'brightness' => 100], 500);
        $this->assertSame('error', $result['status']);
        $this->assertTrue(GetValue($variable));
        $this->assertSame(100, IPS_GetVariable($variable)['VariableUpdated']);
        $this->assertSame($action, IPS_GetVariable($variable)['VariableCustomAction']);
        $this->receive($this->device, 'home/Desk', ['state' => 'ON']);
        $this->assertGreaterThan(100, IPS_GetVariable($variable)['VariableUpdated']);
        $this->assertSame(90, IPS_GetVariable($variable)['VariableChanged']);
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
    }

    public static function unrelatedReplies(): iterable
    {
        yield 'missing id' => [[], self::OK];
        yield 'null id' => [['transaction' => null], self::OK];
        yield 'boolean id' => [['transaction' => true], self::OK];
        yield 'wrong id' => [['transaction' => 1], self::OK];
        yield 'padded string is a different token' => [['transaction' => '0%s'], self::OK];
        yield 'other operation' => [['transaction' => '%s'], self::OK, 'home/Desk/response/get'];
        yield 'other base' => [['transaction' => '%s'], self::OK, 'other/Desk/response/set'];
        yield 'extension' => [['transaction' => '%s'], self::OK, 'home/SymconExtension/response/getDeviceInfo/Desk'];
        yield 'retained' => [['transaction' => '%s'], self::OK, self::REPLY, true];
        yield 'unknown status' => [['transaction' => '%s'], ['status' => 'sent', 'data' => []]];
        yield 'invalid data' => [['transaction' => '%s'], ['status' => 'ok', 'data' => false]];
        yield 'contradictory error' => [['transaction' => '%s'], ['error' => 'Rejected'] + self::OK];
        yield 'contradictory partial failure' => [['transaction' => '%s'], ['error_details' => ['state' => 'Rejected']] + self::OK];
    }

    #[DataProvider('unrelatedReplies')]
    public function testOnlyTheMatchingDeviceReplyCanConfirmAWrite(array $token, array $body, string $topic = self::REPLY, bool $retained = false): void
    {
        $this->afterProbe(function (int|string $id) use ($token, $body, $topic, $retained): void
        {
            if (is_string($token['transaction'] ?? null)) {
                $token['transaction'] = sprintf($token['transaction'], $id);
            }
            $this->receive($this->device, $topic, $token + $body, $retained);
            // Kanonische Dezimalstrings bleiben für ältere Absender zulässig.
            $this->receive($this->device, self::REPLY, ['transaction' => (string) $id] + self::ERROR);
        });
        $this->assertEquals(self::ERROR, $this->device->RequestSet(['state' => 'TOGGLE'], 500));
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
    }

    public function testLateReplyCannotConfirmTheNextCommandOrItsProbe(): void
    {
        $expired = null;
        $this->afterProbe(static function (int|string $id) use (&$expired): void
        {
            $expired = $id;
        });
        $this->assertSame(['status' => 'unconfirmed', 'data' => []], @$this->device->RequestSet(['state' => 'TOGGLE'], 40));
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
        $this->assertNoPending($this->device);
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($expired): void
        {
            $this->assertNotSame($expired, $request['transaction']);
            $this->receive($this->device, self::REPLY, ['transaction' => $expired] + self::OK);
            if (isset($request['state'])) {
                $this->receive($this->device, self::REPLY, ['transaction' => $request['transaction']] + self::ERROR);
            } else {
                $this->receive($this->device, 'home/Desk/response/get', $request + self::OK);
            }
        };
        $this->assertEquals(self::ERROR, $this->device->RequestSet(['state' => 'OFF'], 500));
        $this->assertSame([self::PROBE, self::WRITE, self::PROBE, self::WRITE], $this->topics());
        $this->assertNoPending($this->device);
    }

    public static function brokerReasons(): iterable
    {
        yield 'accepted' => [0];
        yield 'no matching subscribers' => [0x10];
        yield 'not authorized' => [0x87];
        yield 'no confirmation' => [null];
    }

    #[DataProvider('brokerReasons')]
    public function testBrokerConfirmationAloneNeverConfirmsOrRepeatsADeviceWrite(?int $reason): void
    {
        $this->afterProbe(function (int|string $id, string $reference) use ($reason): void
        {
            if ($reason !== null) {
                $this->client->confirmations[$reference] = ['ReasonCode' => $reason];
            }
        });
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 50);
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
        $this->assertSame('unconfirmed', $result['status']);
        $this->assertNoPending($this->device);
    }

    public function testDeniedProbeDoesNotSendTheWriteOrCacheLegacySupport(): void
    {
        $this->client->onTrackedPublish = function (string $reference): void
        {
            $this->client->confirmations[$reference] = ['ReasonCode' => 0x87];
        };
        $denied = @$this->device->RequestSet(['state' => 'TOGGLE'], 500);
        $this->afterProbe(function (int|string $id): void
        {
            $this->receive($this->device, self::REPLY, ['transaction' => $id] + self::OK);
        });
        $next = $this->device->RequestSet(['state' => 'OFF'], 500);
        $this->assertSame([self::PROBE, self::PROBE, self::WRITE], $this->topics());
        $this->assertSame('unavailable', $denied['status']);
        $this->assertSame('ok', $next['status']);
        $this->assertSame('OFF', $this->payload(2)['state']);
    }

    public function testExplicitProbeErrorNeverTurnsIntoASuccessfulClassicWrite(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->receive($this->device, 'home/Desk/response/get', $request + self::ERROR);
        };
        $accepted = $this->device->Command('request/set', '{"state":"TOGGLE"}');
        $this->assertSame([self::PROBE], $this->topics());
        $this->assertFalse($accepted);
        $this->assertNoPending($this->device);
    }

    public function testMalformedProbeIsNotSilentAndDoesNotDisableTheNextProbe(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->receive($this->device, 'home/Desk/response/get', $request + ['status' => 'sent', 'data' => []]);
        };
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 500);
        $this->assertSame([self::PROBE], $this->topics());
        $this->assertSame('unavailable', $result['status']);
        $this->afterProbe(function (int|string $id): void
        {
            $this->receive($this->device, self::REPLY, ['transaction' => $id] + self::OK);
        });
        $this->assertSame('ok', $this->device->RequestSet(['state' => 'OFF'], 500)['status']);
        $this->assertSame([self::PROBE, self::PROBE, self::WRITE], $this->topics());
        $this->assertNoPending($this->device);
    }

    public function testPartialFailureDuringBrokerPollSurvivesDeadlineAndAnotherBufferRead(): void
    {
        $error = ['error_details' => ['brightness' => 'Unsupported']] + self::ERROR;
        $this->afterProbe(function (int|string $id) use ($error): void
        {
            $this->client->onConfirmationRead = function () use ($id, $error): void
            {
                $this->receive($this->device, self::REPLY, ['transaction' => $id] + $error);
                $remaining = $this->device->Multi_TransactionData[$id]['__meta']['expiresAt'] - microtime(true);
                usleep((int) (max(0, $remaining) * 1000000) + 10000);
                $this->receive($this->device, self::REPLY, ['transaction' => $id] + self::OK);
            };
        });
        $this->assertEquals($error, $this->device->RequestSet(['state' => 'ON', 'brightness' => 80], 200));
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
        $this->assertNoPending($this->device);
    }

    public function testLocalRejectionBeforeThePublisherIsCalledIsNotAnUnansweredWrite(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->receive($this->device, 'home/Desk/response/get', $request + self::OK);
            // Ein ungültiges Ablaufintervall bricht vor jedem Aufruf des Publishers ab.
            $bridge = IPS_GetInstanceListByModuleID(self::BRIDGE)[0];
            IPS_SetProperty($bridge, 'MQTTPublishExpiry', -1);
            IPS_ApplyChanges($bridge);
        };
        $result = $this->device->RequestSet(['state' => 'TOGGLE'], 500);
        $this->assertSame([self::PROBE], $this->topics());
        $this->assertNoPending($this->device);
        $this->assertSame('unavailable', $result['status']);
    }

    public function testSilentLegacyDeviceStillGetsExactlyOneClassicCommand(): void
    {
        // Der Timeout der leeren Probe ist unabhängig vom Timeout des eigentlichen Befehls.
        $this->assertSame('sent', (@$this->device->RequestSet(['state' => 'TOGGLE'], 50))['status']);
        $this->assertTrue($this->device->Command('request/get', '{"state":""}'));
        $this->assertSame([self::PROBE, 'home/Desk/set', 'home/Desk/get'], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertSame(['state' => 'TOGGLE'], $this->payload(1));
        $this->assertSame(['state' => ''], $this->payload(2));
        $this->assertNoPending($this->device);
    }

    public function testReadTimeoutDoesNotRetryOrReturnTheLastReportedValue(): void
    {
        $this->afterProbe(function (int|string $id): void
        {
            // Der Zustand ist keine Antwort, auch wenn er zufällig die ID enthält.
            $this->receive($this->device, 'home/Desk', ['transaction' => $id, 'state' => 'ON']);
        });
        $result = @$this->device->RequestGet(['state' => ''], 50);
        $this->assertSame(['status' => 'unconfirmed', 'data' => []], $result);
        $this->assertSame([self::PROBE, 'home/Desk/request/get'], $this->topics());
        $this->assertSame(['transaction'], array_keys($this->payload(0)));
        $this->assertSame('', $this->payload(1)['state']);
        $this->assertNoPending($this->device);
    }

    public function testApplicationTransactionPropertyRemainsAnOrdinaryLegacyValue(): void
    {
        $this->assertSame('sent', $this->device->RequestSet(['transaction' => 0, 'state' => 'OFF'])['status']);
        $this->assertTrue($this->device->Command('request/get', '{"transaction":""}'));
        $this->assertSame(['home/Desk/set', 'home/Desk/get'], $this->topics());
        $this->assertSame(['transaction' => 0, 'state' => 'OFF'], $this->payload(0));
        $this->assertSame(['transaction' => ''], $this->payload(1));
        $this->assertNoPending($this->device);
    }

    public function testErrorStoredBeforeTheDeadlineSurvivesADelayedPoll(): void
    {
        $this->afterProbe(function (int|string $id): void
        {
            $this->receive($this->device, self::REPLY, ['transaction' => $id] + self::ERROR);
            // Der Transport gibt die Kontrolle erst nach Ablauf der Wartezeit zurück.
            $pending = $this->device->Multi_TransactionData[$id];
            $this->assertSame('error', $pending['__result']['status']);
            $remaining = $pending['__meta']['expiresAt'] - microtime(true);
            usleep((int) (max(0, $remaining) * 1000000) + 10000);
        });
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 250);
        $this->assertSame([self::PROBE, self::WRITE], $this->topics());
        $this->assertNoPending($this->device);
        $this->assertEquals(self::ERROR, $result);
    }

    public static function bridgeReplies(): iterable
    {
        yield 'different operation' => ['home/bridge/response/health_check', false, true];
        yield 'retained with id' => [self::OPTIONS, true, true];
        yield 'retained without id' => [self::OPTIONS, true, false];
        yield 'other base' => ['other/bridge/response/options', false, true];
        yield 'other id' => [self::OPTIONS, false, true, 1];
    }

    #[DataProvider('bridgeReplies')]
    public function testUnrelatedBridgeResponsesCannotCompleteAnOptionsRequest(string $topic, bool $retained, bool $withID, int $offset = 0): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($topic, $retained, $withID, $offset): void
        {
            $token = $withID ? ['transaction' => $request['transaction'] + $offset] : [];
            $this->receive($this->bridge, $topic, $token + self::OK, $retained);
            // Erst der nächste Broker-Poll bringt die echte Antwort. So verdeckt
            // das spätere Überschreiben des ersten Ergebnisses keine Fehlzuordnung.
            $this->client->onConfirmationRead = function () use ($request): void
            {
                $this->receive($this->bridge, self::OPTIONS, $request + self::ERROR);
            };
        };
        $this->assertEquals(self::ERROR, $this->send($this->bridge, '/bridge/request/options'));
        $this->assertNoPending($this->bridge);
    }

    public function testFirstBridgeErrorCannotBeReplacedByALaterSuccess(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $topic = 'home/bridge/response/device/binds/clear';
            $token = ['transaction' => $request['transaction']];
            $this->receive($this->bridge, $topic, $token + self::ERROR);
            $this->receive($this->bridge, $topic, $token + self::OK);
        };
        $this->assertFalse(@$this->bridge->ClearBinds('Remote'));
        $this->assertSame(['home/bridge/request/device/binds/clear'], $this->topics());
    }

    public function testUniqueLegacyBridgeReplyWithoutIdStillWorks(): void
    {
        $this->client->onTrackedPublish = function (): void
        {
            $this->receive($this->bridge, 'home/bridge/response/health_check', ['status' => 'ok', 'data' => ['healthy' => true]]);
        };
        $this->assertTrue($this->bridge->HealthCheck());
        $this->assertNoPending($this->bridge);
    }

    public function testBridgeRequiresTheExactResponsePathAndCanonicalId(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $id = $request['transaction'];
            $this->receive($this->bridge, self::OPTIONS . '/', self::OK);
            $this->receive($this->bridge, self::OPTIONS, ['transaction' => null] + self::OK);
            $this->receive($this->bridge, self::OPTIONS, ['transaction' => '0' . $id] + self::OK);
            $this->receive($this->bridge, self::OPTIONS, ['transaction' => $id, 'status' => 'ok', 'error' => 'Invalid']);
            $this->receive($this->bridge, self::OPTIONS, ['transaction' => (string) $id] + self::ERROR);
        };
        $this->assertEquals(self::ERROR, $this->send($this->bridge, '/bridge/request/options'));
        $this->assertNoPending($this->bridge);
    }

    public function testExtensionRejectsWrongOperationAndKeepsFirstMatchingReply(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $token = ['transaction' => $request['transaction']];
            $topic = 'home/SymconExtension/response/getDeviceInfo/Desk';
            $this->receive($this->device, self::LISTS . 'getGroups', $token + ['list' => []]);
            $this->receive($this->device, $topic, $token + ['friendly_name' => 'Desk']);
            $this->receive($this->device, $topic, $token + ['friendly_name' => 'Other']);
        };
        $this->assertSame(['friendly_name' => 'Desk'], $this->send($this->device, '/SymconExtension/request/getDeviceInfo/Desk'));
        $this->assertNoPending($this->device);
    }

    public static function bindingOperations(): iterable
    {
        yield 'bind' => ['bind', 'BindWithOptions'];
        yield 'unbind' => ['unbind', 'UnbindWithOptions'];
    }

    #[DataProvider('bindingOperations')]
    public function testBindingBooleanPreservesAcceptanceWhileTheResponseListsFailedClusters(string $operation, string $method): void
    {
        $data = ['from' => 'Remote', 'to' => 'Desk', 'clusters' => ['genOnOff'], 'failed' => ['genLevelCtrl']];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($operation, $data): void
        {
            $this->receive($this->bridge, 'home/bridge/response/device/' . $operation, [
                'transaction' => $request['transaction'], 'status' => 'ok', 'data' => $data
            ]);
        };
        // Bisheriges bool bedeutet Annahme durch die Bridge. Für eine differenzierte
        // Auswertung müssen auch die tatsächlich fehlgeschlagenen Cluster erhalten bleiben.
        $clusters = ['genOnOff', 'genLevelCtrl'];
        $this->assertTrue($this->bridge->$method('Remote', 'Desk', json_encode($clusters, JSON_THROW_ON_ERROR), false));
        $request = $this->payload(0);
        $this->assertSame($clusters, $request['clusters']);
        unset($request['transaction']);
        $topic = '/bridge/request/device/' . $operation;
        $result = $this->send($this->bridge, $topic, $request);
        $this->assertSame($data, $result['data']);
        $this->assertSame(['home' . $topic, 'home' . $topic], $this->topics());
    }

    public static function listResponses(): iterable
    {
        yield 'group instead of device' => [self::LISTS . 'getGroups', false];
        yield 'options instead of device' => [self::OPTIONS, false];
        yield 'retained device list' => [self::LISTS . 'getDevicesLight', true];
    }

    #[DataProvider('listResponses')]
    public function testConfiguratorRejectsUnrelatedListsWithTheRightId(string $topic, bool $retained): void
    {
        $configurator = $this->instance(self::CONFIGURATOR);
        $expected = ['list' => [['friendly_name' => 'Desk']]];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($configurator, $topic, $retained, $expected): void
        {
            $this->receive($configurator, $topic, $request + ['list' => [['friendly_name' => 'Wrong']]], $retained);
            $this->client->onConfirmationRead = function () use ($configurator, $request, $expected): void
            {
                $this->receive($configurator, self::LISTS . 'getDevicesLight', $request + $expected);
            };
        };
        $this->assertSame($expected, $this->send($configurator, '/SymconExtension/lists/request/getDevicesLight'));
    }

    public static function extensionDeviceNames(): iterable
    {
        yield 'ordinary' => ['Room/Lamp'];
        yield 'request inside name' => ['Room/request/Lamp'];
    }

    #[DataProvider('extensionDeviceNames')]
    public function testLegacyExtensionReplyPreservesTheDeviceName(string $name): void
    {
        $device = $this->instance(self::DEVICE, ['MQTTTopic' => $name]);
        $expected = ['friendly_name' => $name];
        $this->client->onTrackedPublish = function () use ($device, $expected, $name): void
        {
            $this->receive($device, 'home/SymconExtension/response/getDeviceInfo/' . $name, $expected);
        };
        $this->assertSame($expected, @$this->send($device, '/SymconExtension/request/getDeviceInfo/' . $name));
    }

    public function testRetainedExtensionResponseCannotReplaceFreshExposes(): void
    {
        $expected = ['friendly_name' => 'Desk', 'exposes' => [['property' => 'state']]];
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($expected): void
        {
            $topic = 'home/SymconExtension/response/getDeviceInfo/Desk';
            $this->receive($this->device, $topic, $request + ['exposes' => []], true);
            $this->client->onConfirmationRead = function () use ($request, $topic, $expected): void
            {
                $this->receive($this->device, $topic, $request + $expected);
            };
        };
        $this->assertSame($expected, $this->send($this->device, '/SymconExtension/request/getDeviceInfo/Desk'));
    }

    private function instance(string $module, array $properties = []): object
    {
        $id = IPS_CreateInstance($module);
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'home'] + $properties, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($id);
        IPS_ConnectInstance($id, $this->gateway);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        if ($module === self::DEVICE) {
            $instance->BUFFER_MQTT_SUSPENDED = false;
        }
        return $instance;
    }

    private function afterProbe(Closure $reply): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($reply): void
        {
            if (array_keys($request) === ['transaction']) {
                $this->receive($this->device, 'home/Desk/response/get', $request + self::OK);
                return;
            }
            $reply($request['transaction'], $reference);
        };
    }

    private function receive(object $receiver, string $topic, array $payload, bool $retained = false): void
    {
        $receiver->ReceiveData(json_encode([
            'Topic'   => $topic,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR)),
            'Retain'  => $retained
        ], JSON_THROW_ON_ERROR));
    }

    // Dieselbe Transportfunktion wie in den öffentlichen Aufrufen, mit kurzer Wartezeit.
    private function send(object $instance, string $topic, array $payload = []): array|bool
    {
        return (new ReflectionMethod($instance, 'SendData'))->invoke($instance, $topic, $payload, 500);
    }

    private function topics(): array
    {
        return array_column($this->client->publications, 'Topic');
    }

    private function payload(int $index): array
    {
        return json_decode(hex2bin($this->client->publications[$index]['Payload']), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertNoPending(object $instance): void
    {
        $this->assertSame([], (new ReflectionMethod($instance, 'ReadTransactionData'))->invoke($instance));
    }

    // Sekundenauflösung des Kernel-Stubs. Auch identische Schreibzugriffe müssen sichtbar sein.
    private function backdate(int $variable): array
    {
        $storage = new ReflectionProperty(IPS\VariableManager::class, 'variables');
        $all = $storage->getValue();
        $all[$variable]['VariableUpdated'] = 100;
        $all[$variable]['VariableChanged'] = 90;
        $storage->setValue(null, $all);
        return IPS_GetVariable($variable);
    }
}
