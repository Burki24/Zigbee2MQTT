<?php

declare(strict_types=1);

class DiscoveryMqtt5Socket extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 1883);
        $this->RegisterPropertyBoolean('UseTLS', false);
        $this->RegisterPropertyBoolean('VerifyPeer', true);
        $this->RegisterPropertyBoolean('VerifyHost', true);
        $this->RegisterPropertyString('CAFile', '');
        $this->RegisterPropertyString('CertificateFile', '');
        $this->RegisterPropertyString('KeyFile', '');
        $this->RegisterPropertyString('KeyPassword', '');
    }
}
