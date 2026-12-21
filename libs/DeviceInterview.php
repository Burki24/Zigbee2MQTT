<?php

declare(strict_types=1);

namespace Zigbee2MQTT;

/** Fehlender Interviewstatus bleibt für ältere Bridges und Extensions zulässig. */
final class DeviceInterview
{
    public static function Status(array $data): string
    {
        if (($data['interviewing'] ?? false) === true) {
            return 'IN_PROGRESS';
        }
        $completed = $data['interview_completed'] ?? $data['interviewCompleted'] ?? null;
        $state = $data['interview_state'] ?? '';
        if ($state === '') {
            return $completed === null ? '' : ($completed === true ? 'SUCCESSFUL' : 'FAILED');
        }
        if (!\is_string($state) || ($state === 'SUCCESSFUL' && $completed === false)) {
            return 'FAILED';
        }
        return $state;
    }

    public static function Incomplete(array $data): bool
    {
        return !\in_array(self::Status($data), ['', 'SUCCESSFUL'], true);
    }

    /** Die numerische ID ist maßgeblich. Eine Liste kann mehrere Namen derselben ID nicht vollständig abbilden. */
    public static function EndpointIDs(array $endpoints): ?array
    {
        $ids = [];
        $list = array_is_list($endpoints);
        foreach ($endpoints as $key => $endpoint) {
            if (!\is_array($endpoint)) {
                return null;
            }
            $id = $endpoint['id'] ?? $endpoint['ID'] ?? $endpoint['endpointID'] ?? $endpoint['endpoint_id'] ?? $key;
            if (!(\is_int($id) || (\is_string($id) && ctype_digit($id))) || (int) $id < 1 || (int) $id > 255 || isset($ids[(int) $id])) {
                return null;
            }
            if (!$list && (string) $key !== (string) $id) {
                return null;
            }
            $ids[(int) $id] = (int) $id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    public static function AllowsEndpoint(array $target, string $endpoint): bool
    {
        if (self::Incomplete($target)) {
            return false;
        }
        return !ctype_digit($endpoint) || !isset($target['endpoint_ids']) || \in_array((int) $endpoint, $target['endpoint_ids'], true);
    }
}
