<?php

namespace App\Support\Tenancy;

class DomainOwnershipDns
{
    public function hasTxt(string $name, string $value): bool
    {
        foreach (@dns_get_record($name.'.', DNS_TXT) ?: [] as $record) {
            if (strtolower(rtrim($record['host'] ?? '', '.')) === $name
                && ($record['txt'] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }
}
