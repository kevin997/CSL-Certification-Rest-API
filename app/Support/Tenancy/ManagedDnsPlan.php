<?php

namespace App\Support\Tenancy;

final class ManagedDnsPlan
{
    /** No network or state changes. Inputs are supplied by the operator command. */
    public static function inspect(string $host, int $space, array|callable $assignment, iterable $owners, callable $readZone): string
    {
        if (!preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)\.getkursa\.space$/D', $host, $m)
            || ! TenantDomain::isValidLabel($m[1]) || TenantDomain::isReservedLabel($m[1])
            || in_array($m[1], ['support', 'accounts'], true)) {
            return 'hold: not a managed space hostname';
        }
        $ids = [];
        foreach ($owners as $id => $hosts) {
            foreach ($hosts as $candidate) {
                if (strtolower(rtrim(trim((string)$candidate), '.')) === $host) {
                    $ids[(int)$id] = true;
                }
            }
        }
        if (array_keys($ids) !== [$space]) {
            return 'hold: missing or conflicting space ownership';
        }
        if (is_callable($assignment)) {
            $assignment = $assignment();
        }
        $target = strtolower(rtrim((string)($assignment['target'] ?? ''), '.'));
        if (($assignment['space_id'] ?? null) !== $space || ($assignment['host'] ?? '') !== $host ||
            !preg_match('/^(?:[a-z0-9-]+\.)+vercel-dns(?:-\d+)?\.com$/D', $target)) {
            return 'hold: missing verified Vercel assignment';
        }
        $zone = $readZone();
        if (!is_array($zone) || !array_is_list($zone)) {
            return 'hold: unreadable zone';
        }
        $matched = false;
        foreach ($zone as $set) {
            if (!is_array($set) || !is_string($set['name'] ?? null)) {
                return 'hold: unreadable zone';
            }
            $name = strtolower(rtrim($set['name'], '.'));
            if (!in_array($name, [$host, $m[1]], true)) {
                continue;
            }
            $records = $set['records'] ?? null;
            if ($matched || ($set['type'] ?? '') !== 'CNAME' || !is_array($records) || count($records) !== 1 ||
                strtolower(rtrim((string)($records[0]['content'] ?? ''), '.')) !== $target) {
                return 'conflict: do not modify existing records';
            }
            $matched = true;
        }
        return $matched ? 'already configured' : "ready for manual CNAME: {$m[1]} -> {$target}";
    }
}
