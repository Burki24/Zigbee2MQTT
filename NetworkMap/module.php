<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/AttributeArrayHelper.php';
require_once dirname(__DIR__) . '/libs/InstanceConnectionHelper.php';
require_once dirname(__DIR__) . '/libs/MQTTHelper.php';
require_once dirname(__DIR__) . '/libs/RoutingTableRefresh.php';
require_once __DIR__ . '/NetworkMapValidation.php';
require_once __DIR__ . '/NetworkMapExport.php';
require_once __DIR__ . '/NetworkMapTransfer.php';

/**
 * Visualisiert und analysiert eine von Zigbee2MQTT gelieferte RAW-Netzwerkkarte.
 */
class Zigbee2MQTTNetworkMap extends IPSModuleStrict
{
    use \Zigbee2MQTT\AttributeArrayHelper;
    use \Zigbee2MQTT\InstanceConnectionHelper;
    use \Zigbee2MQTT\RoutingTableRefresh;
    use \Zigbee2MQTT\SendData;
    use \Zigbee2MQTT\NetworkMapValidation;
    use \Zigbee2MQTT\NetworkMapExport;
    use \Zigbee2MQTT\NetworkMapTransfer;

    private const ATTRIBUTE_TOPOLOGY = 'Topology';
    private const ATTRIBUTE_SCAN = 'Scan';
    private const TIMER_SCAN_STATUS = 'UpdateScanStatus';
    private const SCAN_TIMER_INTERVAL = 5000;

    /**
     * Registriert Eigenschaften, Attribute und den Statustimer.
     */
    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString(self::MQTT_BASE_TOPIC, '');
        $this->RegisterPropertyInteger('WeakLQIThreshold', 50);
        $this->RegisterPropertyString('DefaultLayout', 'concentric');
        $this->RegisterPropertyBoolean('ShowLabels', true);
        $this->RegisterAttributeArray(self::ATTRIBUTE_TOPOLOGY, []);
        $this->RegisterAttributeArray(self::ATTRIBUTE_SCAN, []);
        $this->RegisterAttributeInteger('ScanParentID', 0);
        $this->RegisterTransactionCounter();
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->RegisterScanStatusTimer();
        $this->RegisterRoutingTableRefresh();
        $this->RegisterNetworkMapCleanup();
    }

    /**
     * Aktiviert MQTT-Empfang und HTML-SDK-Kachel.
     */
    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->CleanupNetworkMapExports();

        $baseTopic = trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
        $this->SetSummary($baseTopic);
        $this->SetVisualizationType(INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN);
        $this->ObserveScanParent();
        $this->WithRoutingTableLock(function (): void
        {
            $this->ClearRoutingTableRefresh();
            $this->CheckScanSession($this->ReadAttributeArray(self::ATTRIBUTE_SCAN));
        });

        if ($baseTopic === '') {
            $this->SetStatus(IS_INACTIVE);
            $this->SetReceiveDataFilter('NOTHING_TO_RECEIVE');
            $this->SetScanStatusTimerInterval(0);
            return;
        }

        $this->SetStatus(IS_ACTIVE);
        $this->SetReceiveDataFilter('.*"Topic":"' . preg_quote($baseTopic, '/') . '/bridge/response/(networkmap|action)".*');
        $this->UpdateScanTimer();
    }

    public function Destroy(): void
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            $this->CleanupNetworkMapExports(true);
        }
        parent::Destroy();
    }

    /** Auch ein kurzer Ausfall zwischen zwei Statustakten beendet die bisherige Zuordnung. */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($SenderID === $this->InstanceID && \in_array($Message, [FM_CONNECT, FM_DISCONNECT], true)) {
            $this->SetBuffer('ScanSession', '');
            $this->ObserveScanParent();
        } elseif ($Message === IM_CHANGESTATUS && $SenderID === $this->ReadAttributeInteger('ScanParentID')
            && ($Data[0] ?? null) !== IS_ACTIVE) {
            $this->SetBuffer('ScanSession', '');
        }
    }

    /**
     * Baut die Konfigurationsoberfläche aus den gespeicherten Analysewerten auf.
     */
    public function GetConfigurationForm(): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(
            fn (): string => $this->GetConfigurationFormWithAvailableInstanceInterface(),
            '{}'
        );
    }

    /**
     * Liefert die interaktive HTML-SDK-Netzwerkkarte.
     */
    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        $cytoscape = file_get_contents(__DIR__ . '/assets/cytoscape.min.js');
        $viewController = file_get_contents(__DIR__ . '/assets/cytoscape-view-controller.js');
        $themePath = dirname(__DIR__) . '/libs/Visualization/tiles/theme_support.html';
        $themeSupport = is_file($themePath) ? file_get_contents($themePath) : '';
        if (!\is_string($html)) {
            return '';
        }
        if (!\is_string($cytoscape)) {
            $cytoscape = '';
        }
        if (!\is_string($viewController)) {
            $viewController = '';
        }
        if (!\is_string($themeSupport)) {
            $themeSupport = '';
        }

        $initialData = json_encode([
            'scan'      => [],
            'summary'   => [],
            'threshold' => $this->ReadPropertyInteger('WeakLQIThreshold'),
            'view'      => $this->BuildVisualizationViewSettings(),
            'nodes'     => [],
            'links'     => []
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        return str_replace(
            ['__THEME_SUPPORT__', '__CYTOSCAPE__', '__CYTOSCAPE_VIEW_CONTROLLER__', '__INITIAL_DATA__'],
            [
                $themeSupport,
                $cytoscape,
                $viewController,
                \is_string($initialData) ? $initialData : '{}'
            ],
            $html
        );
    }

    /**
     * Startet einen vollständig asynchronen RAW-Netzwerkscan.
     */
    public function StartNetworkScan(bool $IncludeRoutes): bool
    {
        return $this->WithRoutingTableLock(fn (): bool => $this->SendNetworkScan($IncludeRoutes)) === true;
    }

    /**
     * Setzt nur einen hängengebliebenen lokalen Scanstatus zurück.
     */
    public function ResetNetworkScanStatus(): bool
    {
        return $this->WithRoutingTableLock(function (): bool
        {
            $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
            $scan['running'] = false;
            $scan['error'] = '';
            unset($scan['publication'], $scan['broker_reason']);
            $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
            $this->SetScanStatusTimerInterval(0);
            $this->UpdateVisibleData();
            return true;
        }) === true;
    }

    /**
     * Verarbeitet Formular- und Timeraktionen.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'StartQuickScan':
                $this->StartNetworkScan(false);
                break;
            case 'RequestFullScan':
                $this->UpdateFormField('FullScanWarning', 'visible', true);
                break;
            case 'ConfirmFullScan':
                $this->UpdateFormField('FullScanWarning', 'visible', false);
                $this->StartNetworkScan(true);
                break;
            case 'ResetScanStatus':
                $this->ResetNetworkScanStatus();
                break;
            case 'SelectNetworkMapNode':
                $this->WithRoutingTableLock(fn () => $this->UpdateSelectedNodeConnections(\is_string($Value) ? $Value : ''));
                break;
            case 'SelectNetworkMapLink':
            case 'SelectNetworkMapNodeLink':
                $this->WithRoutingTableLock(fn () => $this->UpdateSelectedLinkRoutes(\is_string($Value) ? $Value : '', $Ident === 'SelectNetworkMapNodeLink'));
                break;
            case 'RefreshNetworkMapLinkRoutes':
                $this->WithRoutingTableLock(fn () => $this->RefreshNetworkMapLinkRoutes(\is_string($Value) ? $Value : ''));
                break;
            case 'CheckRoutingTableRefresh':
                $this->CheckRoutingTableRefresh();
                break;
            case self::EXPORT_CLEANUP:
                $this->CleanupNetworkMapExports();
                break;
            case 'CreateExportFiles':
                if (!$this->HasTopology()) {
                    $this->ShowMessage('No network analysis available yet', 'Start a network analysis before creating exports.');
                    break;
                }
                $directory = $this->CreateNetworkMapExportFiles();
                if ($directory === '') {
                    $this->ShowMessage('Network map export failed', 'The export files could not be written.');
                    break;
                }
                $this->ShowMessage(
                    'Network map exports created',
                    $this->Translate('The export files were stored in:') . ' ' . $directory
                );
                break;
            case 'UpdateScanStatus':
                $this->WithRoutingTableLock(fn () => $this->UpdateNetworkScanStatus());
                break;
            case 'RefreshVisualization':
                $this->UpdateVisibleData();
                break;
            default:
                throw new InvalidArgumentException('Invalid ident: ' . $Ident);
        }
    }

    /**
     * Nimmt RAW-Netzwerkkartenantworten asynchron entgegen.
     */
    public function ReceiveData(string $JSONString): string
    {
        return \Zigbee2MQTT\ModuleUpdateGuard::Execute(
            fn (): string => $this->ReceiveDataWithAvailableInstanceInterface($JSONString),
            ''
        );
    }

    protected function RoutingTableRefreshStateChanged(bool $running): void
    {
        $enabled = !$running && !$this->IsScanRunning();
        $this->UpdateFormField('LinkRouteRefreshStatus', 'visible', $running);
        $this->UpdateFormField('RefreshSelectedNodeLinkRoutes', 'enabled', $enabled);
        $this->UpdateFormField('RefreshSelectedLinkRoutes', 'enabled', $enabled);
        $this->UpdateFormField('StartQuickScan', 'enabled', $enabled);
        $this->UpdateFormField('RequestFullScan', 'enabled', $enabled);
    }

    protected function RoutingTableRefreshCompleted(string $context, array $routes): void
    {
        $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
        $target = $this->GetLinkRoutingTarget($topology, $context);
        if ($target === null) {
            return;
        }
        $index = $target['index'];
        $topology['links'][$index]['routes'] = array_values(array_filter(
            $routes,
            static fn (array $route): bool => (int) $route['nextHopAddress'] === $target['next_hop']
        ));
        $topology['links'][$index]['routes_refreshed_at'] = time();
        $this->WriteAttributeArray(self::ATTRIBUTE_TOPOLOGY, $topology);
        $this->UpdateVisibleData();

        $selectedNode = $this->GetBuffer('SelectedNetworkMapNode');
        if ($selectedNode !== '') {
            $links = $this->BuildFormData($selectedNode)['links'];
            $this->UpdateFormField('SelectedNodeLinks', 'values', json_encode($links));
        }
        $this->UpdateSelectedLinkRoutes($this->GetBuffer('SelectedLinkRoutes'));
        $this->UpdateSelectedLinkRoutes($this->GetBuffer('SelectedNodeLinkRoutes'), forSelectedNode: true);
    }

    protected function RoutingTableRefreshFailed(string $message): void
    {
        $this->ShowMessage('Route refresh failed', $message);
    }

    private function ObserveScanParent(): void
    {
        $previous = $this->ReadAttributeInteger('ScanParentID');
        $current = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($previous > 0 && $previous !== $current) {
            $this->UnregisterMessage($previous, IM_CHANGESTATUS);
        }
        if ($current > 0) {
            $this->RegisterMessage($current, IM_CHANGESTATUS);
        }
        $this->WriteAttributeInteger('ScanParentID', $current);
    }

    private function SendNetworkScan(bool $IncludeRoutes): bool
    {
        if ($this->IsScanRunning()) {
            $this->ShowMessage('Network scan already running', 'Wait for the current scan to finish or reset its status.');
            return false;
        }
        if ($this->HasRoutingTableRefresh()) {
            $this->ShowMessage('Route refresh in progress', 'Wait for the routing table refresh to finish.');
            return false;
        }

        // Der Scan-Lock serialisiert die Vergabe auch nach Reset und Neustart.
        try {
            $transaction = $this->FindAvailableTransactionId([], true);
        } catch (\RuntimeException $error) {
            $this->ShowMessage('Network scan failed', $error->getMessage());
            return false;
        }
        $scan = [
            'running'     => true,
            'routes'      => $IncludeRoutes,
            'started_at'  => time(),
            'finished_at' => 0,
            'transaction' => $transaction,
            'base_topic'  => trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/'),
            'error'       => ''
        ];
        // Nur ein lokal gestarteter Scan der laufenden Sitzung darf die letzte Topologie ersetzen.
        $this->SetBuffer('ScanSession', json_encode([$transaction, $this->TransactionScope()], JSON_THROW_ON_ERROR));
        $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
        $this->SetScanStatusTimerInterval(self::SCAN_TIMER_INTERVAL);
        $this->UpdateVisibleData();

        $sent = $this->SendAsyncMqttRequest('/bridge/request/networkmap', [
            'type'        => 'raw',
            'routes'      => $IncludeRoutes,
            'transaction' => $transaction
        ]);
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        if (($scan['transaction'] ?? null) !== $transaction || !($scan['running'] ?? false)) {
            return $sent !== false;
        }
        if ($sent === false) {
            $scan['running'] = false;
            $scan['error'] = 'Request could not be sent';
            $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
            $this->SetScanStatusTimerInterval(0);
            $this->UpdateVisibleData();
            return false;
        }
        if (\is_array($sent)) {
            $scan['publication'] = $sent;
            $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
        }

        return true;
    }

    private function CheckScanSession(array $scan): bool
    {
        if (!($scan['running'] ?? false)) {
            return false;
        }
        $expected = [$scan['transaction'] ?? null, $this->TransactionScope()];
        if (($scan['base_topic'] ?? null) !== $this->MQTTBaseTopic()
            || json_decode($this->GetBuffer('ScanSession'), true) !== $expected) {
            $this->FinishScanWithError($this->Translate('MQTT session changed during network scan.'));
            return false;
        }
        return true;
    }

    private function UpdateNetworkScanStatus(): void
    {
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        if (!$this->CheckScanSession($scan)) {
            return;
        }
        $publication = $scan['publication'] ?? null;
        if (\is_array($publication)) {
            $sameNetwork = ($publication[0] ?? 0) === $this->GetMqtt5GatewayID()
                && ($scan['base_topic'] ?? '') === trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
            $reason = $sameNetwork ? $this->ReadMqttPublishReason($publication) : null;
            if ($reason !== null && ($reason >= 0x80 || $reason === 0x10)) {
                $message = $reason === 0x10
                    ? 'The MQTT broker found no matching subscribers for the scan request (0x%02X).'
                    : 'The MQTT broker rejected the scan request (0x%02X).';
                $this->FinishScanWithError(sprintf($this->Translate($message), $reason));
                return;
            }
            if (!$sameNetwork || $reason !== null) {
                unset($scan['publication']);
                $scan['broker_reason'] = $reason;
                $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
            }
        }

        // Der Statustakt ändert weder die gespeicherte Topologie noch die Listen im Formular.
        $status = $this->BuildScanStatus($scan, []);
        $this->UpdateFormField('ScanStatus', 'caption', $status);
        $this->PublishVisualization(['statusOnly' => true, 'scan' => ['running' => true, 'status' => $status]]);
    }

    /**
     * Baut das Netzwerkkartenformular nach Aktivierung des Reload-Schutzes auf.
     */
    private function GetConfigurationFormWithAvailableInstanceInterface(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if (!\is_array($form)) {
            return '{}';
        }

        $this->PopulateConfigurationForm($form);
        $json = json_encode($form);
        return \is_string($json) ? $json : '{}';
    }

    /**
     * Verarbeitet Netzwerkkartenantworten nach Aktivierung des Reload-Schutzes.
     */
    private function ReceiveDataWithAvailableInstanceInterface(string $JSONString): string
    {
        $buffer = json_decode($JSONString, true);
        if (!\is_array($buffer) || !\is_string($buffer['Topic'] ?? null) || !\is_string($buffer['Payload'] ?? null)) {
            return '';
        }

        $baseTopic = trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
        $topic = $buffer['Topic'];
        $isRoutingTableResponse = $topic === $baseTopic . self::ROUTING_TABLE_RESPONSE_TOPIC;
        if (!$isRoutingTableResponse && ($topic !== $baseTopic . '/bridge/response/networkmap' || !empty($buffer['Retain']))) {
            return '';
        }

        // Beim Gesamtscan müssen sich JSON-Listen von Objekten mit numerischen Schlüsseln unterscheiden lassen.
        $payload = json_decode(self::DecodePayload($buffer['Payload']), $isRoutingTableResponse);
        if ($isRoutingTableResponse && \is_array($payload)) {
            $this->ReceiveRoutingTableResponse($payload);
        } elseif (!$isRoutingTableResponse && $payload instanceof \stdClass) {
            $this->WithRoutingTableLock(fn () => $this->HandleNetworkScanResponse($payload, $baseTopic));
        }
        return '';
    }

    private function HandleNetworkScanResponse(\stdClass $payload, string $baseTopic): void
    {
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        $transaction = $payload->transaction ?? null;
        if (!$this->CheckScanSession($scan)
            || !(\is_int($transaction) || (\is_string($transaction) && ctype_digit($transaction)))
            || (string) $transaction !== (string) ($scan['transaction'] ?? '')
            || $baseTopic !== trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/')
        ) {
            return;
        }

        if (($payload->status ?? '') !== 'ok') {
            $this->FinishScanWithError(\is_string($payload->error ?? null) && $payload->error !== '' ? $payload->error : 'Network scan failed');
            return;
        }

        $data = $payload->data ?? null;
        $links = [];
        $error = self::ValidateScanData($data, $scan['routes'], $links);
        if ($error !== null) {
            $this->FinishScanWithError($this->Translate($error));
            return;
        }
        $topology = ['nodes' => $data->value->nodes, 'links' => $links];
        $duplicates = \count($data->value->links) - \count($links);
        if ($duplicates > 0) {
            $topology['duplicate_links'] = $duplicates;
        }
        if (!$this->CheckScanSession($scan)) {
            return;
        }
        $topology['captured_at'] = time();
        $topology['routes_included'] = $data->routes;
        $topology['base_topic'] = $baseTopic;
        // Nicht darstellbare Zahlen in Zusatzfeldern dürfen den Attributwert nicht durch [] ersetzen.
        if (json_encode($topology) === false) {
            $this->FinishScanWithError($this->Translate('The network map cannot be stored as JSON.'));
            return;
        }
        $this->WriteAttributeArray(self::ATTRIBUTE_TOPOLOGY, $topology);

        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        $scan['running'] = false;
        $scan['routes'] = $topology['routes_included'];
        $scan['finished_at'] = time();
        $scan['error'] = '';
        unset($scan['publication'], $scan['broker_reason']);
        $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
        $this->SetScanStatusTimerInterval(0);
        $this->UpdateSelectedNodeConnections('');
        $this->UpdateSelectedLinkRoutes('');
        $this->UpdateVisibleData();
    }

    /**
     * Ergänzt die statische Form um Tabellen- und Statuswerte.
     */
    private function PopulateConfigurationForm(array &$form): void
    {
        $data = $this->BuildFormData();
        $refreshingRoutes = $this->HasRoutingTableRefresh();
        $this->SetFormField($form, 'ScanStatus', 'caption', $data['status']);
        $this->SetFormField($form, 'StartQuickScan', 'enabled', !$data['running'] && !$refreshingRoutes);
        $this->SetFormField($form, 'RequestFullScan', 'enabled', !$data['running'] && !$refreshingRoutes);
        $this->SetFormField($form, 'ResetScanStatus', 'visible', $data['running']);
        $this->SetFormField($form, 'LinkRouteRefreshStatus', 'visible', $refreshingRoutes);
        foreach (['NodeList' => 'nodes', 'LinkList' => 'links', 'RouteList' => 'routes', 'FailureList' => 'failures'] as $field => $key) {
            $this->SetFormField($form, $field, 'values', $data[$key]);
            $this->SetFormField($form, $field, 'rowCount', min(12, max(3, \count($data[$key]) + 1)));
        }
    }

    /**
     * Aktualisiert eine geöffnete Form und die HTML-Kachel.
     */
    private function UpdateVisibleData(): void
    {
        [$data, $visualization] = $this->WithCachedAttributes(
            [self::ATTRIBUTE_SCAN, self::ATTRIBUTE_TOPOLOGY],
            fn (): array => [$this->BuildFormData(), $this->BuildVisualizationData()]
        );
        $this->UpdateFormField('ScanStatus', 'caption', $data['status']);
        $this->UpdateFormField('ResetScanStatus', 'visible', $data['running']);
        $this->RoutingTableRefreshStateChanged($this->HasRoutingTableRefresh());
        foreach (['NodeList' => 'nodes', 'LinkList' => 'links', 'RouteList' => 'routes', 'FailureList' => 'failures'] as $field => $key) {
            $this->UpdateFormField($field, 'values', json_encode($data[$key]));
            $this->UpdateFormField($field, 'rowCount', min(12, max(3, \count($data[$key]) + 1)));
        }
        $this->PublishVisualization($visualization);
    }

    private function PublishVisualization(array $data): void
    {
        $visualizationData = json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        if (\is_string($visualizationData)) {
            $this->UpdateVisualizationValue($visualizationData);
        }
    }

    /**
     * Zeigt die gespeicherten Verbindungen des ausgewaehlten Geraets.
     */
    private function UpdateSelectedNodeConnections(string $ieee): void
    {
        $data = $ieee === '' ? [] : $this->BuildFormData($ieee);
        $names = array_column($data['nodes'] ?? [], 'name', 'ieee');
        $name = $names[$ieee] ?? null;
        $links = $data['links'] ?? [];
        $hasLinks = $name !== null && $links !== [];

        $this->SetBuffer('SelectedNetworkMapNode', $name !== null ? $ieee : '');
        $this->UpdateSelectedLinkRoutes('', forSelectedNode: true);
        // Symcon retains the selected row position when replacing list values.
        $this->UpdateFormField('SelectedNodeLinks', 'values', '[]');

        if ($name !== null) {
            $caption = $hasLinks ? 'Connections for %s' : 'No connections for %s in the last scan.';
            $this->UpdateFormField('SelectedNodeLinksHeading', 'caption', \sprintf($this->Translate($caption), $name));
        }
        if ($hasLinks) {
            $this->UpdateFormField('SelectedNodeLinks', 'values', json_encode($links));
            $this->UpdateFormField('SelectedNodeLinks', 'rowCount', min(8, max(3, \count($links) + 1)));
        }
        $this->UpdateFormField('SelectedNodeLinksHeading', 'visible', $name !== null);
        $this->UpdateFormField('SelectedNodeLinks', 'visible', $hasLinks);
        $instanceID = $name !== null ? $this->FindSelectedNetworkDevice($ieee) : 0;
        $this->UpdateFormField('OpenSelectedNetworkDevice', 'objectID', $instanceID);
        $this->UpdateFormField('OpenSelectedNetworkDevice', 'visible', $instanceID !== 0);
        $this->UpdateSelectedNodeObservedRoute($instanceID);
    }

    private function UpdateSelectedNodeObservedRoute(int $instanceID): void
    {
        $available = $instanceID !== 0 && \function_exists('Z2M_GetObservedRouteView');
        $view = $available ? Z2M_GetObservedRouteView($instanceID) : [];
        $this->UpdateFormField('SelectedNodeObservedRoute', 'caption', $view['path'] ?? $this->Translate('No path observed yet.'));
        $this->UpdateFormField('SelectedNodeObservedRouteTime', 'caption', $view['time'] ?? '');
        $this->UpdateFormField('SelectedNodeObservedRouteTime', 'visible', isset($view['time']));
        $this->UpdateFormField('SelectedNodeObservedRoutePanel', 'visible', $available);
    }

    /**
     * Sucht eine eindeutige Geraeteinstanz im selben MQTT-Netz.
     */
    private function FindSelectedNetworkDevice(string $ieee): int
    {
        $baseTopic = trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
        if ($baseTopic === '' || !IPS_InstanceExists($this->InstanceID) || (int) IPS_GetInstance($this->InstanceID)['ConnectionID'] === 0) {
            return 0;
        }

        $match = 0;
        foreach (IPS_GetInstanceListByModuleID(self::GUID_MODULE_DEVICE) as $instanceID) {
            if (strcasecmp(trim((string) @IPS_GetProperty($instanceID, 'IEEE')), $ieee) !== 0
                || @IPS_GetProperty($instanceID, self::MQTT_BASE_TOPIC) !== $baseTopic
                || !$this->IsInstanceConnectedToSameSplitter($instanceID)
            ) {
                continue;
            }
            if ($match !== 0) {
                return 0;
            }
            $match = $instanceID;
        }

        return $match;
    }

    /**
     * Zeigt die gespeicherten Routen der ausgewaehlten Verbindung.
     */
    private function UpdateSelectedLinkRoutes(string $linkKey, bool $forSelectedNode = false): void
    {
        $routesField = $forSelectedNode ? 'SelectedNodeLinkRoutes' : 'SelectedLinkRoutes';
        $headingField = $routesField . 'Heading';
        $data = $linkKey === '' ? [] : $this->BuildFormData(selectedLinkKey: $linkKey);
        $link = $data['links'][0] ?? null;
        $routes = $data['routes'] ?? [];
        $this->SetBuffer($routesField, $link !== null ? $linkKey : '');
        $canRefresh = $link !== null && $this->GetLinkRoutingTarget($this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY), $linkKey) !== null;
        $this->UpdateFormField('Refresh' . $routesField, 'visible', $canRefresh);
        $this->UpdateFormField('Refresh' . $routesField, 'enabled', !$this->HasRoutingTableRefresh() && !$this->IsScanRunning());

        if ($link !== null) {
            $caption = $routes === [] ? 'No routes for %s → %s in the last scan.' : 'Routes for %s → %s';
            $refreshedAt = $data['routes_refreshed_at'];
            if ($refreshedAt !== 0) {
                $caption = $routes === [] ? 'No routes for %s → %s (updated %s).' : 'Routes for %s → %s (updated %s)';
            }
            $this->UpdateFormField($headingField, 'caption', \sprintf($this->Translate($caption), $link['source'], $link['target'], self::FormatTimestamp($refreshedAt)));
        }
        if ($routes !== []) {
            $this->UpdateFormField($routesField, 'values', json_encode($routes));
            $this->UpdateFormField($routesField, 'rowCount', min(8, max(3, \count($routes) + 1)));
        }
        $this->UpdateFormField($headingField, 'visible', $link !== null);
        $this->UpdateFormField($routesField, 'visible', $routes !== []);
    }

    private function RefreshNetworkMapLinkRoutes(string $linkKey): void
    {
        if ($this->HasRoutingTableRefresh()) {
            return;
        }
        if ($this->IsScanRunning()) {
            $this->ShowMessage('Network scan already running', 'Wait for the current scan to finish or reset its status.');
            return;
        }
        $target = $this->GetLinkRoutingTarget($this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY), $linkKey);
        if ($target === null) {
            $this->RoutingTableRefreshFailed('Select a connection with a known router and network addresses.');
            return;
        }
        $this->StartRoutingTableRefresh($target['router'], $linkKey);
    }

    private function GetLinkRoutingTarget(array $topology, string $linkKey): ?array
    {
        $parts = json_decode($linkKey, true);
        $baseTopic = trim($this->ReadPropertyString(self::MQTT_BASE_TOPIC), '/');
        if (!\is_array($parts) || !\is_int($parts[1] ?? null) || $baseTopic === ''
            || ($topology['base_topic'] ?? $baseTopic) !== $baseTopic) {
            return null;
        }
        $index = $parts[1];
        $link = $topology['links'][$index] ?? null;
        if (!\is_array($link)) {
            return null;
        }
        $source = (string) ($link['source']['ieeeAddr'] ?? $link['sourceIeeeAddr'] ?? '');
        $target = (string) ($link['target']['ieeeAddr'] ?? $link['targetIeeeAddr'] ?? '');
        if ($source === '' || $source === $target || $linkKey !== self::BuildLinkKey($topology, $index, $source, $target)) {
            return null;
        }
        $nodes = array_column($topology['nodes'] ?? [], null, 'ieeeAddr');
        $routerNode = $nodes[$target] ?? [];
        $routerNode['networkAddress'] ??= $link['target']['networkAddress'] ?? null;
        $router = self::RoutingTableTarget($routerNode);
        $nextHop = self::RoutingNetworkAddress($link['source']['networkAddress'] ?? $link['sourceNwkAddr'] ?? $nodes[$source]['networkAddress'] ?? null);
        if ($router === null || $nextHop === null || $nextHop === $router['address']) {
            return null;
        }
        return ['index' => $index, 'router' => $router, 'next_hop' => $nextHop];
    }

    private static function BuildLinkKey(array $topology, int $index, string $source, string $target): string
    {
        return json_encode([$topology['captured_at'] ?? 0, $index, $source, $target]);
    }

    /**
     * Erstellt normalisierte Formularwerte und filtert Verbindungen bei Bedarf.
     */
    private function BuildFormData(string $selectedIeee = '', string $selectedLinkKey = ''): array
    {
        $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        $names = [];
        $nodes = [];
        $failures = [];
        foreach ($topology['nodes'] ?? [] as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $ieee = (string) ($node['ieeeAddr'] ?? '');
            $name = (string) ($node['friendlyName'] ?? $ieee);
            $names[$ieee] = $name;
            $definition = \is_array($node['definition'] ?? null) ? $node['definition'] : [];
            $failed = \is_array($node['failed'] ?? null) ? $node['failed'] : [];
            $nodes[] = [
                'name'         => $name,
                'type'         => (string) ($node['type'] ?? ''),
                'model'        => (string) ($definition['model'] ?? $node['modelID'] ?? ''),
                'ieee'         => $ieee,
                'network'      => self::FormatNetworkAddress($node['networkAddress'] ?? ''),
                'last_seen'    => self::FormatTimestamp($node['lastSeen'] ?? 0),
                'scan_status'  => $failed === [] ? $this->Translate('OK') : implode(', ', $failed)
            ];
            foreach ($failed as $failure) {
                $failures[] = ['device' => $name, 'operation' => (string) $failure];
            }
        }

        $links = [];
        $routes = [];
        $routesRefreshedAt = 0;
        foreach ($topology['links'] ?? [] as $index => $link) {
            if (!\is_array($link)) {
                continue;
            }
            $sourceIeee = (string) ($link['source']['ieeeAddr'] ?? $link['sourceIeeeAddr'] ?? '');
            $targetIeee = (string) ($link['target']['ieeeAddr'] ?? $link['targetIeeeAddr'] ?? '');
            if ($selectedIeee !== '' && $selectedIeee !== $sourceIeee && $selectedIeee !== $targetIeee) {
                continue;
            }
            $linkKey = self::BuildLinkKey($topology, $index, $sourceIeee, $targetIeee);
            if ($selectedLinkKey !== '' && $selectedLinkKey !== $linkKey) {
                continue;
            }
            if ($selectedLinkKey !== '') {
                $routesRefreshedAt = (int) ($link['routes_refreshed_at'] ?? 0);
            }
            $lqi = (int) ($link['lqi'] ?? $link['linkquality'] ?? 0);
            $linkRoutes = \is_array($link['routes'] ?? null) ? $link['routes'] : [];
            $links[] = [
                'source'       => $names[$sourceIeee] ?? $sourceIeee,
                'target'       => $names[$targetIeee] ?? $targetIeee,
                'lqi'          => $lqi,
                'relationship' => $this->FormatRelationship($link['relationship'] ?? ''),
                'depth'        => (int) ($link['depth'] ?? 0),
                'routes'       => \count($linkRoutes),
                'link_key'     => $linkKey
            ];
            foreach ($linkRoutes as $route) {
                if (!\is_array($route)) {
                    continue;
                }
                $routes[] = [
                    'router'      => $names[$targetIeee] ?? $targetIeee,
                    'destination' => self::FormatNetworkAddress($route['destinationAddress'] ?? ''),
                    'next_hop'    => self::FormatNetworkAddress($route['nextHopAddress'] ?? ''),
                    'status'      => $this->FormatRouteStatus($route['status'] ?? '')
                ];
            }
        }

        return [
            'running'             => (bool) ($scan['running'] ?? false),
            'status'              => $this->BuildScanStatus($scan, $topology),
            'nodes'               => $nodes,
            'links'               => $links,
            'routes'              => $routes,
            'failures'            => $failures,
            'routes_refreshed_at' => $routesRefreshedAt
        ];
    }

    /**
     * Erstellt das kompakte Datenmodell für die HTML-SDK-Kachel.
     */
    private function BuildVisualizationData(): array
    {
        $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        $nodes = [];
        $nodeIDs = [];
        foreach ($topology['nodes'] ?? [] as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $id = (string) ($node['ieeeAddr'] ?? '');
            if ($id === '' || isset($nodeIDs[$id])) {
                continue;
            }
            $nodeIDs[$id] = true;
            $definition = \is_array($node['definition'] ?? null) ? $node['definition'] : [];
            $nodes[] = [
                'data' => [
                    'id'       => $id,
                    'label'    => (string) ($node['friendlyName'] ?? $node['ieeeAddr'] ?? ''),
                    'type'     => (string) ($node['type'] ?? ''),
                    'model'    => (string) ($definition['model'] ?? $node['modelID'] ?? ''),
                    'failed'   => \is_array($node['failed'] ?? null) ? implode(', ', $node['failed']) : ''
                ]
            ];
        }
        $links = [];
        $omittedLinks = 0;
        $index = 0;
        foreach ($topology['links'] ?? [] as $link) {
            if (!\is_array($link)) {
                continue;
            }
            $source = (string) ($link['source']['ieeeAddr'] ?? $link['sourceIeeeAddr'] ?? '');
            $target = (string) ($link['target']['ieeeAddr'] ?? $link['targetIeeeAddr'] ?? '');
            if ($source === '' || $target === '' || !isset($nodeIDs[$source], $nodeIDs[$target])) {
                $omittedLinks++;
                continue;
            }
            $links[] = [
                'data' => [
                    'id'     => 'L' . $index++,
                    'source' => $source,
                    'target' => $target,
                    'lqi'    => (int) ($link['lqi'] ?? $link['linkquality'] ?? 0),
                    'routes' => \is_array($link['routes'] ?? null) ? \count($link['routes']) : 0
                ]
            ];
        }

        $summary = $this->BuildSummary($topology);
        $summary['omitted_links'] = $omittedLinks;

        return [
            'scan'      => [
                'running'    => (bool) ($scan['running'] ?? false),
                'routes'     => (bool) ($scan['routes'] ?? false),
                'started_at' => (int) ($scan['started_at'] ?? 0),
                'status'     => $this->BuildScanStatus($scan, $topology)
            ],
            'summary'   => $summary,
            'threshold' => $this->ReadPropertyInteger('WeakLQIThreshold'),
            'view'      => $this->BuildVisualizationViewSettings(),
            'nodes'     => $nodes,
            'links'     => $links
        ];
    }

    /**
     * Liefert ausschließlich dauerhaft konfigurierbare Vorgaben für die Kachel.
     */
    private function BuildVisualizationViewSettings(): array
    {
        $layout = $this->ReadPropertyString('DefaultLayout');
        if (!\in_array($layout, ['concentric', 'breadthfirst', 'circle', 'grid', 'cose'], true)) {
            $layout = 'concentric';
        }

        return [
            'layout' => $layout,
            'labels' => $this->ReadPropertyBoolean('ShowLabels')
        ];
    }

    /**
     * Erstellt Zähler für Kachel und Statuszeile.
     */
    private function BuildSummary(array $topology): array
    {
        $summary = ['devices' => 0, 'coordinators' => 0, 'routers' => 0, 'end_devices' => 0, 'links' => 0, 'routes' => 0, 'failures' => 0];
        foreach ($topology['nodes'] ?? [] as $node) {
            if (!\is_array($node)) {
                continue;
            }
            $summary['devices']++;
            $type = (string) ($node['type'] ?? '');
            if ($type === 'Coordinator') {
                $summary['coordinators']++;
            } elseif ($type === 'Router') {
                $summary['routers']++;
            } else {
                $summary['end_devices']++;
            }
            $summary['failures'] += \is_array($node['failed'] ?? null) ? \count($node['failed']) : 0;
        }
        foreach ($topology['links'] ?? [] as $link) {
            if (!\is_array($link)) {
                continue;
            }
            $summary['links']++;
            $summary['routes'] += \is_array($link['routes'] ?? null) ? \count($link['routes']) : 0;
        }
        return $summary;
    }

    /**
     * Formatiert den sichtbaren Scanstatus.
     */
    private function BuildScanStatus(array $scan, array $topology): string
    {
        if ((bool) ($scan['running'] ?? false)) {
            $seconds = max(0, time() - (int) ($scan['started_at'] ?? time()));
            $status = \sprintf(
                $this->Translate('Network scan running for %s (%s)'),
                self::FormatDuration($seconds),
                (bool) ($scan['routes'] ?? false) ? $this->Translate('with routes') : $this->Translate('without routes')
            );
            if (isset($scan['broker_reason'])) {
                $status .= ' ' . sprintf($this->Translate('MQTT broker accepted the request (0x%02X). Waiting for Zigbee2MQTT.'), $scan['broker_reason']);
            }
            return $status;
        }
        if ((string) ($scan['error'] ?? '') !== '') {
            return $this->Translate('Last network scan failed') . ': ' . (string) $scan['error'];
        }
        if (($topology['captured_at'] ?? 0) > 0) {
            $summary = $this->BuildSummary($topology);
            $status = \sprintf(
                $this->Translate('Last analysis: %s | %d devices | %d links | %d routes | %d scan errors'),
                self::FormatTimestamp($topology['captured_at']),
                $summary['devices'],
                $summary['links'],
                $summary['routes'],
                $summary['failures']
            );
            if (($topology['duplicate_links'] ?? 0) > 0) {
                $status .= ' | ' . \sprintf(
                    $this->Translate('Duplicate links skipped (%d). The map may be incomplete.'),
                    $topology['duplicate_links']
                );
            }
            return $status;
        }
        return $this->Translate('No network analysis available yet');
    }

    /**
     * Beendet einen Scan mit lesbarer Fehlermeldung.
     */
    private function FinishScanWithError(string $error): void
    {
        $scan = $this->ReadAttributeArray(self::ATTRIBUTE_SCAN);
        $scan['running'] = false;
        $scan['finished_at'] = time();
        $scan['error'] = $error;
        unset($scan['publication'], $scan['broker_reason']);
        $this->WriteAttributeArray(self::ATTRIBUTE_SCAN, $scan);
        $this->SetScanStatusTimerInterval(0);
        $this->UpdateVisibleData();
        $this->ShowMessage('Network scan failed', $error);
    }

    /**
     * Zeigt eine Meldung in der geöffneten Konfiguration.
     */
    private function ShowMessage(string $title, string $message): void
    {
        $this->UpdateFormField('MessageTitle', 'caption', $this->Translate($title));
        $this->UpdateFormField('MessageText', 'caption', $this->Translate($message));
        $this->UpdateFormField('MessagePopup', 'visible', true);
    }

    /**
     * Aktiviert den Statustimer nur während eines laufenden Scans.
     */
    private function UpdateScanTimer(): void
    {
        $this->SetScanStatusTimerInterval($this->IsScanRunning() ? self::SCAN_TIMER_INTERVAL : 0);
    }

    /**
     * Prüft den persistierten Scanstatus.
     */
    private function IsScanRunning(): bool
    {
        return (bool) ($this->ReadAttributeArray(self::ATTRIBUTE_SCAN)['running'] ?? false);
    }

    /**
     * Prüft, ob bereits eine verwertbare Topologie gespeichert ist.
     */
    private function HasTopology(): bool
    {
        $topology = $this->ReadAttributeArray(self::ATTRIBUTE_TOPOLOGY);
        return ($topology['nodes'] ?? []) !== [] || ($topology['links'] ?? []) !== [];
    }

    /**
     * Registriert den Statustimer tolerant gegenüber laufenden Modulupdates.
     */
    private function RegisterScanStatusTimer(): void
    {
        try {
            $this->RegisterTimer(self::TIMER_SCAN_STATUS, 0, '@IPS_RequestAction($_IPS["TARGET"], "UpdateScanStatus", true);');
        } catch (\Throwable) {
            // Timer operations can be temporarily unavailable while the module is being updated.
        }
    }

    /**
     * Aktualisiert den Statustimer tolerant gegenüber laufenden Modulupdates.
     */
    private function SetScanStatusTimerInterval(int $milliseconds): void
    {
        try {
            $this->SetTimerInterval(self::TIMER_SCAN_STATUS, $milliseconds);
        } catch (\Throwable) {
            // Timer operations can be temporarily unavailable while the module is being updated.
        }
    }

    /**
     * Setzt ein Feld rekursiv in einer Konfigurationsform.
     */
    private function SetFormField(array &$node, string $name, string $property, mixed $value): bool
    {
        if (($node['name'] ?? '') === $name) {
            $node[$property] = $value;
            return true;
        }
        foreach (['elements', 'actions', 'items', 'popup'] as $key) {
            if (!\is_array($node[$key] ?? null)) {
                continue;
            }
            if ($key === 'popup') {
                if ($this->SetFormField($node[$key], $name, $property, $value)) {
                    return true;
                }
                continue;
            }
            foreach ($node[$key] as &$child) {
                if (\is_array($child) && $this->SetFormField($child, $name, $property, $value)) {
                    return true;
                }
            }
            unset($child);
        }
        return false;
    }

    /**
     * Formatiert einen Zeitstempel in Sekunden oder Millisekunden für die Anzeige.
     */
    private static function FormatTimestamp(mixed $timestamp): string
    {
        if (!is_numeric($timestamp)) {
            return '';
        }
        if ($timestamp > 1000000000000) {
            $timestamp /= 1000;
        }
        return $timestamp >= 1 && $timestamp <= PHP_INT_MAX ? date('d.m.Y H:i:s', (int) $timestamp) : '';
    }

    /**
     * Formatiert eine Dauer als Stunden, Minuten und Sekunden.
     */
    private static function FormatDuration(int $seconds): string
    {
        return \sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /**
     * Übersetzt den numerischen Zigbee-Beziehungstyp für die Darstellung.
     */
    private function FormatRelationship(mixed $relationship): string
    {
        $value = match ((int) $relationship) {
            0       => 'Parent',
            1       => 'Child',
            2       => 'Sibling',
            3       => 'Previous child',
            default => (string) $relationship
        };
        return $this->Translate($value);
    }

    /**
     * Maskiert einen Textwert für den sicheren Einsatz im Graphviz-DOT-Export.
     */
    private static function EscapeGraphValue(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', ' ', ' '], $value);
    }

}
