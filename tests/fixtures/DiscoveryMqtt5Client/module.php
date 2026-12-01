<?php

declare(strict_types=1);

class DiscoveryMqtt5Client extends IPSModule
{
    public array $publications = [];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
    }

    public function ForwardData($JSONString)
    {
        $this->publications[] = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        return '';
    }
}
