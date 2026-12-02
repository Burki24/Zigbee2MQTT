<?php

declare(strict_types=1);

class DiscoveryMqtt5Client extends IPSModule
{
    public array $publications = [];
    public bool $failPublish = false;
    public array $confirmations = [];
    public array $brokerCapabilities = [];
    public array $zigbeeBridgeTopics = [];
    public ?Closure $onTrackedPublish = null;
    public ?Closure $onConfirmationRead = null;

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

    public function PublishTracked(string $Topic, string $Payload, int $QoS, bool $Retain, string $Properties): string
    {
        $reference = 'publish-' . $this->Publish($Topic, $Payload, $QoS, $Retain, $Properties);
        if ($this->onTrackedPublish !== null) {
            ($this->onTrackedPublish)($reference, json_decode($Payload, true, 512, JSON_THROW_ON_ERROR));
        }
        return $reference;
    }

    public function GetBrokerCapabilities(): array
    {
        return $this->brokerCapabilities;
    }

    public function GetZigbeeBridgeTopics(): array
    {
        return $this->zigbeeBridgeTopics;
    }

    public function GetPublishConfirmation(string $Reference): array
    {
        if ($this->onConfirmationRead !== null) {
            $callback = $this->onConfirmationRead;
            $this->onConfirmationRead = null;
            $callback();
        }
        return $this->confirmations[$Reference] ?? [];
    }
}
