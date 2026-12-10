<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

final class SoftwareZoneReferences
{
    public static function Find(int $device, int $firstZone, int $lastZone): array
    {
        $variables = [];
        $idents = [];
        for ($zone = $firstZone; $zone <= $lastZone; ++$zone) {
            foreach (['occupancy', 'count'] as $field) {
                $ident = 'software_zone_' . $zone . '_' . $field;
                $id = @IPS_GetObjectIDByIdent($ident, $device);
                if ($id !== false && IPS_VariableExists($id)) {
                    $idents[$ident] = $id;
                    $variables[$id] = ['zone' => $zone, 'field' => $field];
                }
            }
        }
        if ($variables === []) {
            return [];
        }

        $rows = [];
        foreach (IPS_GetEventList() as $id) {
            $event = @IPS_GetEvent($id);
            if (\is_array($event)) {
                $matches = self::MatchEvent($event, $device, $idents);
                self::AddRows($rows, $id, 'event', $matches, $variables);
            }
        }
        foreach (IPS_GetScriptList() as $id) {
            $script = @IPS_GetScript($id);
            $source = @IPS_GetScriptContent($id);
            if (!\is_string($source) || !\is_array($script)) {
                continue;
            }
            if ($script['ScriptType'] === SCRIPTTYPE_PHP) {
                self::AddRows($rows, $id, 'php', self::MatchPHP($source, $device, $idents), $variables);
            } elseif ($script['ScriptType'] === 1) {
                $flow = json_decode($source, true);
                $matches = [];
                self::MatchParameters($flow['actions'] ?? [], 'action', $matches);
                self::AddRows($rows, $id, 'flow', $matches, $variables);
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['zone'], $a['path'], $a['id'], $a['field'], $a['line']]
            <=> [$b['zone'], $b['path'], $b['id'], $b['field'], $b['line']]);
        return $rows;
    }

    private static function MatchEvent(array $event, int $device, array $idents): array
    {
        $matches = [];
        if (($event['TriggerVariableID'] ?? 0) > 0) {
            $matches[] = [$event['TriggerVariableID'], 'trigger', null];
        }
        self::MatchParameters($event['EventConditions'] ?? [], 'condition', $matches);
        self::MatchParameters($event['EventActionParameters'] ?? [], 'action', $matches);
        foreach ($event['ScheduleActions'] ?? [] as $action) {
            self::MatchParameters($action['ActionParameters'] ?? [], 'action', $matches);
        }
        return array_merge($matches, self::MatchPHP($event['EventScript'] ?? '', $device, $idents));
    }

    private static function MatchParameters(mixed $parameters, string $use, array &$matches): void
    {
        if (!\is_array($parameters)) {
            return;
        }
        // A variable condition can compare its source to another variable instead of a constant.
        if ($use === 'condition' && isset($parameters['variableID']) && ($parameters['type'] ?? null) === 1) {
            $matches[] = [$parameters['value'] ?? 0, 'condition', null];
        }
        foreach ($parameters as $key => $value) {
            $key = strtolower(str_replace('_', '', (string) $key));
            if ($key === 'condition' || $key === 'conditions') {
                self::MatchParameters(\is_string($value) ? json_decode($value, true) : $value, 'condition', $matches);
            } elseif (\is_array($value)) {
                self::MatchParameters($value, $use, $matches);
            } elseif (\in_array($key, ['target', 'targetid', 'variable', 'variableid'], true)) {
                $matches[] = [$value, $use, null];
            }
        }
    }

    private static function MatchPHP(string $source, int $device, array $idents): array
    {
        if ($source === '') {
            return [];
        }
        // Legacy event code has no PHP opening tag. Tokenization ignores comments and strings as code.
        $tokens = array_values(array_filter(
            token_get_all(str_contains($source, '<?') ? $source : '<?php ' . $source),
            static fn (array|string $token): bool => !\is_array($token) || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $matches = [];
        foreach ($tokens as $index => $token) {
            if (!\is_array($token) || !\in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            if (\is_array($previous) && \in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                continue;
            }
            $function = strtolower(ltrim($token[1], '\\'));
            $argument = $tokens[$index + 2] ?? null;
            $delimiter = $tokens[$index + 3] ?? null;
            if (!\is_array($argument) || ($delimiter !== ',' && $delimiter !== ')')) {
                continue;
            }
            if ($function === 'ips_getobjectidbyident' && $argument[0] === T_CONSTANT_ENCAPSED_STRING && $delimiter === ',') {
                $parent = $tokens[$index + 4] ?? null;
                if (\is_array($parent) && $parent[0] === T_LNUMBER && (string) $device === $parent[1] && ($tokens[$index + 5] ?? null) === ')') {
                    $matches[] = [$idents[substr($argument[1], 1, -1)] ?? 0, 'php', $token[2]];
                }
            } elseif ($argument[0] === T_LNUMBER && preg_match('/\A(?:getvalue(?:boolean|integer|float|string|formatted|formattedex)?|setvalue(?:boolean|integer|float|string)?|requestaction|ips_get(?:variable|object)|ips_variableexists)\z/', $function) === 1) {
                $matches[] = [$argument[1], 'php', $token[2]];
            }
        }
        return $matches;
    }

    private static function AddRows(array &$rows, int $object, string $type, array $matches, array $variables): void
    {
        $seen = [];
        foreach ($matches as [$id, $use, $line]) {
            if ((!\is_int($id) && !\is_string($id)) || !isset($variables[$id])) {
                continue;
            }
            $key = $id . ':' . $use . ':' . $line;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rows[] = $variables[$id] + [
                'id'   => $object,
                'path' => IPS_GetLocation($object),
                'type' => $type,
                'use'  => $use,
                'line' => $line
            ];
        }
    }
}
