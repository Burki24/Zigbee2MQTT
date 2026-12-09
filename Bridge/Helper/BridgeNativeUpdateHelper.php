<?php

declare(strict_types=1);

/** @property array $NativeMaintenanceOffer
 *  @property array $NativeMaintenanceJob
 *  @property string $NativeMaintenanceStatus
 */
trait BridgeNativeUpdateHelper
{
    private const ATTRIBUTE_NATIVE_MAINTENANCE_KEY = 'NativeMaintenanceKey';
    private const BUFFER_MAINTENANCE_SETUP = 'MaintenanceSetup';
    private const BUFFER_MAINTENANCE_DOWNLOAD = 'MaintenanceSetupDownload';
    private const MAINTENANCE_DOWNLOAD_LIFETIME = 300;
    private const ATTRIBUTE_NATIVE_SERVICE_UPDATE_STATUS = 'NativeServiceUpdateStatus';
    private const NATIVE_UPDATE_TOPIC = '/bridge/symcon-native-update';
    private const MAINTENANCE_SETUP_MODES = ['native' => 'status', 'compose' => 'status-compose'];
    private const NATIVE_UPDATE_SUFFIX = ['update' => '', 'dev' => '-dev', 'restore' => '-restore', 'service' => '-service'];
    private const STABLE_VERSION_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D';
    private const DEV_VERSION_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}-dev$/D';
    private const DEV_COMMIT_PATTERN = '/^[a-f0-9]{40}$/D';
    private const STABLE_RESTORE_PATTERN = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}@[a-f0-9]{32}$/D';

    public function UICheckNativeStableUpdate(string $Key): string
    {
        return $this->UICheckNativeUpdate($Key, 'update');
    }

    public function UIGetNativeStableUpdateItems(): array
    {
        return $this->UIGetNativeUpdateItems('update');
    }

    public function UIConfirmNativeStableUpdate(string $Key, string $OfferID): string
    {
        return $this->UIConfirmNativeUpdate($Key, $OfferID, 'update');
    }

    public function UIConfirmNativeServiceUpdate(string $Key, string $OfferID): void
    {
        $error = $this->UIConfirmNativeUpdate($Key, $OfferID, 'service');
        if ($error !== '') {
            $this->SetNativeServiceUpdateStatus($error, 0xA1281C);
        }
    }

    public function UICheckNativeHostStatus(string $Key, bool $Remember = false): string
    {
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        $gateway = $this->GetBridgeMqttGatewayID();
        $mode = $this->ReadMaintenanceMode();
        $response = $this->CheckNativeHost($key, $base, self::MAINTENANCE_SETUP_MODES[$mode]);
        $color = 0xA1281C;
        if (is_string($response)) {
            $caption = $response;
        } else {
            if ($Remember && trim($Key) !== '' && $gateway > 0
                && $gateway === $this->GetBridgeMqttGatewayID()
                && $base === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)) {
                $this->SaveMaintenanceConnection($key, $base, $gateway, $mode);
                $this->RefreshNativeMaintenanceKeyFields();
            }
            [$message, $color] = match ($response['installed'] === '' ? '' : $response['status']) {
                'running' => ['Zigbee2MQTT %s on %s (%s) is running.', 0x187839],
                'stopped' => ['Zigbee2MQTT %s on %s (%s) is stopped.', 0x875600],
                default   => ['', $color]
            };
            $caption = $message !== ''
                ? sprintf($this->Translate($message), $response['installed'], IPS_GetName($this->InstanceID), $base)
                : $this->Translate('The maintenance listener reached the host, but its Zigbee2MQTT installation needs attention.');
            if (($this->NativeMaintenanceJob['deadline'] ?? 0) < time()) {
                $this->SetNativeMaintenanceStatus($caption);
            }
        }

        $this->TryUpdateFormField('NativeHostStatusResult', 'color', $color);
        $this->TryUpdateFormField('NativeHostStatusResult', 'caption', $caption);
        $this->TryUpdateFormField('NativeHostStatusResult', 'visible', true);
        return $caption;
    }

    public function UIGetMaintenanceSetupInstallItems(string $Mode): array
    {
        $gateway = $this->GetBridgeMqttGatewayID();
        return [
            ['type' => 'Label', 'caption' => sprintf(
                $this->Translate('Bridge: %s · MQTT connection: %s · Base topic: %s'),
                IPS_GetName($this->InstanceID),
                $gateway > 0 ? IPS_GetName($gateway) : '–',
                $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            )],
            ['type' => 'Label', 'caption' => $this->Translate($Mode === 'compose'
                ? 'Run the installer as a user who can manage the Docker Compose installation.'
                : 'The installer asks for administrator permission. For a Proxmox Debian LXC, run it inside the Zigbee2MQTT container. The standard Community Scripts installation asks you to confirm a one-time service account change.')],
            [
                'type'    => 'ValidationTextBox',
                'name'    => 'MaintenanceSetupHttpsAddress',
                'caption' => $this->Translate('Symcon HTTPS address reachable from the Zigbee2MQTT host'),
                'width'   => '100%'
            ],
            [
                'type'    => 'Button',
                'caption' => $this->Translate('Generate one-time HTTPS command'),
                'onClick' => 'echo Z2M_UIShowMaintenanceSetupCommand($id, $MaintenanceSetupMode, "https", $MaintenanceSetupHttpsAddress);'
            ],
            [
                'type'    => 'Button',
                'caption' => $this->Translate('Generate paste block for setup without HTTPS'),
                'onClick' => 'echo Z2M_UIShowMaintenanceSetupCommand($id, $MaintenanceSetupMode, "paste");'
            ],
            ['type' => 'Label', 'name' => 'MaintenanceSetupCommandHelp', 'caption' => '', 'visible' => false],
            [
                'type'     => 'ScriptEditor',
                'name'     => 'MaintenanceSetupCommand',
                'caption'  => $this->Translate('Select and copy the entire command'),
                'value'    => '',
                'rowCount' => 5,
                'visible'  => false
            ],
            [
                'type'     => 'Button',
                'caption'  => $this->Translate('Download installer'),
                'download' => 'symcon-z2m-setup.sh',
                'onClick'  => 'echo Z2M_UIDownloadMaintenanceSetup($id, $MaintenanceSetupMode);'
            ]
        ];
    }

    public function UIValidateMaintenanceSetup(string $Mode): string
    {
        if (!isset(self::MAINTENANCE_SETUP_MODES[$Mode])) {
            return $this->Translate('Select a Zigbee2MQTT installation type.');
        }
        return $this->GetBridgeMqttGatewayID() > 0 && $this->IsMaintenanceBaseTopic($this->ReadPropertyString(self::MQTT_BASE_TOPIC))
            ? '' : $this->Translate('Configure the MQTT connection and base topic of this Bridge first.');
    }

    public function UIGetMaintenanceSetupNextPage(string $Mode, bool $Installed): string
    {
        return $Installed && $this->GetMaintenanceSetupKey($Mode) !== '' ? 'maintenancePair' : 'maintenanceInstall';
    }

    public function UIDownloadMaintenanceSetup(string $Mode): string
    {
        $error = $this->UIValidateMaintenanceSetup($Mode);
        if ($error !== '') {
            return $error;
        }
        $installer = $this->PrepareMaintenanceSetupInstaller($Mode);
        return is_array($installer) ? 'data:text/plain;base64,' . base64_encode($installer['script']) : $installer;
    }

    public function UIShowMaintenanceSetupCommand(string $Mode, string $Transfer, string $HttpsAddress = ''): string
    {
        $error = $this->UIValidateMaintenanceSetup($Mode);
        if ($error !== '') {
            return $error;
        }
        $address = rtrim(trim($HttpsAddress), '/');
        if ($Transfer === 'https') {
            if (!preg_match('~^https://(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?$~iD', $address)
                || parse_url($address) === false || parse_url($address, PHP_URL_PORT) === 0) {
                return $this->Translate('Enter the HTTPS address of Symcon, for example https://symcon.example:3777.');
            }
            if (!$this->RegisterHook($this->MaintenanceSetupHookName())) {
                return $this->Translate('The one-time download could not be registered. Use the paste block.');
            }
        } elseif ($Transfer !== 'paste') {
            return $this->Translate('Select a way to transfer the installer.');
        }

        $installer = $this->PrepareMaintenanceSetupInstaller($Mode, $Transfer === 'https');
        if (!is_array($installer)) {
            return $installer;
        }
        if ($Transfer === 'https') {
            $url = $address . '/hook/' . $this->MaintenanceSetupHookName();
            $receive = "curl --disable --fail --silent --show-error --proto '=https' --connect-timeout 10 --max-time 60 --request POST"
                . " --header 'X-Symcon-Z2M-Setup: " . $installer['token'] . "' --output \"\$installer\" '" . $url . "' || exit 1";
            $help = 'Paste the command into the Zigbee2MQTT host console. The download works once and expires after five minutes.';
        } else {
            $compressed = gzencode($installer['script']);
            if ($compressed === false) {
                return $this->Translate('The paste block could not be generated. Download the installer as a file.');
            }
            $payload = chunk_split(base64_encode($compressed), 76, "\n");
            $receive = "base64 -d <<'SYMCON_Z2M_INSTALLER' | gzip -dc > \"\$installer\" || exit 1\n" . $payload . 'SYMCON_Z2M_INSTALLER';
            $help = 'On the Zigbee2MQTT host, first run bash --noprofile --norc +o history and then paste the entire block. It contains the pairing key.';
        }
        $template = <<<'SHELL'
            (
                umask 077
                set -o pipefail
                installer=$(mktemp /tmp/symcon-z2m-setup.XXXXXXXX) || exit 1
                trap 'rm -f -- "$installer"' EXIT
            __RECEIVE__
                printf '%s  %s\n' '__CHECKSUM__' "$installer" | sha256sum -c - || exit 1
                bash "$installer"
            )
            SHELL;
        $command = strtr($template, ['__RECEIVE__' => $receive, '__CHECKSUM__' => hash('sha256', $installer['script'])]);
        $this->TryUpdateFormField('MaintenanceSetupCommandHelp', 'caption', $this->Translate($help));
        $this->TryUpdateFormField('MaintenanceSetupCommandHelp', 'visible', true);
        $this->TryUpdateFormField('MaintenanceSetupCommand', 'value', $command);
        $this->TryUpdateFormField('MaintenanceSetupCommand', 'visible', true);
        return '';
    }

    public function UIConnectMaintenanceSetup(string $Mode): string
    {
        $error = $this->UIValidateMaintenanceSetup($Mode);
        if ($error !== '') {
            return $error;
        }
        if (($this->NativeMaintenanceJob['deadline'] ?? 0) >= time()) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        $gateway = $this->GetBridgeMqttGatewayID();
        $key = $this->GetMaintenanceSetupKey($Mode);
        if ($key === '') {
            return $this->Translate('Go back, download the installer for this Bridge and run it on the Zigbee2MQTT host.');
        }
        $response = $this->CheckNativeHost($key, $base, self::MAINTENANCE_SETUP_MODES[$Mode]);
        if (is_string($response)) {
            return $this->Translate('No verified response. Check whether the maintenance service is running. For a first setup, run the installer downloaded from this Bridge.');
        }
        if (!in_array($response['status'], ['running', 'stopped'], true) || $response['installed'] === '') {
            return $this->Translate('The maintenance service responded, but Zigbee2MQTT was not identified. Start Zigbee2MQTT and check the selected installation.');
        }
        if (!$this->lock(self::BUFFER_MAINTENANCE_SETUP)) {
            return $this->Translate('Open the maintenance setup assistant again to verify the connection.');
        }
        try {
            if ($key !== $this->GetMaintenanceSetupKey($Mode) || $base !== $this->ReadPropertyString(self::MQTT_BASE_TOPIC) || $gateway !== $this->GetBridgeMqttGatewayID()) {
                return $this->Translate('The MQTT connection changed. Open the setup assistant again.');
            }
            $this->SaveMaintenanceConnection($key, $base, $gateway, $Mode);
            $setup = $this->ReadMaintenanceSetup();
            unset($setup[$Mode]);
            $this->SetBuffer(self::BUFFER_MAINTENANCE_SETUP, json_encode($setup, JSON_THROW_ON_ERROR));
            $this->SetBuffer(self::BUFFER_MAINTENANCE_DOWNLOAD, '');
        } finally {
            $this->unlock(self::BUFFER_MAINTENANCE_SETUP);
        }
        $this->SetNativeMaintenanceStatus(sprintf($this->Translate('Maintenance service connected. Zigbee2MQTT %s was identified.'), $response['installed']));
        return '';
    }

    public function UIGetMaintenanceSetupResult(): array
    {
        if ($this->ReadNativeMaintenanceKey() === '') {
            return [['type' => 'Label', 'caption' => $this->Translate('Open the maintenance setup assistant again to verify the connection.')]];
        }
        return [
            ['type' => 'Label', 'caption' => $this->BuildNativeMaintenanceStatus(), 'bold' => true, 'color' => 0x187839],
            ['type' => 'Label', 'caption' => $this->Translate($this->ReadMaintenanceMode() === 'compose'
                ? 'Available for Docker Compose: host status and Zigbee2MQTT data backup. Manage container images in Docker Compose.'
                : 'Available for native Linux: host status, Stable and Dev updates, restoration of an existing Stable backup and maintenance service updates.')]
        ];
    }

    public function UIForgetNativeHostKey(): void
    {
        if (!$this->lock(self::BUFFER_MAINTENANCE_SETUP)) {
            return;
        }
        try {
            $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY, []);
            $this->SetBuffer(self::BUFFER_MAINTENANCE_SETUP, '');
            $this->SetBuffer(self::BUFFER_MAINTENANCE_DOWNLOAD, '');
        } finally {
            $this->unlock(self::BUFFER_MAINTENANCE_SETUP);
        }
        $this->NativeMaintenanceOffer = [];
        $this->RefreshNativeMaintenanceKeyFields();
        $this->TryUpdateFormField('NativeHostStatusResult', 'visible', false);
    }

    public function UICheckNativeUpdate(string $Key, string $Operation): string
    {
        if ($this->ReadMaintenanceMode() === 'compose') {
            return $this->Translate('Manage container images in Docker Compose.');
        }
        if (!isset(self::NATIVE_UPDATE_SUFFIX[$Operation])) {
            return $this->Translate('Check the Zigbee2MQTT version again.');
        }
        $this->NativeMaintenanceOffer = [];
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (($this->NativeMaintenanceJob['deadline'] ?? 0) >= time()) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        $gateway = $this->GetBridgeMqttGatewayID();
        $response = $this->CheckNativeHost($key, $base, 'check' . self::NATIVE_UPDATE_SUFFIX[$Operation]);
        if (is_string($response)) {
            return $response;
        }
        if ($base !== $this->ReadPropertyString(self::MQTT_BASE_TOPIC) || $gateway !== $this->GetBridgeMqttGatewayID()) {
            return $this->NativeUpdateRetryCaption($Operation);
        }
        if ($Operation === 'update' && $response['status'] === 'current' && preg_match(self::STABLE_VERSION_PATTERN, $response['installed'])) {
            return sprintf($this->Translate('Zigbee2MQTT %s is already up to date.'), $response['installed']);
        }
        if ($Operation === 'dev' && $response['status'] === 'current'
            && ($caption = $this->NativeDevCurrentCaption($response['installed'], $response['target'])) !== '') {
            return $caption;
        }
        if ($Operation === 'service' && $response['status'] === 'current') {
            return $this->Translate('The maintenance service is already up to date.');
        }
        if ($response['status'] === 'busy') {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        if ($Operation === 'dev' && $response['status'] === 'not-running') {
            return $this->Translate('Start Zigbee2MQTT before checking for a Dev update.');
        }
        if ($response['status'] === 'wrong-channel') {
            return $this->Translate(match ($Operation) {
                'dev'     => preg_match(self::DEV_VERSION_PATTERN, $response['installed'])
                    ? 'Update the Linux host maintenance service before updating the installed Dev version.'
                    : 'The maintenance listener could not prepare the Dev update.',
                'restore' => 'Zigbee2MQTT is already on the Stable channel.',
                default   => 'Restore Stable before checking for a stable update.'
            });
        }
        if ($Operation === 'restore' && $response['status'] === 'no-restore') {
            return $this->Translate('The Linux host has no saved Stable installation to restore.');
        }
        if ($response['status'] !== 'available' || !$this->IsNativeUpdateOffer($Operation, $response['installed'], $response['target'])) {
            return $this->Translate(match ($Operation) {
                'update'  => 'The maintenance listener could not determine a stable update.',
                'service' => 'The maintenance service could not check for its own update.',
                default   => 'The maintenance listener could not prepare the channel change.'
            });
        }
        $this->NativeMaintenanceOffer = [
            'id'        => $response['id'],
            'gateway'   => $gateway,
            'keyHash'   => hash('sha256', $key),
            'base'      => $base,
            'operation' => $Operation,
            'installed' => $response['installed'],
            'target'    => $response['target'],
            'deadline'  => time() + 300
        ];
        return '';
    }

    public function UIGetNativeUpdateItems(string $Operation): array
    {
        $offer = $this->NativeMaintenanceOffer ?? [];
        if (($offer['deadline'] ?? 0) < time() || $offer['operation'] !== $Operation) {
            return [['type' => 'Label', 'caption' => $this->NativeUpdateRetryCaption($Operation)]];
        }
        $caption = match ($Operation) {
            'dev'     => sprintf($this->Translate(preg_match(self::DEV_VERSION_PATTERN, $offer['installed'])
                ? 'Update Zigbee2MQTT %s to Dev commit %s? If startup fails, the host restores the previous local Dev build and its data.'
                : 'Switch from Zigbee2MQTT Stable %s to Dev commit %s? The host saves the Stable installation and its data before restarting Zigbee2MQTT.'), $offer['installed'], $offer['target']),
            'restore' => sprintf($this->Translate('Restore Zigbee2MQTT Stable %s and its saved data? Changes such as paired devices, groups and settings made during Dev will no longer be in the active data.'), explode('@', $offer['target'], 2)[0]),
            'service' => sprintf($this->Translate('Install maintenance service commit %s? The current service remains available for rollback.'), $offer['target']),
            default   => sprintf($this->Translate('Update Zigbee2MQTT from %s to %s? The host backs up the data and restarts the service.'), $offer['installed'], $offer['target'])
        };
        return [
            [
                'type'    => 'Label',
                'caption' => sprintf($this->Translate('Host for this bridge: %s (%s).'), IPS_GetName($this->InstanceID), $offer['base']) . ' ' . $caption
            ],
            [
                'type'    => 'ValidationTextBox',
                'name'    => match ($Operation) {
                    'dev'     => 'NativeDevOfferID',
                    'restore' => 'NativeRestoreOfferID',
                    'service' => 'NativeServiceOfferID',
                    default   => 'NativeStableOfferID'
                },
                'visible' => false,
                'value'   => $offer['id']
            ]
        ];
    }

    public function UIConfirmNativeUpdate(string $Key, string $OfferID, string $Operation): string
    {
        if ($this->ReadMaintenanceMode() === 'compose') {
            return $this->Translate('Manage container images in Docker Compose.');
        }
        $key = $this->ResolveNativeMaintenanceKey($Key);
        $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
        if (!$this->lock('NativeStableUpdate')) {
            return $this->Translate('A Zigbee2MQTT update is already pending.');
        }
        try {
            $offer = $this->NativeMaintenanceOffer ?? [];
            if (($offer['deadline'] ?? 0) < time() || $offer['id'] !== $OfferID || $offer['base'] !== $base || $offer['operation'] !== $Operation
                || $offer['gateway'] !== $this->GetBridgeMqttGatewayID()
                || !$this->IsNativeUpdateKey($key) || !hash_equals($offer['keyHash'], hash('sha256', $key))) {
                return $this->NativeUpdateRetryCaption($Operation);
            }
            if (($this->NativeMaintenanceJob['deadline'] ?? 0) >= time()) {
                return $this->Translate('A Zigbee2MQTT update is already pending.');
            }
            $action = 'apply' . self::NATIVE_UPDATE_SUFFIX[$Operation];
            $request = $this->BuildNativeUpdateRequest($key, $base, $action, $offer['target']);
            $this->NativeMaintenanceOffer = [];
            $replyKey = hash_hmac('sha256', implode("\n", ['reply', $base, $action, $request['id']]), $key);
            $this->NativeMaintenanceJob = [
                'id'       => $request['id'],
                'replyKey' => $replyKey,
                'base'     => $base,
                'gateway'  => $offer['gateway'],
                'target'   => $offer['target'],
                'previous' => $offer['installed'],
                'action'   => $action,
                'deadline' => time() + 1800
            ];
        } finally {
            $this->unlock('NativeStableUpdate');
        }

        if ($Operation === 'service') {
            $this->SetNativeServiceUpdateStatus($this->Translate('Maintenance service update requested.'), 0x875600);
            if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 0) !== true) {
                $this->NativeMaintenanceJob = [];
                $this->SetNativeServiceUpdateStatus($this->Translate('The maintenance service update request could not be sent.'), 0xA1281C);
            }
            return '';
        }

        $this->SetNativeMaintenanceStatus($this->Translate($Operation === 'update'
            ? 'Update requested. Waiting for the Linux host.'
            : 'Channel change requested. Waiting for the Linux host.'));
        if ($this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, 0) !== true) {
            $this->NativeMaintenanceJob = [];
            $this->SetNativeMaintenanceStatus($this->Translate($Operation === 'update'
                ? 'The native update request could not be sent.'
                : 'The channel change request could not be sent.'));
        }
        return $this->BuildNativeMaintenanceStatus();
    }

    protected function ProcessHookData(): void
    {
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        $token = $_SERVER['HTTP_X_SYMCON_Z2M_SETUP'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
            || ($_SERVER['SCRIPT_NAME'] ?? '') !== '/hook/' . $this->MaintenanceSetupHookName()
            || !is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            http_response_code(404);
            return;
        }
        $script = $this->ConsumeMaintenanceSetupDownload($token);
        if ($script === null) {
            http_response_code(404);
            return;
        }
        header('Content-Disposition: attachment; filename="symcon-z2m-setup.sh"');
        header('X-Content-Type-Options: nosniff');
        echo $script;
    }

    private function PrepareMaintenanceSetupInstaller(string $mode, bool $oneTimeDownload = false): array|string
    {
        if (!$this->lock(self::BUFFER_MAINTENANCE_SETUP)) {
            return $this->Translate('Open the maintenance setup assistant again to verify the connection.');
        }
        try {
            $base = $this->ReadPropertyString(self::MQTT_BASE_TOPIC);
            $gateway = $this->GetBridgeMqttGatewayID();
            if ($gateway <= 0 || !$this->IsMaintenanceBaseTopic($base)) {
                return $this->Translate('Configure the MQTT connection and base topic of this Bridge first.');
            }
            $key = $this->GetMaintenanceSetupKey($mode);
            if ($key === '') {
                $key = bin2hex(random_bytes(32));
                $setup = $this->ReadMaintenanceSetup();
                $setup[$mode] = ['base' => $base, 'gateway' => $gateway, 'key' => $key];
                $this->SetBuffer(self::BUFFER_MAINTENANCE_SETUP, json_encode($setup, JSON_THROW_ON_ERROR));
            }
            $language = str_starts_with(IPS_GetSystemLanguage(), 'de') ? 'de' : 'en';
            $script = $this->BuildMaintenanceSetupScript($mode, $base, $key, $language);
            if ($script === null) {
                return $this->Translate('The maintenance installer is incomplete.');
            }
            $token = '';
            if ($oneTimeDownload) {
                $token = bin2hex(random_bytes(32));
                $this->SetBuffer(self::BUFFER_MAINTENANCE_DOWNLOAD, json_encode([
                    'tokenHash' => hash('sha256', $token),
                    'expires'   => time() + self::MAINTENANCE_DOWNLOAD_LIFETIME,
                    'mode'      => $mode,
                    'base'      => $base,
                    'gateway'   => $gateway,
                    'language'  => $language,
                    'digest'    => hash('sha256', $script)
                ], JSON_THROW_ON_ERROR));
            }
            return ['script' => $script, 'token' => $token];
        } finally {
            $this->unlock(self::BUFFER_MAINTENANCE_SETUP);
        }
    }

    private function BuildMaintenanceSetupScript(string $mode, string $base, string $key, string $language): ?string
    {
        $directory = dirname(__DIR__) . '/HostMaintenance/';
        $files = [];
        foreach (['setup.py', 'install.sh', 'worker.py', 'service_update.py', 'native-update.cjs', 'package.json', 'package-lock.json'] as $name) {
            $content = file_get_contents($directory . $name);
            if ($content === false) {
                return null;
            }
            $files[$name] = base64_encode(str_replace("\r\n", "\n", $content));
        }
        $template = file_get_contents($directory . 'setup.sh');
        if ($template === false) {
            return null;
        }
        $files['setup-key'] = base64_encode($key . "\n");
        return strtr(str_replace("\r\n", "\n", $template), [
            '__SETUP_MODE__'     => $mode,
            '__SETUP_TOPIC__'    => base64_encode($base),
            '__SETUP_LANGUAGE__' => $language,
            '__SETUP_PAYLOAD__'  => base64_encode(json_encode($files, JSON_THROW_ON_ERROR))
        ]);
    }

    private function MaintenanceSetupHookName(): string
    {
        return 'symcon-z2m-setup-' . $this->InstanceID;
    }

    private function ConsumeMaintenanceSetupDownload(string $token): ?string
    {
        if (!$this->lock(self::BUFFER_MAINTENANCE_SETUP)) {
            return null;
        }
        try {
            $grant = json_decode($this->GetBuffer(self::BUFFER_MAINTENANCE_DOWNLOAD), true);
            if (!is_array($grant) || ($grant['expires'] ?? 0) <= time()
                || !hash_equals($grant['tokenHash'], hash('sha256', $token))
                || $grant['base'] !== $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
                || $grant['gateway'] !== $this->GetBridgeMqttGatewayID()) {
                return null;
            }
            $key = $this->GetMaintenanceSetupKey($grant['mode']);
            if ($key === '') {
                return null;
            }
            $script = $this->BuildMaintenanceSetupScript($grant['mode'], $grant['base'], $key, $grant['language']);
            if ($script === null || !hash_equals($grant['digest'], hash('sha256', $script))) {
                return null;
            }
            $this->SetBuffer(self::BUFFER_MAINTENANCE_DOWNLOAD, '');
            return $script;
        } finally {
            $this->unlock(self::BUFFER_MAINTENANCE_SETUP);
        }
    }

    private function ReadNativeMaintenanceKey(): string
    {
        $saved = $this->ReadAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY);
        return ($saved['base'] ?? null) === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            && ($saved['gateway'] ?? null) === $this->GetBridgeMqttGatewayID()
            && is_string($saved['key'] ?? null) && $this->IsNativeUpdateKey($saved['key'])
            ? $saved['key']
            : '';
    }

    private function ReadMaintenanceMode(): string
    {
        $saved = $this->ReadAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY);
        return ($saved['mode'] ?? '') === 'compose' && $this->ReadNativeMaintenanceKey() !== '' ? 'compose' : 'native';
    }

    private function ReadMaintenanceSetup(): array
    {
        $setup = json_decode($this->GetBuffer(self::BUFFER_MAINTENANCE_SETUP), true);
        return \is_array($setup) ? $setup : [];
    }

    private function GetMaintenanceSetupKey(string $mode): string
    {
        if ($mode === $this->ReadMaintenanceMode() && ($saved = $this->ReadNativeMaintenanceKey()) !== '') {
            return $saved;
        }
        $setup = $this->ReadMaintenanceSetup()[$mode] ?? [];
        return ($setup['base'] ?? null) === $this->ReadPropertyString(self::MQTT_BASE_TOPIC)
            && ($setup['gateway'] ?? null) === $this->GetBridgeMqttGatewayID()
            && \is_string($setup['key'] ?? null) && $this->IsNativeUpdateKey($setup['key']) ? $setup['key'] : '';
    }

    private function SaveMaintenanceConnection(string $key, string $base, int $gateway, string $mode): void
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY, ['base' => $base, 'gateway' => $gateway, 'key' => $key, 'mode' => $mode]);
        $this->NativeMaintenanceOffer = [];
        $this->RefreshNativeMaintenanceKeyFields();
    }

    private function ResolveNativeMaintenanceKey(string $input): string
    {
        $input = trim($input);
        return $input !== '' ? $input : $this->ReadNativeMaintenanceKey();
    }

    private function RefreshNativeMaintenanceKeyFields(): void
    {
        $this->TryUpdateFormField('NativeMaintenanceKey', 'value', '');
        $this->TryUpdateFormField('NativeMaintenanceRememberKey', 'value', false);
        foreach ($this->BuildNativeMaintenanceKeyFormFields() as [$name, $field, $value]) {
            $this->TryUpdateFormField($name, $field, $value);
        }
    }

    private function BuildNativeMaintenanceKeyFormFields(): array
    {
        $hasSavedKey = $this->ReadNativeMaintenanceKey() !== '';
        $fields = [
            ['NativeMaintenanceSavedKeyHint', 'visible', $hasSavedKey],
            ['NativeMaintenanceForgetKey', 'visible', $this->ReadAttributeArray(self::ATTRIBUTE_NATIVE_MAINTENANCE_KEY) !== []],
            ['MaintenanceSetupMode', 'value', $this->ReadMaintenanceMode()],
            ['MaintenanceSetupInstalled', 'value', $hasSavedKey]
        ];
        foreach (['StableUpdate', 'Dev', 'Restore', 'ServiceUpdate'] as $wizard) {
            $fields[] = ['Native' . $wizard . 'Wizard', 'visible', $this->ReadMaintenanceMode() === 'native'];
        }
        foreach (['Stable', 'Dev', 'Restore', 'Service'] as $action) {
            $keyField = 'Native' . $action . 'Key';
            $fields[] = [$keyField, 'value', ''];
            $fields[] = [$keyField, 'visible', !$hasSavedKey];
            $fields[] = ['Native' . $action . 'SavedKeyHint', 'visible', $hasSavedKey];
        }
        return $fields;
    }

    private function CheckNativeHost(string $key, string $base, string $action): array|string
    {
        if (!$this->IsNativeUpdateKey($key) || !$this->IsMaintenanceBaseTopic($base)) {
            return $this->Translate('Enter the 64-character maintenance key from the Linux host.');
        }

        $request = $this->BuildNativeUpdateRequest($key, $base, $action);
        set_error_handler(static fn (): bool => true, E_USER_NOTICE);
        try {
            $response = $this->SendSensitiveData(self::NATIVE_UPDATE_TOPIC . '/request/' . $action, $request, $action === 'check-service' ? 18_000 : 9500);
        } finally {
            restore_error_handler();
        }
        if (!is_array($response) || !$this->IsSignedNativeUpdateResponse($response, $request['id'], $key, $base, $action)) {
            return $this->Translate($action === 'check-service'
                ? 'No verified update response from the maintenance service. Check the key and bootstrap the service once on the Linux host.'
                : 'No verified response from the maintenance listener. Check the key and whether the listener is running.');
        }
        return $response;
    }

    private function IsMaintenanceBaseTopic(string $base): bool
    {
        return preg_match('~^[^$\r\n/+#\x00][^\r\n/+#\x00]*(?:/[^\r\n/+#\x00]+)*$~D', $base) === 1;
    }

    private function IsNativeUpdateOffer(string $operation, string $installed, string $target): bool
    {
        if ($operation === 'restore') {
            return ($installed === '' || preg_match(self::DEV_VERSION_PATTERN, $installed)) && preg_match(self::STABLE_RESTORE_PATTERN, $target);
        }
        if ($operation === 'dev') {
            return (preg_match(self::STABLE_VERSION_PATTERN, $installed) || preg_match(self::DEV_VERSION_PATTERN, $installed))
                && preg_match(self::DEV_COMMIT_PATTERN, $target) === 1;
        }
        if ($operation === 'service') {
            return preg_match(self::STABLE_VERSION_PATTERN, $installed) && preg_match(self::DEV_COMMIT_PATTERN, $target);
        }
        return preg_match(self::STABLE_VERSION_PATTERN, $installed)
            && preg_match(self::STABLE_VERSION_PATTERN, $target)
            && version_compare($target, $installed, '>');
    }

    private function ReceiveNativeStableUpdate(array $response, string $receiveTopic, string $base): void
    {
        $prefix = $base . self::NATIVE_UPDATE_TOPIC . '/response/';
        $action = str_starts_with($receiveTopic, $prefix) ? substr($receiveTopic, strlen($prefix)) : '';
        if (in_array($action, self::MAINTENANCE_SETUP_MODES, true) || in_array($action, ['check', 'check-dev', 'check-restore', 'check-service'], true)) {
            $this->UpdateTransaction($response);
            return;
        }
        $job = $this->NativeMaintenanceJob ?? [];
        if (($job['deadline'] ?? 0) < time() || $receiveTopic !== $prefix . $job['action'] || $job['base'] !== $base
            || $job['gateway'] !== $this->GetBridgeMqttGatewayID()
            || !$this->IsSignedNativeUpdateResponse($response, $job['id'], $job['replyKey'], $base, $job['action'])
            || $response['target'] !== $job['target']) {
            return;
        }
        if ($job['action'] === 'apply-service') {
            $this->ApplyNativeServiceUpdateResponse($response);
            return;
        }
        $status = match ($response['status']) {
            'running'         => $this->Translate(match ($job['action']) {
                'apply'     => 'The Linux host is installing the stable update.',
                'apply-dev' => 'The Linux host is installing the confirmed Zigbee2MQTT Dev commit.',
                default     => 'The Linux host is changing the Zigbee2MQTT channel.'
            }),
            'updated'         => $this->NativeUpdateSuccessCaption($job, $response['installed']),
            'current'         => $job['action'] === 'apply-dev' ? $this->NativeDevCurrentCaption($response['installed'], $response['target']) : '',
            'rolled-back'     => $this->Translate($job['action'] === 'apply-dev' && preg_match(self::DEV_VERSION_PATTERN, $job['previous'] ?? '')
                ? 'The Dev update failed. The host restored the previous local Dev build and its data.'
                : 'The update failed. The host restored the previous version and data.'),
            'rollback-failed' => $this->Translate('The update and rollback failed. Check the maintenance worker journal on the Linux host.'),
            'busy'            => $this->Translate('A Zigbee2MQTT update is already pending.'),
            'failed'          => $this->Translate('The host could not apply the update. Check the maintenance worker journal on the Linux host.'),
            default           => ''
        };
        if ($status !== '') {
            if ($response['status'] !== 'running') {
                $this->NativeMaintenanceJob = [];
            }
            $this->SetNativeMaintenanceStatus($status);
        }
    }

    private function NativeUpdateRetryCaption(string $operation): string
    {
        return $this->Translate(match ($operation) {
            'update'  => 'Check for a stable update again.',
            'service' => 'Check for a maintenance service update again.',
            default   => 'Check the Zigbee2MQTT version again.'
        });
    }

    private function ApplyNativeServiceUpdateResponse(array $response): void
    {
        [$message, $color] = match ($response['status']) {
            'running'         => ['The Linux host is preparing the maintenance service update.', 0x875600],
            'updated'         => ['Maintenance service update successful. Commit %s is running and connected to the MQTT broker.', 0x187839],
            'current'         => ['The maintenance service is already up to date.', 0x187839],
            'rolled-back'     => ['The new maintenance service could not start. The previous service is running again.', 0x875600],
            'rollback-failed' => ['Maintenance service update and rollback failed. Check the worker journal on the Linux host.', 0xA1281C],
            'busy'            => ['Another host maintenance operation is already running.', 0x875600],
            'failed'          => ['The maintenance service update failed. Check the worker journal on the Linux host.', 0xA1281C],
            default           => ['', 0]
        };
        if ($message === '') {
            return;
        }
        if ($response['status'] !== 'running') {
            $this->NativeMaintenanceJob = [];
        }
        $this->SetNativeServiceUpdateStatus(sprintf($this->Translate($message), $response['target']), $color);
    }

    private function SetNativeServiceUpdateStatus(string $caption, int $color): void
    {
        $this->WriteAttributeArray(self::ATTRIBUTE_NATIVE_SERVICE_UPDATE_STATUS, ['caption' => $caption, 'color' => $color]);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'color', $color);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'caption', $caption);
        $this->TryUpdateFormField('NativeServiceUpdateStatus', 'visible', true);
    }

    private function NativeDevCurrentCaption(string $version, string $commit): string
    {
        return preg_match(self::DEV_VERSION_PATTERN, $version) && preg_match(self::DEV_COMMIT_PATTERN, $commit)
            ? sprintf($this->Translate('Zigbee2MQTT %s is already on the latest Dev commit %s.'), $version, $commit)
            : '';
    }

    private function NativeUpdateSuccessCaption(array $job, string $installed): string
    {
        return match ($job['action']) {
            'apply-dev'     => preg_match(self::DEV_VERSION_PATTERN, $installed)
                ? sprintf($this->Translate('Zigbee2MQTT Dev %s was started. Commit %s.'), $installed, $job['target']) : '',
            'apply-restore' => $installed === explode('@', $job['target'], 2)[0]
                ? sprintf($this->Translate('Zigbee2MQTT Stable %s and its saved data were restored.'), $installed) : '',
            default         => $installed === $job['target']
                ? sprintf($this->Translate('Zigbee2MQTT %s was installed and started.'), $installed) : ''
        };
    }

    private function BuildNativeUpdateRequest(string $key, string $base, string $action, string $target = ''): array
    {
        $id = bin2hex(random_bytes(16));
        $expires = time() + 60;
        return [
            'id'        => $id,
            'expires'   => $expires,
            'target'    => $target,
            'signature' => hash_hmac('sha256', implode("\n", ['request', $base, $action, $id, $expires, $target]), $key)
        ];
    }

    private function IsSignedNativeUpdateResponse(array $response, string $id, string $key, string $base, string $action): bool
    {
        if (($response['id'] ?? '') !== $id || !is_string($response['signature'] ?? null)
            || !is_string($response['status'] ?? null) || !preg_match('/^[a-z-]+$/D', $response['status'])) {
            return false;
        }
        if (!is_string($response['installed'] ?? null) || !is_string($response['target'] ?? null)
            || ($response['installed'] !== '' && !preg_match(self::STABLE_VERSION_PATTERN, $response['installed']) && !preg_match(self::DEV_VERSION_PATTERN, $response['installed']))
            || !preg_match('/^[a-f0-9.@]{0,50}$/D', $response['target'])) {
            return false;
        }
        $fields = ['response', $base, $action, $id, $response['status'], $response['installed'], $response['target']];
        return hash_equals(hash_hmac('sha256', implode("\n", $fields), $key), $response['signature']);
    }

    private function IsNativeUpdateKey(string $key): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $key) === 1;
    }

    private function SetNativeMaintenanceStatus(string $status): void
    {
        $this->NativeMaintenanceStatus = $status;
        $this->TryUpdateFormField('NativeMaintenanceStatus', 'caption', $status);
    }

    private function BuildNativeMaintenanceStatus(): string
    {
        $deadline = $this->NativeMaintenanceJob['deadline'] ?? 0;
        if ($deadline !== 0 && $deadline < time()) {
            return $this->Translate('The update result is unavailable. Check the version and status on the Linux host.');
        }
        return $this->NativeMaintenanceStatus ?: $this->Translate('Check the Linux host before starting native maintenance.');
    }
}
