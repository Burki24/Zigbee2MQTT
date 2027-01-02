<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../Device/module.php';
require_once __DIR__ . '/../Group/module.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Protokolliert erfolgreiche Schreibzugriffe auch bei gleichem Wert in derselben Sekunde. */
final class MQTTRecordingDevice extends Zigbee2MQTTDevice
{
    public array $writes = [];
    public ?Closure $afterWrite = null;
    public ?Closure $beforeAllocation = null;
    public ?Closure $beforeRouting = null;

    protected function AcceptMQTTReport(string $topic, bool $availability, ?array $payload = null): bool
    {
        if ($this->beforeRouting !== null) {
            ($this->beforeRouting)();
        }
        return parent::AcceptMQTTReport($topic, $availability, $payload);
    }

    protected function SetValue(string $ident, mixed $value): bool
    {
        $written = parent::SetValue($ident, $value);
        if ($written) {
            $this->writes[] = [$ident, $this->GetValue($ident)];
            if ($this->afterWrite !== null) {
                ($this->afterWrite)($ident);
            }
        }
        return $written;
    }

    protected function SetValueDirect(string $ident, mixed $value): void
    {
        parent::SetValueDirect($ident, $value);
        if ($ident === 'device_status') {
            $this->writes[] = [$ident, $this->GetValue($ident)];
        }
    }

    protected function WriteAttributeString(string $Name, string $Value): bool
    {
        if ($Name === 'TransactionIdHighWaterMarkDecimal' && $this->beforeAllocation !== null) {
            ($this->beforeAllocation)();
        }
        return parent::WriteAttributeString($Name, $Value);
    }

    protected function WriteAttributeInteger(string $Name, int $Value): bool
    {
        if ($Name === 'TransactionIdHighWaterMark' && $this->beforeAllocation !== null) {
            ($this->beforeAllocation)();
        }
        return parent::WriteAttributeInteger($Name, $Value);
    }
}

final class MQTTRecordingGroup extends Zigbee2MQTTGroup
{
    public array $writes = [];
    public ?Closure $afterWrite = null;

    protected function SetValue(string $ident, mixed $value): bool
    {
        $written = parent::SetValue($ident, $value);
        if ($written) {
            $this->writes[] = [$ident, $this->GetValue($ident)];
            if ($this->afterWrite !== null) {
                ($this->afterWrite)();
            }
        }
        return $written;
    }
}

/** Fibers steuern die Reihenfolge am MQTT-Splitter und während der Variablenverarbeitung. */
#[Group('mqtt-concurrency')]
final class MQTTConcurrencyTest extends TestCase
{
    private const BRIDGE = '{00160D82-9E2F-D1BD-6D0B-952F945332C5}';
    private const DEVICE = '{E5BB36C6-A70B-EB23-3716-9151A09AC8A2}';
    private const OK = ['status' => 'ok', 'data' => []];
    private const ERROR = ['status' => 'error', 'data' => [], 'error' => 'Rejected'];
    private const GET = 'home/Desk/request/get';
    private const SET = 'home/Desk/request/set';
    private const HEALTH = 'home/bridge/response/health_check';
    private const OPTIONS = 'home/bridge/response/options';

    private int $gateway;
    private int $bridgeID;
    private int $deviceID;
    private DiscoveryMqtt5Client $client;
    private Zigbee2MQTTBridge $bridge;
    private MQTTRecordingDevice $device;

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
        $this->bridgeID = IPS_CreateInstance(self::BRIDGE);
        $this->bridge = $this->connect($this->bridgeID, ['MQTTPublishQoS' => 1]);
        $this->deviceID = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($this->deviceID, array_replace(
            IPS\ModuleLoader::getModule(self::DEVICE),
            ['Class' => MQTTRecordingDevice::class]
        ));
        $this->device = $this->connect($this->deviceID, ['MQTTTopic' => 'Desk']);
        $this->client->publications = [];
        $this->client->onTrackedPublish = static fn (string $reference, array $request) => Fiber::suspend($request['transaction']);
    }

    public static function operations(): iterable
    {
        foreach (['get', 'set'] as $first) {
            foreach (['get', 'set'] as $second) {
                yield "$first then $second, first reply first" => [$first, $second, false];
                yield "$first then $second, second reply first" => [$first, $second, true];
            }
        }
    }

    #[DataProvider('operations')]
    public function testOverlappingDeviceRequestsKeepTheirOwnResult(string $first, string $second, bool $reverse): void
    {
        $this->answerProbes();
        [$a, $idA] = $this->start(fn () => $this->command($first, 'ON'));
        [$b, $idB] = $this->start(fn () => $this->command($second, 'OFF'));
        $this->assertCount(3, array_unique([$this->payload(0)['transaction'], $idA, $idB]));
        $this->assertCount(2, $this->pending($this->device));
        $responses = [[$first, $idA, self::ERROR], [$second, $idB, self::OK]];
        foreach ($reverse ? array_reverse($responses) : $responses as [$operation, $id, $reply]) {
            $this->answer($operation, $id, $reply);
        }
        $this->answer($first, $idA, self::OK);
        $this->assertEquals(self::OK, $this->finish($b));
        $this->assertEquals(self::ERROR, $this->finish($a));
        $this->assertSame([self::GET, 'home/Desk/request/' . $first, 'home/Desk/request/' . $second], $this->topics());
        $this->assertSame([], $this->pending($this->device));
    }

    public function testDeviceAndExtensionRepliesCannotCompleteEachOther(): void
    {
        $this->answerProbes();
        [$write, $writeID] = $this->start(fn () => $this->command('set', 'ON'));
        $topic = '/SymconExtension/request/getDeviceInfo/Desk';
        [$info, $infoID] = $this->start(fn () => $this->send($this->device, $topic));
        $response = 'home/SymconExtension/response/getDeviceInfo/Desk';
        $this->answer('set', $infoID, self::OK);
        $this->receive($this->device, $response, ['transaction' => $writeID, 'friendly_name' => 'Wrong']);
        $this->answer('set', $writeID, self::ERROR);
        $this->receive($this->device, $response, ['transaction' => $infoID, 'friendly_name' => 'Desk']);
        $this->assertSame(['friendly_name' => 'Desk'], $this->finish($info));
        $this->assertEquals(self::ERROR, $this->finish($write));
        $this->assertSame([], $this->pending($this->device));
    }

    public function testTwoInstancesWithTheSameCounterCannotConfirmOneAnothersWrite(): void
    {
        $other = $this->connect(IPS_CreateInstance(self::DEVICE), ['MQTTTopic' => 'Desk']);
        // Gleicher persistierter Zähler nach einem Rücksprung der Systemzeit.
        $mark = sprintf('%.0F', microtime(true) * 1000000 + 60000000);
        foreach ([$this->device, $other] as $device) {
            (new ReflectionMethod($device, 'WriteAttributeString'))->invoke($device, 'TransactionIdHighWaterMarkDecimal', $mark);
        }
        $this->client->onTrackedPublish = function (string $reference, array $request) use ($other): void
        {
            if (isset($request['state'])) {
                Fiber::suspend($request['transaction']);
                return;
            }
            foreach ([$this->device, $other] as $device) {
                $this->receive($device, 'home/Desk/response/get', $request + self::OK);
            }
        };
        [$a, $idA] = $this->start(fn () => $this->command('set', 'ON'));
        [$b, $idB] = $this->start(fn () => $other->RequestSet(['state' => 'OFF'], 1000));
        foreach ([$this->device, $other] as $device) {
            $this->receive($device, 'home/Desk/response/set', ['transaction' => $idB] + self::OK);
            $this->receive($device, 'home/Desk/response/set', ['transaction' => $idA] + self::ERROR);
        }
        $this->assertEquals(self::OK, $this->finish($b));
        $this->assertEquals(self::ERROR, $this->finish($a));
        $this->assertNotSame($idA, $idB);
    }

    public function testBusyTransactionAllocatorCannotTurnAProbeIntoAClassicToggle(): void
    {
        $this->device->beforeAllocation = static fn () => Fiber::suspend('locked');
        $first = new Fiber(fn () => $this->send($this->device, '/SymconExtension/request/getDeviceInfo/Desk', 10000));
        $this->assertSame('locked', $first->start());
        $this->device->beforeAllocation = null;
        $second = @$this->device->RequestSet(['state' => 'TOGGLE'], 500);
        $id = $first->resume();
        $this->receive($this->device, 'home/SymconExtension/response/getDeviceInfo/Desk', [
            'transaction' => $id, 'friendly_name' => 'Desk'
        ]);
        $this->assertSame(['friendly_name' => 'Desk'], $this->finish($first));
        $this->assertSame(['home/SymconExtension/request/getDeviceInfo/Desk'], $this->topics());
        $this->assertSame('unavailable', $second['status']);
        $this->assertSame([], $this->pending($this->device));
    }

    public function testOlderSilentProbeCannotDowngradeANewerConfirmedRequest(): void
    {
        [$older, $probeA] = $this->start(fn () => @$this->device->RequestSet(['state' => 'ON'], 500));
        [$newer, $probeB] = $this->start(fn () => $this->command('set', 'OFF'));
        $this->assertNotSame($probeA, $probeB);
        $this->answer('get', $probeB, self::OK);
        $writeID = $newer->resume();
        $this->answer('set', $writeID, self::OK);
        $this->assertEquals(self::OK, $this->finish($newer));
        // Die ältere Probe läuft ohne Antwort aus. Sie darf kein klassisches ON auslösen.
        $command = $older->resume();
        if ($older->isSuspended()) {
            $this->answer('set', $command, self::OK);
            $older->resume();
        }
        $this->assertTrue($older->isTerminated());
        $this->answer('get', $probeA, self::OK);
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->answer('get', $request['transaction'], self::OK);
        };
        $next = $this->device->RequestGet(['state' => ''], 500);
        $this->assertSame([self::GET, self::GET, self::SET], array_slice($this->topics(), 0, 3));
        $this->assertSame([], array_values(array_intersect($this->topics(), ['home/Desk/set', 'home/Desk/get'])));
        $this->assertSame('ok', $next['status']);
        $this->assertSame([], $this->pending($this->device));
    }

    public function testSessionChangeDuringAllocationStopsTheWriteBeforePublication(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->answer('get', $request['transaction'], self::OK);
        };
        $this->assertSame(self::OK, $this->command('get', ''));
        $this->client->publications = [];
        $this->device->beforeAllocation = function (): void
        {
            $this->receive($this->bridge, 'home/bridge/state', ['state' => 'offline']);
        };
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 100);
        $this->assertSame([], $this->topics());
        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $this->pending($this->device));
    }

    public function testCommandThatExpiredDuringAllocationNeverReachesThePublisher(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            $this->answer('get', $request['transaction'], self::OK);
        };
        $this->assertEquals(self::OK, $this->command('get', ''));
        $this->client->publications = [];
        $this->client->onTrackedPublish = null;
        // Der Auftrag läuft im kritischen Abschnitt ab, noch vor der MQTT-Übergabe.
        $this->device->beforeAllocation = static fn () => usleep(80000);
        $result = @$this->device->RequestSet(['state' => 'TOGGLE'], 30);
        $this->assertSame([], $this->topics());
        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $this->pending($this->device));
    }

    public function testTimedOutWriteCannotConsumeASiblingReplyOrResendItsPayload(): void
    {
        $this->answerProbes();
        [$a, $idA] = $this->start(fn () => $this->command('set', 'ON'));
        [$b, $idB] = $this->start(fn () => @$this->device->RequestSet(['state' => 'TOGGLE'], 50));
        $this->assertSame('unconfirmed', $this->finish($b)['status']);
        $this->assertSame([$idA], array_keys($this->pending($this->device)));
        $this->answer('set', $idB, self::OK);
        $this->answer('set', $idA, self::ERROR);
        $this->assertEquals(self::ERROR, $this->finish($a));
        $this->assertSame([self::GET, self::SET, self::SET], $this->topics());
        $this->assertSame('TOGGLE', $this->payload(2)['state']);
        $this->assertSame([], $this->pending($this->device));
    }

    public function testUnlabelledReplyIsIgnoredWhileTwoBridgeRequestsArePending(): void
    {
        [$a, $idA] = $this->start(fn () => $this->send($this->bridge, '/bridge/request/options'));
        [$b, $idB] = $this->start(fn () => $this->send($this->bridge, '/bridge/request/options'));
        $this->receive($this->bridge, self::OPTIONS, self::OK);
        $pending = $this->pending($this->bridge);
        $this->assertNull($pending[$idA]['__result']);
        $this->assertNull($pending[$idB]['__result']);
        $this->receive($this->bridge, self::OPTIONS, ['transaction' => $idB] + self::ERROR);
        $this->receive($this->bridge, self::OPTIONS, ['transaction' => $idA] + self::OK);
        $this->assertEquals(self::OK, $this->finish($a));
        $this->assertEquals(self::ERROR, $this->finish($b));
        $this->assertSame([], $this->pending($this->bridge));
    }

    public static function lateReplies(): iterable
    {
        yield 'bridge with id' => [false, true];
        yield 'bridge without id' => [false, false];
        yield 'extension with id' => [true, true];
        yield 'extension without id' => [true, false];
    }

    #[DataProvider('lateReplies')]
    public function testInterruptedRequestRejectsOldResponsesAcrossABridgeRestart(bool $extension, bool $withID): void
    {
        $instance = $extension ? $this->device : $this->bridge;
        $request = $extension ? '/SymconExtension/request/getDeviceInfo/Desk' : '/bridge/request/options';
        $response = $extension ? 'home/SymconExtension/response/getDeviceInfo/Desk' : self::OPTIONS;
        $stale = $extension ? ['exposes' => []] : self::OK;
        $fresh = $extension ? ['exposes' => [['property' => 'state']]] : self::ERROR;
        $this->receive($this->bridge, 'home/bridge/state', ['state' => 'online']);
        [$old, $oldID] = $this->start(fn () => @$this->send($instance, $request, 150));
        $this->receive($this->bridge, 'home/bridge/state', ['state' => 'offline']);
        $this->receive($this->bridge, 'home/bridge/state', ['state' => 'online']);
        $reply = ($withID ? ['transaction' => $oldID] : []) + $stale;
        $this->receive($instance, $response, $reply);
        $this->assertFalse($this->finish($old));

        [$next, $newID] = $this->start(fn () => $this->send($instance, $request));
        $this->receive($instance, $response, $reply);
        $this->receive($instance, $response, ['transaction' => $newID] + $fresh);
        $this->assertEquals($fresh, $this->finish($next));
        $this->assertSame([], $this->pending($instance));
        $this->assertSame(array_fill(0, 2, 'home' . $request), $this->topics());
    }

    #[DataProvider('lateReplies')]
    public function testLateResponseCannotCompleteTheImmediateReplacementRequest(bool $extension, bool $withID): void
    {
        $instance = $extension ? $this->device : $this->bridge;
        $request = $extension ? '/SymconExtension/request/getDeviceInfo/Desk' : '/bridge/request/options';
        $response = $extension ? 'home/SymconExtension/response/getDeviceInfo/Desk' : self::OPTIONS;
        $stale = $extension ? ['exposes' => []] : self::OK;
        $fresh = $extension ? ['exposes' => [['property' => 'state']]] : self::ERROR;
        [$old, $oldID] = $this->start(fn () => @$this->send($instance, $request, 40));
        $this->assertFalse($this->finish($old));
        [$next, $newID] = $this->start(fn () => $this->send($instance, $request));
        $this->assertNotSame($oldID, $newID);
        $this->receive($instance, $response, ($withID ? ['transaction' => $oldID] : []) + $stale);
        // Nur eine noch offene Anfrage gelangt bis zum nächsten Broker-Poll.
        $this->client->onConfirmationRead = function () use ($instance, $response, $newID, $fresh): void
        {
            $this->receive($instance, $response, ['transaction' => $newID] + $fresh);
        };
        $this->assertEquals($fresh, $this->finish($next));
        $this->assertSame([], $this->pending($instance));
    }

    public function testOverlappingRequestDoesNotInheritAnIdlessReplyAfterItsSiblingExpires(): void
    {
        [$older] = $this->start(fn () => @$this->send($this->bridge, '/bridge/request/options', 100));
        [$current, $id] = $this->start(fn () => $this->send($this->bridge, '/bridge/request/options'));
        $this->assertFalse($this->finish($older));
        $this->receive($this->bridge, self::OPTIONS, self::OK);
        $this->receive($this->bridge, self::OPTIONS, ['transaction' => $id] + self::ERROR);
        $this->assertEquals(self::ERROR, $this->finish($current));
        $this->assertSame([], $this->pending($this->bridge));
    }

    public function testUnsentExtensionRequestDoesNotBlockALegacyReply(): void
    {
        $request = '/SymconExtension/request/getDeviceInfo/Desk';
        $this->device->beforeAllocation = static fn () => usleep(80000);
        $this->assertFalse(@$this->send($this->device, $request, 30));
        $this->assertSame([], $this->topics());
        $this->device->beforeAllocation = null;
        [$next] = $this->start(fn () => $this->send($this->device, $request));
        $this->receive($this->device, 'home/SymconExtension/response/getDeviceInfo/Desk', ['exposes' => []]);
        $this->assertSame(['exposes' => []], $this->finish($next));
    }

    public function testLegacyRepliesResumeAfterTheTimeoutGuardExpires(): void
    {
        [$old] = $this->start(fn () => @$this->send($this->bridge, '/bridge/request/options', 40));
        $this->assertFalse($this->finish($old));
        // Den Ablauf simulieren, ohne den Test mehrere Sekunden anzuhalten.
        $buffer = 'LateMQTTResponses';
        $recent = json_decode((new ReflectionMethod($this->bridge, 'GetBuffer'))->invoke($this->bridge, $buffer), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(1, $recent);
        $recent[array_key_first($recent)] = microtime(true) - 1;
        (new ReflectionMethod($this->bridge, 'SetBuffer'))->invoke($this->bridge, $buffer, json_encode($recent, JSON_THROW_ON_ERROR));
        [$next] = $this->start(fn () => $this->send($this->bridge, '/bridge/request/options'));
        $this->receive($this->bridge, self::OPTIONS, self::OK);
        $this->assertSame(self::OK, $this->finish($next));
    }

    public function testAnUnrelatedTimeoutDoesNotDisableTheUniqueLegacyFallback(): void
    {
        [$old] = $this->start(fn () => @$this->send($this->bridge, '/bridge/request/options', 40));
        $this->assertFalse($this->finish($old));
        [$health] = $this->start(fn () => $this->send($this->bridge, '/bridge/request/health_check'));
        $result = ['status' => 'ok', 'data' => ['healthy' => true]];
        $this->receive($this->bridge, self::HEALTH, $result);
        $this->assertEquals($result, $this->finish($health));
    }

    public function testWatchdogAndManualHealthCheckUseIndependentTransactions(): void
    {
        IPS_DisconnectInstance($this->bridgeID);
        $this->bridge = $this->connect($this->bridgeID, ['MQTTPublishQoS' => 1, 'WatchdogEnabled' => true]);
        $this->client->publications = [];
        $this->bridge->RequestAction('CheckWatchdog', true);
        $watchdog = $this->payload(0)['transaction'];
        $this->assertStringStartsWith('symcon-watchdog-', $watchdog);
        $lastContact = IPS_GetObjectIDByIdent('watchdog_last_contact', $this->bridgeID);
        [$check, $id] = $this->start(fn () => $this->bridge->HealthCheck());
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $id, 'status' => 'ok', 'data' => ['healthy' => false]
        ]);
        $this->assertSame(0, GetValue($lastContact));
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $watchdog, 'status' => 'ok', 'data' => ['healthy' => true]
        ]);
        $this->assertGreaterThan(0, GetValue($lastContact));
        $this->assertFalse($this->finish($check));
        $this->assertSame([], $this->pending($this->bridge));
    }

    public function testDelayedCallerCannotOverwriteANewerBridgeHealthResult(): void
    {
        [$older, $idA] = $this->start(fn () => $this->bridge->HealthCheck());
        [$newer, $idB] = $this->start(fn () => $this->bridge->HealthCheck());
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $idA, 'status' => 'ok', 'data' => ['healthy' => true]
        ]);
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $idB, 'status' => 'ok', 'data' => ['healthy' => false]
        ]);
        $this->assertFalse($this->finish($newer));
        $this->assertTrue($this->finish($older));
        $state = (new ReflectionMethod($this->bridge, 'ReadAttributeArray'))->invoke($this->bridge, 'DiagnosticHealth');
        $this->assertFalse($state['healthy']);
    }

    public function testFormAndScriptPreserveTheNewerSuccessfulHealthCheck(): void
    {
        [$older, $idA] = $this->start(fn () => $this->bridge->HealthCheck());
        [$form, $idB] = $this->start(fn () => $this->bridge->RequestAction('RunHealthCheck', true));
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $idB, 'status' => 'ok', 'data' => ['healthy' => true]
        ]);
        $this->finish($form);
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $idA, 'status' => 'ok', 'data' => ['healthy' => false]
        ]);
        $this->assertFalse($this->finish($older));
        $this->assertTrue($this->diagnostic('DiagnosticHealth')['healthy']);
    }

    public function testFreshHealthReportSurvivesDelayedRequestAndKeepsItsOwnFields(): void
    {
        [$check, $id] = $this->start(fn () => $this->bridge->HealthCheck());
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $id, 'status' => 'ok', 'data' => ['healthy' => false]
        ]);
        $this->receive($this->bridge, 'home/bridge/health', ['healthy' => true, 'uptime' => 80]);
        $this->assertFalse($this->finish($check));
        $state = $this->diagnostic('DiagnosticHealth');
        $this->assertTrue($state['healthy']);
        $this->assertSame(80, $state['uptime']);
    }

    public function testDelayedCoordinatorCheckReturnsItsOwnResultWithoutReplacingNewerRouters(): void
    {
        [$older, $idA] = $this->start(fn () => $this->bridge->CoordinatorCheck());
        [$newer, $idB] = $this->start(fn () => $this->bridge->CoordinatorCheck());
        $topic = 'home/bridge/response/coordinator_check';
        $routers = [['friendly_name' => 'Remote']];
        $this->receive($this->bridge, $topic, [
            'transaction' => $idA, 'status' => 'ok', 'data' => ['missing_routers' => []]
        ]);
        $this->receive($this->bridge, $topic, [
            'transaction' => $idB, 'status' => 'ok', 'data' => ['missingRouters' => $routers]
        ]);
        $this->assertFalse($this->finish($newer));
        $this->assertTrue($this->finish($older));
        $this->assertSame($routers, $this->diagnostic('DiagnosticCoordinator')['missingRouters'] ?? []);
    }

    public function testRetainedHealthDoesNotReplaceALiveCheck(): void
    {
        [$check, $id] = $this->start(fn () => $this->bridge->HealthCheck());
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $id, 'status' => 'ok', 'data' => ['healthy' => true]
        ]);
        $this->assertTrue($this->finish($check));
        $this->bridge->ReceiveData(json_encode([
            'Topic'   => 'home/bridge/health',
            'Retain'  => true,
            'Payload' => bin2hex('{"healthy":false}')
        ], JSON_THROW_ON_ERROR));
        $this->assertTrue($this->diagnostic('DiagnosticHealth')['healthy']);
    }

    public function testHealthTelemetryWithoutHealthyDoesNotSuppressAnOutstandingCheck(): void
    {
        $this->receive($this->bridge, 'home/bridge/health', ['healthy' => false]);
        [$check, $id] = $this->start(fn () => $this->bridge->HealthCheck());
        $this->receive($this->bridge, 'home/bridge/health', ['uptime' => 80]);
        $this->receive($this->bridge, self::HEALTH, [
            'transaction' => $id, 'status' => 'ok', 'data' => ['healthy' => true]
        ]);
        $this->assertTrue($this->finish($check));
        $state = $this->diagnostic('DiagnosticHealth');
        $this->assertTrue($state['healthy']);
        $this->assertSame(80, $state['uptime']);
    }

    public static function reportOrders(): iterable
    {
        yield 'state before response' => ['before'];
        yield 'state after response' => ['after'];
        yield 'state after return' => ['later'];
    }

    #[DataProvider('reportOrders')]
    public function testOnlyActualStateReportsWriteTheVariableDuringARequest(string $order): void
    {
        $state = $this->switches();
        $action = IPS_CreateScript(0);
        IPS_SetVariableCustomAction($state, $action);
        $this->answerProbes();
        [$write, $id] = $this->start(fn () => $this->command('set', 'ON'));
        $this->assertSame([], $this->device->writes);
        if ($order === 'before') {
            $this->report(['state' => 'ON']);
        }
        $this->answer('set', $id, self::OK);
        if ($order === 'after') {
            $this->report(['state' => 'ON']);
        }
        $this->assertEquals(self::OK, $this->finish($write));
        if ($order === 'later') {
            $this->assertFalse(GetValue($state));
            $this->assertSame([], $this->device->writes);
            $this->report(['state' => 'ON']);
        }
        // Eine verspätete Gegenantwort darf den Schaltzustand nicht zurücksetzen.
        $this->answer('set', $id, self::ERROR);
        $this->assertTrue(GetValue($state));
        $this->report(['state' => 'ON']);
        $this->report(['state' => 'OFF']);
        $this->assertSame([['state', true], ['state', true], ['state', false]], $this->device->writes);
        $this->assertSame($state, IPS_GetObjectIDByIdent('state', $this->deviceID));
        $this->assertSame($action, IPS_GetVariable($state)['VariableCustomAction']);
        $this->assertSame([self::GET, self::SET], $this->topics());
    }

    public function testReconnectReadReportsCannotCompleteAPendingToggle(): void
    {
        $state = $this->switches();
        $this->answerProbes();
        [$write, $id] = $this->start(fn () => $this->command('set', 'TOGGLE'));
        foreach (['offline', 'online', 'online'] as $status) {
            $this->receive($this->device, 'home/Desk/availability', ['state' => $status]);
        }
        $this->report(['state' => 'ON']);
        $this->report(['brightness' => 80]);
        $this->report(['color_temp' => 250]);
        $this->assertTrue(GetValue($state));
        $this->assertNull($this->pending($this->device)[$id]['__result']);
        $this->answer('set', $id, self::ERROR);
        $this->assertEquals(self::ERROR, $this->finish($write));
        $this->assertSame([
            ['device_status', false], ['device_status', true], ['device_status', true], ['state', true]
        ], $this->device->writes);
        $this->assertSame([self::GET, self::SET], $this->topics());
    }

    public function testStateWithoutTransactionFollowsMqttArrivalOrderWhenCommandsFinishInReverse(): void
    {
        $state = $this->switches();
        $this->answerProbes();
        [$a, $idA] = $this->start(fn () => $this->command('set', 'ON'));
        [$b, $idB] = $this->start(fn () => $this->command('set', 'OFF'));
        // Bei unterschiedlicher Converter-Laufzeit kann der zweite Befehl zuerst fertig sein.
        $this->report(['state' => 'OFF']);
        $this->answer('set', $idB, self::OK);
        $this->assertEquals(self::OK, $this->finish($b));
        $this->assertFalse(GetValue($state));
        $this->report(['state' => 'ON']);
        $this->answer('set', $idA, self::OK);
        $this->assertEquals(self::OK, $this->finish($a));
        $this->assertSame([['state', false], ['state', true]], $this->device->writes);
        $this->assertTrue(GetValue($state));
        $this->assertSame('ON', $this->device->GetVariableMaintenanceInputs()['LastPayload']['state']);
        $this->assertSame([self::GET, self::SET, self::SET], $this->topics());
    }

    public function testExistingAutomationCanReadAndWriteWhileAConfirmedCommandIsPending(): void
    {
        $state = $this->switches();
        $this->answerProbes();
        [$write, $id] = $this->start(fn () => $this->command('set', 'ON'));
        $this->assertTrue($this->device->WriteValueBoolean('state', false));
        $this->assertTrue($this->device->ReadValue('state'));
        $this->assertSame([], $this->device->writes);
        $this->assertSame(['state' => 'OFF'], $this->payload(2));
        $this->assertSame(['state' => ''], $this->payload(3));
        $this->report(['state' => 'ON']);
        $this->report(['state' => 'OFF']);
        $this->answer('set', $id, self::OK);
        $this->assertEquals(self::OK, $this->finish($write));
        $this->assertFalse(GetValue($state));
        $this->assertSame([['state', true], ['state', false]], $this->device->writes);
        $this->assertSame([self::GET, self::SET, 'home/Desk/set', 'home/Desk/get'], $this->topics());
    }

    public function testAnUpdateCanTriggerAFollowUpReadWhileTheOriginalWriteStillWaits(): void
    {
        $state = $this->switches();
        $this->answerProbes();
        [$write, $writeID] = $this->start(fn () => $this->command('set', 'ON'));
        $read = null;
        $this->device->afterWrite = function (string $ident) use (&$read): void
        {
            if ($ident === 'state') {
                $read = $this->device->RequestGet(['state_right' => ''], 1000);
            }
        };
        [$report, $readID] = $this->start(fn () => $this->report(['state' => 'ON', 'state_right' => 'OFF']));
        $this->assertTrue(GetValue($state));
        $this->assertNotSame($writeID, $readID);
        $this->answer('set', $writeID, self::ERROR);
        $this->answer('get', $readID, self::OK);
        $this->finish($report);
        $this->assertEquals(self::OK, $read);
        $this->assertEquals(self::ERROR, $this->finish($write));
        $this->assertSame([['state', true], ['state_right', false]], $this->device->writes);
        $this->assertSame([self::GET, self::SET, self::GET], $this->topics());
        $this->assertSame([], $this->pending($this->device));
    }

    public function testLateStateStillUpdatesAfterTheRequestTimedOutButItsReplyDoesNot(): void
    {
        $state = $this->switches();
        $this->answerProbes();
        [$write, $id] = $this->start(fn () => @$this->device->RequestSet(['state' => 'ON'], 50));
        $this->assertSame('unconfirmed', $this->finish($write)['status']);
        $this->answer('set', $id, self::OK);
        $this->assertSame([], $this->device->writes);
        $this->assertFalse(GetValue($state));
        $this->report(['state' => 'ON']);
        $this->answer('set', $id, self::ERROR);
        $this->assertTrue(GetValue($state));
        $this->assertSame([['state', true]], $this->device->writes);
        $this->assertSame([self::GET, self::SET], $this->topics());
    }

    public function testWriteOnlyActionStillStoresItsValueWhileAnotherPropertyIsBeingRead(): void
    {
        $this->switches(2);
        $right = IPS_GetObjectIDByIdent('state_right', $this->deviceID);
        $this->answerProbes();
        [$read, $id] = $this->start(fn () => $this->command('get', ''));
        $this->assertFalse(GetValue($right));
        $this->assertTrue($this->device->WriteValueBoolean('state_right', true));
        $this->assertTrue(GetValue($right));
        $this->answer('get', $id, self::ERROR);
        $this->assertEquals(self::ERROR, $this->finish($read));
        $this->assertTrue(GetValue($right));
        $this->assertSame([self::GET, self::GET, 'home/Desk/set'], $this->topics());
        $this->assertSame(['state_right' => 'ON'], $this->payload(2));
    }

    public function testResponseCanArriveInsideAStateUpdateWithoutLosingASecondValue(): void
    {
        $this->switches();
        $this->answerProbes();
        [$read, $id] = $this->start(fn () => $this->command('get', ''));
        $this->device->afterWrite = function (string $ident) use ($id): void
        {
            if ($ident === 'state') {
                $this->answer('get', $id, self::OK);
            }
        };
        $this->report(['state' => 'ON', 'state_right' => 'OFF']);
        $this->assertEquals(self::OK, $this->finish($read));
        $this->assertSame([['state', true], ['state_right', false]], $this->device->writes);
        $this->assertSame([], $this->pending($this->device));
    }

    public static function overlappingStates(): iterable
    {
        yield 'two complete reports' => [['state' => 'OFF', 'state_right' => 'OFF']];
        yield 'only the second channel updated' => [['state_right' => 'OFF']];
        yield 'identical values still count as updates' => [['state' => 'ON', 'state_right' => 'ON']];
    }

    #[DataProvider('overlappingStates')]
    public function testOverlappingStateReportsPreserveEachWriteAndTheLatestValue(array $later): void
    {
        $this->switches();
        $this->device->afterWrite = function (string $ident): void
        {
            if ($ident === 'state') {
                $this->device->afterWrite = null;
                Fiber::suspend();
            }
        };
        $first = new Fiber(fn () => $this->report(['state' => 'ON', 'state_right' => 'ON']));
        $first->start();
        $this->assertTrue($first->isSuspended());
        $this->report($later);
        $this->finish($first);
        $expected = [['state', true], ['state_right', true]];
        foreach ($later as $key => $value) {
            $expected[] = [$key, $value === 'ON'];
        }
        $last = $this->device->GetVariableMaintenanceInputs()['LastPayload'];
        $this->assertSame($later['state_right'], $last['state_right']);
        $this->assertSame($last['state_right'] === 'ON', GetValue(IPS_GetObjectIDByIdent('state_right', $this->deviceID)));
        $this->assertSame($expected, $this->device->writes);
    }

    public function testGroupReportsFinishBeforeTheNextReportStarts(): void
    {
        $id = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($id, array_replace(
            IPS\ModuleLoader::getModule('{11BF3773-E940-469B-9DD7-FB9ACD7199A2}'),
            ['Class' => MQTTRecordingGroup::class]
        ));
        $group = $this->connect($id, ['MQTTTopic' => 'Lights', 'GroupId' => 12]);
        $group->BUFFER_MQTT_SUSPENDED = false;
        $this->receive($group, 'home/Lights', ['exposes' => [
            ['type' => 'switch', 'features' => [[
                'property' => 'state', 'name' => 'state', 'type' => 'binary',
                'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7
            ]]],
            ['type' => 'switch', 'features' => [[
                'property' => 'state_right', 'name' => 'state', 'type' => 'binary',
                'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7
            ]]]
        ]]);
        $group->writes = [];
        $group->afterWrite = function () use ($group): void
        {
            $group->afterWrite = null;
            $this->receive($group, 'home/Lights', ['state' => 'OFF', 'state_right' => 'OFF']);
        };
        $this->receive($group, 'home/Lights', ['state' => 'ON', 'state_right' => 'ON', 'arm_code' => 'group-secret']);
        $this->assertArrayNotHasKey('arm_code', $group->lastPayload);
        $this->assertSame([['state', true], ['state_right', true], ['state', false], ['state_right', false]], $group->writes);
    }

    public function testFloatingPointArrivalTimesPreserveReportsAndRejectStaleZoneAndHealthUpdates(): void
    {
        $this->switches();
        $now = 1234567890123456.0;
        $run = (new ReflectionMethod($this->device, 'RunOrderedMQTTReport'))->getClosure($this->device);
        $run(['Topic' => 'home/Desk', 'Payload' => bin2hex('{"state":"ON"}')], $now);
        $this->assertSame([['state', true]], $this->device->writes);

        (new ReflectionMethod($this->device, 'WriteAttributeString'))->invoke($this->device, 'Model', 'FP400');
        (new ReflectionMethod($this->device, 'SetBuffer'))->invoke($this->device, 'FP400ZoneReportBoundary', '1234567890123456');
        $accept = (new ReflectionMethod($this->device, 'AcceptNativeZonesReport'))->getClosure($this->device);
        $this->assertFalse($accept('{"native_zones":[]}', false, $now - 1));
        $this->assertTrue($accept('{"native_zones":[]}', false, $now));

        $store = (new ReflectionMethod($this->bridge, 'StoreDiagnosticResult'))->getClosure($this->bridge);
        $store('DiagnosticHealth', ['healthy' => true], $now);
        $store('DiagnosticHealth', ['healthy' => false], $now - 1);
        $this->assertTrue($this->diagnostic('DiagnosticHealth')['healthy']);
    }

    public function testQueuedReportHidesAccessCodesBeforeItIsBuffered(): void
    {
        $this->switches();
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->report(['state' => 'OFF', 'arm_code' => 'queued-secret']);
            $queue = $this->device->Multi_PendingMQTTReports;
            $this->assertCount(1, $queue);
            $this->assertStringNotContainsString('queued-secret', serialize($queue));
            $this->assertStringNotContainsString(bin2hex('queued-secret'), serialize($queue));
        };
        $this->report(['state' => 'ON']);
        $this->assertSame([['state', true], ['state', false]], $this->device->writes);
        $this->assertSame(['state' => 'OFF'], $this->device->latestPayload);
    }

    public function testQueuedReportsKeepPartialUpdatesAndAvailabilityInArrivalOrder(): void
    {
        $this->switches();
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->report(['state_right' => 'OFF']);
            $this->receive($this->device, 'home/Desk/availability', ['state' => 'online']);
            $this->report(['state' => 'OFF']);
            $this->report(['state' => 'OFF']);
        };
        $this->report(['state' => 'ON', 'state_right' => 'ON']);
        $this->assertSame([
            ['state', true], ['state_right', true], ['state_right', false],
            ['device_status', true], ['state', false], ['state', false]
        ], $this->device->writes);
        $inputs = $this->device->GetVariableMaintenanceInputs();
        $this->assertSame(['state' => 'OFF'], $inputs['LatestPayload']);
        $this->assertSame('OFF', $inputs['LastPayload']['state_right']);
    }

    public function testFailedWriteDrainsQueuedReportsBeforeRethrowingAndReleasesTheInstance(): void
    {
        $this->switches();
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->report(['state_right' => 'ON']);
            throw new RuntimeException('Interrupted report');
        };
        try {
            $this->report(['state' => 'ON']);
            $this->fail('Missing write error');
        } catch (RuntimeException $error) {
            $this->assertSame('Interrupted report', $error->getMessage());
        }
        $this->report(['state' => 'OFF']);
        $this->assertSame([['state', true], ['state_right', true], ['state', false]], $this->device->writes);
    }

    public function testLargeQueuedReportAndNestedUpdateRemainInOrderAcrossBatches(): void
    {
        $this->switches();
        $text = bin2hex(random_bytes(10000));
        $this->device->afterWrite = function () use ($text): void
        {
            $this->device->afterWrite = function (): void
            {
                $this->device->afterWrite = null;
                $this->report(['state' => 'OFF']);
            };
            $this->report(['state_right' => 'ON', 'description' => $text]);
            $this->report(['state_right' => 'OFF']);
        };
        $this->report(['state' => 'ON']);
        $this->assertSame([['state', true], ['state_right', true], ['state_right', false], ['state', false]], $this->device->writes);
        $inputs = $this->device->GetVariableMaintenanceInputs();
        $this->assertSame(['state' => 'OFF'], $inputs['LatestPayload']);
        $this->assertSame($text, $inputs['LastPayload']['description']);
    }

    public function testSlowRoutingLookupCannotReverseTwoStateReports(): void
    {
        $this->switches();
        $this->device->beforeRouting = function (): void
        {
            $this->device->beforeRouting = null;
            $this->report(['state' => 'OFF']);
        };
        $this->report(['state' => 'ON']);
        $this->assertSame([['state', true], ['state', false]], $this->device->writes);
    }

    public function testQueuedReportsDoNotCrossAReconnectToTheSameGateway(): void
    {
        $this->switches();
        $offset = \count(IPS\DebugServer::getDebugMessages($this->deviceID));
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->report(['state' => 'OFF']);
            $this->device->MessageSink(time(), $this->deviceID, FM_DISCONNECT, []);
            $this->device->MessageSink(time(), $this->deviceID, FM_CONNECT, []);
            $this->report(['state_right' => 'ON']);
        };
        $this->report(['state' => 'ON']);
        $this->assertSame([['state', true], ['state_right', true]], $this->device->writes);
        $messages = \array_slice(IPS\DebugServer::getDebugMessages($this->deviceID), $offset);
        $this->assertStringContainsString('Gepufferte Nachricht verworfen', implode("\n", array_column($messages, 'Data')));
    }

    public function testQueuedReportCannotFollowTheInstanceToAnotherGateway(): void
    {
        $this->switches();
        $this->device->afterWrite = function (): void
        {
            $this->device->afterWrite = null;
            $this->report(['state' => 'OFF']);
            $other = IPS_CreateInstance('{7B0A22DD-3D1D-4812-A178-64F11B37A17D}');
            IPS_ApplyChanges($other);
            IPS_DisconnectInstance($this->deviceID);
            IPS_ConnectInstance($this->deviceID, $other);
        };
        $this->report(['state' => 'ON']);
        $this->assertSame([['state', true]], $this->device->writes);
        $this->assertSame('ON', $this->device->GetVariableMaintenanceInputs()['LastPayload']['state']);
    }

    private function diagnostic(string $attribute): array
    {
        return (new ReflectionMethod($this->bridge, 'ReadAttributeArray'))->invoke($this->bridge, $attribute);
    }

    private function switches(int $rightAccess = 7): int
    {
        $binary = ['type' => 'binary', 'value_on' => 'ON', 'value_off' => 'OFF', 'access' => 7];
        $this->report([
            'exposes' => [
                ['name' => 'state', 'property' => 'state'] + $binary,
                ['name' => 'state', 'property' => 'state_right', 'endpoint' => 'right', 'access' => $rightAccess] + $binary
            ],
            'state'       => 'OFF',
            'state_right' => 'OFF'
        ]);
        $this->device->writes = [];
        return IPS_GetObjectIDByIdent('state', $this->deviceID);
    }

    private function report(array $payload): void
    {
        $this->receive($this->device, 'home/Desk', $payload);
    }

    private function connect(int $id, array $properties): object
    {
        IPS_SetConfiguration($id, json_encode(['MQTTBaseTopic' => 'home'] + $properties, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($id);
        IPS_ConnectInstance($id, $this->gateway);
        $instance = IPS\InstanceManager::getInstanceInterface($id);
        if ($instance instanceof Zigbee2MQTTDevice) {
            $instance->BUFFER_MQTT_SUSPENDED = false;
        }
        return $instance;
    }

    private function answerProbes(): void
    {
        $this->client->onTrackedPublish = function (string $reference, array $request): void
        {
            if (array_keys($request) === ['transaction'] && end($this->client->publications)['Topic'] === self::GET) {
                $this->answer('get', $request['transaction'], self::OK);
                return;
            }
            Fiber::suspend($request['transaction']);
        };
    }

    private function command(string $operation, string $state): array
    {
        return $operation === 'get'
            ? $this->device->RequestGet(['state' => ''], 1000)
            : $this->device->RequestSet(['state' => $state], 1000);
    }

    private function start(Closure $operation): array
    {
        $fiber = new Fiber($operation);
        $transaction = $fiber->start();
        $this->assertTrue($fiber->isSuspended());
        $this->assertSame(PHP_INT_SIZE === 4 ? 'string' : 'int', get_debug_type($transaction));
        return [$fiber, $transaction];
    }

    private function finish(Fiber $fiber): mixed
    {
        $fiber->resume();
        $this->assertTrue($fiber->isTerminated());
        return $fiber->getReturn();
    }

    private function answer(string $operation, int|string $transaction, array $result): void
    {
        $this->receive($this->device, 'home/Desk/response/' . $operation, ['transaction' => $transaction] + $result);
    }

    private function receive(object $receiver, string $topic, array $payload): void
    {
        $receiver->ReceiveData(json_encode([
            'Topic'   => $topic,
            'Payload' => bin2hex(json_encode($payload, JSON_THROW_ON_ERROR)),
            'Retain'  => false
        ], JSON_THROW_ON_ERROR));
    }

    private function send(object $instance, string $topic, int $timeout = 1000): array|bool
    {
        return (new ReflectionMethod($instance, 'SendData'))->invoke($instance, $topic, [], $timeout);
    }

    private function pending(object $instance): array
    {
        return (new ReflectionMethod($instance, 'ReadTransactionData'))->invoke($instance);
    }

    private function topics(): array
    {
        return array_column($this->client->publications, 'Topic');
    }

    private function payload(int $index): array
    {
        return json_decode(hex2bin($this->client->publications[$index]['Payload']), true, flags: JSON_THROW_ON_ERROR);
    }
}
