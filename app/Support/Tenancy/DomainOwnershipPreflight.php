<?php

namespace App\Support\Tenancy;

use InvalidArgumentException;

/**
 * Inspect a read-only snapshot before building the unique hostname registry.
 * This is not a write authority: live ownership still needs a unique DB index,
 * a backfill coordinated with every writer, and a transactional promotion.
 */
final class DomainOwnershipPreflight
{
    /**
     * Supply all spaces, including inactive and soft-deleted, with the actual
     * stored primaries and decoded alias lists. Supply the platform's reserved
     * shared hostnames explicitly; this scanner makes no routing decisions.
     *
     * @param iterable<array{id: int, primary_domain: mixed, additional_domains: mixed}> $spaces
     * @param list<string> $reservedHosts
     * @return array{
     *   unique_hostname_count: int,
     *   collisions: array<string, list<int>>,
     *   reserved_assignments: array<string, list<int>>,
     *   invalid_fields: list<array{space_id: int, field: string}>,
     *   can_plan_backfill: bool
     * }
     */
    public static function inspect(iterable $spaces, array $reservedHosts): array
    {
        $reserved = [];
        foreach ($reservedHosts as $value) {
            $host = self::canonicalize($value);
            if ($host === null) {
                throw new InvalidArgumentException('Invalid reserved hostname.');
            }
            $reserved[$host] = true;
        }

        $owners = [];
        $ids = [];
        $invalid = [];
        $record = static function (int $id, string $field, mixed $value) use (&$owners, &$invalid): void {
            $host = self::canonicalize($value);
            if ($host === null) {
                $invalid[] = ['space_id' => $id, 'field' => $field];
            } else {
                $owners[$host][$id] = true;
            }
        };

        foreach ($spaces as $space) {
            $id = $space['id'] ?? null;
            if (! is_int($id) || $id < 1 || isset($ids[$id])) {
                throw new InvalidArgumentException('Space identifiers must be positive and unique.');
            }
            $ids[$id] = true;
            $record($id, 'primary_domain', $space['primary_domain'] ?? null);

            if (! array_key_exists('additional_domains', $space)) {
                $invalid[] = ['space_id' => $id, 'field' => 'additional_domains'];
                continue;
            }
            $aliases = $space['additional_domains'];
            if ($aliases === null) {
                continue;
            }
            if (! is_array($aliases) || ! array_is_list($aliases)) {
                $invalid[] = ['space_id' => $id, 'field' => 'additional_domains'];
                continue;
            }
            foreach ($aliases as $index => $alias) {
                $record($id, 'additional_domains.'.$index, $alias);
            }
        }

        $collisions = [];
        $reservedAssignments = [];
        ksort($owners, SORT_STRING);
        foreach ($owners as $host => $ownerSet) {
            $ownerIds = array_keys($ownerSet);
            sort($ownerIds, SORT_NUMERIC);
            if (count($ownerIds) > 1) {
                $collisions[$host] = $ownerIds;
            }
            if (isset($reserved[$host])) {
                $reservedAssignments[$host] = $ownerIds;
            }
        }
        usort($invalid, static fn (array $a, array $b): int => [$a['space_id'], $a['field']] <=> [$b['space_id'], $b['field']]);

        return [
            'unique_hostname_count' => count($owners),
            'collisions' => $collisions,
            'reserved_assignments' => $reservedAssignments,
            'invalid_fields' => $invalid,
            'can_plan_backfill' => $ids !== [] && $collisions === [] && $reservedAssignments === [] && $invalid === [],
        ];
    }

    private static function canonicalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $host = strtolower(trim($value, " \t\r\n"));
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9](?:[a-z0-9-]{0,56}[a-z0-9])?)$/D', $host) !== 1) {
            return null;
        }

        return $host;
    }
}
