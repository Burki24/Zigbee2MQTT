<?php

declare(strict_types=1);

/** Modulpaare der beiden ausgelieferten MQTT-5-Bibliotheken. */
final class Mqtt5Gateways
{
    public static function pairs(): iterable
    {
        yield 'Mosquitto' => ['DiscoveryMqtt5', '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}', '{58114D36-F301-4B65-B1B9-E13219051059}'];
        yield 'MQTT5Klient' => ['StandaloneMqtt5', '{716F9DC4-D5C0-4EA9-9160-48284EF1B719}', '{984F62B0-BD0F-4FE5-B50A-B9B25CDED945}'];
    }

    public static function clients(): iterable
    {
        foreach (self::pairs() as $name => [$fixture, $client]) {
            yield $name => [$fixture . 'Client', $client];
        }
    }
}
