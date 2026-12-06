<?php

namespace App\Support\Tenancy;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * DNS ownership proof for a single pending custom-domain claim. The transition
 * service must load this value from server-owned claim storage, not a request.
 * Passing the challenge does not attach, authorize, or publish a domain.
 */
final readonly class DomainClaimChallenge
{
    private const PREFIX = '_kursa-claim.';

    private function __construct(
        public int $environmentId,
        public string $hostname,
        public string $nonce,
        public DateTimeImmutable $expiresAt,
    ) {}

    public static function issue(int $environmentId, string $hostname, DateTimeImmutable $now): self
    {
        if ($environmentId < 1 || ! AttachmentHostname::accepts($hostname)
            || strlen(self::PREFIX.$hostname) > 253
            || TenantDomain::isKursaSubdomain($hostname)) {
            throw new InvalidArgumentException('A canonical custom hostname is required.');
        }

        return new self($environmentId, $hostname, bin2hex(random_bytes(32)), $now->add(new DateInterval('P2D')));
    }

    /** @return array{type: 'TXT', name: string, value: string} */
    public function dnsRecord(): array
    {
        return ['type' => 'TXT', 'name' => self::PREFIX.$this->hostname, 'value' => 'kursa-claim='.$this->nonce];
    }

    public function provedBy(DomainOwnershipDns $dns, int $environmentId, string $hostname, DateTimeImmutable $now): bool
    {
        if ($environmentId !== $this->environmentId || $hostname !== $this->hostname || $now >= $this->expiresAt) {
            return false;
        }

        $record = $this->dnsRecord();

        return $dns->hasTxt($record['name'], $record['value']);
    }
}
