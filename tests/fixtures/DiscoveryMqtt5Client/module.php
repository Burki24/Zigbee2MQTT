<?php

declare(strict_types=1);

class DiscoveryMqtt5Client extends IPSModule
{
    public array $publications = [];
    public bool $failPublish = false;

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

    public function Publish(string $Topic, string $Payload, int $QoS, bool $Retain, string $Properties): int
    {
        if ($this->failPublish) {
            throw new \RuntimeException('MQTT transport unavailable');
        }
        $this->publications[] = [
            'Topic'            => $Topic,
            'Payload'          => bin2hex($Payload),
            'QualityOfService' => $QoS,
            'Retain'           => $Retain,
            'Properties'       => json_decode($Properties, true, 512, JSON_THROW_ON_ERROR)
        ];
        return $QoS === 0 ? 0 : count($this->publications);
    }
}
