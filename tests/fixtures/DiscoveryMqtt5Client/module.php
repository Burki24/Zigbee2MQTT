<?php

declare(strict_types=1);

class DiscoveryMqtt5Client extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
    }
}
