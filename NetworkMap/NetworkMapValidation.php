<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Prüft nur den Aufbau der RAW-Antwort. Die Anzahl erwarteter Nachbarn ist unbekannt. */
trait NetworkMapValidation
{
    private static function ValidateScanData(mixed $data, bool $routes, array &$uniqueLinks): ?string
    {
        if (($data->type ?? null) !== 'raw' || ($data->routes ?? null) !== $routes) {
            return 'The response does not match the requested scan type.';
        }
        $map = $data->value ?? null;
        if (!\is_array($map->nodes ?? null) || !\is_array($map->links ?? null)) {
            return 'The network map requires node and link lists.';
        }

        $nodes = [];
        foreach ($map->nodes as $node) {
            $id = self::MapAddress($node->ieeeAddr ?? null);
            if ($id === null || isset($nodes[$id]) || !self::ValidMapNode($node)) {
                return 'The network map contains an invalid or duplicate device.';
            }
            $nodes[$id] = true;
        }

        // Auch Nachbarn außerhalb der Geräteliste sind zulässig. Hin- und Rückrichtung sind getrennt.
        $links = [];
        foreach ($map->links as $link) {
            if (!$link instanceof \stdClass) {
                return 'The network map contains an invalid link.';
            }
            $source = self::MapEndpoint($link, 'source');
            $target = self::MapEndpoint($link, 'target');
            if ($source === null || $target === null || $source === $target || !self::ValidMapLink($link)) {
                return 'The network map contains an invalid link.';
            }
            if (isset($links[$source][$target])) {
                if (!self::SameMapValue($links[$source][$target], $link)) {
                    return 'The network map contains conflicting entries for the same link.';
                }
                continue;
            }
            $links[$source][$target] = $link;
            $uniqueLinks[] = $link;
        }
        return null;
    }

    /** JSON-Objekte dürfen ihre Feldreihenfolge ändern. Typen, Listen und Zusatzfelder bleiben maßgeblich. */
    private static function SameMapValue(mixed $first, mixed $second): bool
    {
        if ($first instanceof \stdClass && $second instanceof \stdClass) {
            $first = (array) $first;
            $second = (array) $second;
        }
        if (!\is_array($first) || !\is_array($second)) {
            return $first === $second;
        }
        if (\count($first) !== \count($second)) {
            return false;
        }
        foreach ($first as $key => $value) {
            if (!\array_key_exists($key, $second) || !self::SameMapValue($value, $second[$key])) {
                return false;
            }
        }
        return true;
    }

    private static function MapAddress(mixed $address): ?string
    {
        if (!\is_string($address) || !preg_match('/^0x[0-9a-f]{1,16}$/iD', $address)) {
            return null;
        }
        return '0x' . str_pad(strtolower(substr($address, 2)), 16, '0', STR_PAD_LEFT);
    }

    /** Aktuelle und ältere Adressfelder dürfen gemeinsam vorkommen. */
    private static function MapEndpoint(\stdClass $link, string $side): ?string
    {
        $legacy = $side . 'IeeeAddr';
        $id = self::MapAddress($link->{$legacy} ?? null);
        if (!property_exists($link, $side)) {
            return $id;
        }
        $endpoint = $link->{$side};
        $address = self::MapAddress($endpoint->ieeeAddr ?? null);
        if (property_exists($link, $legacy) && $id !== $address) {
            return null;
        }
        if (isset($endpoint->networkAddress) && self::RoutingNetworkAddress($endpoint->networkAddress, 0xFFFF) === null) {
            return null;
        }
        return $address;
    }

    private static function ValidMapNode(\stdClass $node): bool
    {
        foreach ([$node->friendlyName ?? '', $node->type ?? '', $node->modelID ?? '', $node->definition->model ?? ''] as $label) {
            if (!\is_string($label)) {
                return false;
            }
        }
        if (isset($node->networkAddress) && self::RoutingNetworkAddress($node->networkAddress, 0xFFFF) === null) {
            return false;
        }
        $failures = $node->failed ?? [];
        return \is_array($failures) && array_filter($failures, 'is_string') === $failures;
    }

    private static function ValidMapLink(\stdClass $link): bool
    {
        foreach (['lqi', 'linkquality', 'depth', 'relationship'] as $field) {
            if (isset($link->{$field}) && self::RoutingNetworkAddress($link->{$field}, 255) === null) {
                return false;
            }
        }
        if (isset($link->lqi, $link->linkquality) && (int) $link->lqi !== (int) $link->linkquality) {
            return false;
        }
        if (!property_exists($link, 'routes')) {
            return true;
        }
        if (!\is_array($link->routes)) {
            return false;
        }
        foreach ($link->routes as $route) {
            if (self::RoutingNetworkAddress($route->destinationAddress ?? null, 0xFFFF) === null
                || self::RoutingNetworkAddress($route->nextHopAddress ?? null, 0xFFFF) === null
                || !(\is_string($route->status ?? null) || \is_int($route->status ?? null))) {
                return false;
            }
        }
        return true;
    }
}
