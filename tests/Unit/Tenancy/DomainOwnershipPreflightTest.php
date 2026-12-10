<?php

namespace Tests\Unit\Tenancy;

use App\Support\Tenancy\DomainOwnershipPreflight;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DomainOwnershipPreflightTest extends TestCase
{
    public function test_cross_space_primary_and_alias_collisions_are_reported_in_stable_order(): void
    {
        $spaces = [
            ['id' => 8, 'primary_domain' => 'Teach.Example.Org.', 'additional_domains' => ['learn.example.org'], 'is_active' => false],
            ['id' => 3, 'primary_domain' => 'learn.example.org', 'additional_domains' => ['teach.example.org', 'teach.example.org'], 'deleted_at' => '2026-01-01'],
        ];
        $report = DomainOwnershipPreflight::inspect($spaces, []);

        self::assertSame(['learn.example.org' => [3, 8], 'teach.example.org' => [3, 8]], $report['collisions']);
        self::assertFalse($report['can_plan_backfill']);
        self::assertSame($report, DomainOwnershipPreflight::inspect(array_reverse($spaces), []));
    }

    public function test_same_space_duplicate_alias_and_internationalized_ascii_domain_are_counted_once(): void
    {
        $report = DomainOwnershipPreflight::inspect([
            ['id' => 1, 'primary_domain' => 'teach.example.org', 'additional_domains' => [' TEACH.EXAMPLE.ORG. ', 'xn--caf-dma.example.org']],
            ['id' => 2, 'primary_domain' => 'class.example.org', 'additional_domains' => null],
        ], ['manager.getkursa.space']);

        self::assertSame(3, $report['unique_hostname_count']);
        self::assertTrue($report['can_plan_backfill']);
    }

    public function test_reserved_hosts_and_malformed_values_block_preflight_without_echoing_raw_values(): void
    {
        $report = DomainOwnershipPreflight::inspect([
            ['id' => 5, 'primary_domain' => 'APP.GETKURSA.SPACE.', 'additional_domains' => ['https://bad.example.org', 443, 'bad.example.org..', 'bad.example.org:443']],
            ['id' => 1, 'primary_domain' => null],
            ['id' => 9, 'primary_domain' => 'class.example.org', 'additional_domains' => ['bad' => 'bad.example.org']],
        ], ['app.getkursa.space']);

        self::assertSame(['app.getkursa.space' => [5]], $report['reserved_assignments']);
        self::assertFalse($report['can_plan_backfill']);
        self::assertCount(7, $report['invalid_fields']);
        self::assertSame(['space_id' => 1, 'field' => 'additional_domains'], $report['invalid_fields'][0]);
        self::assertSame(['space_id' => 5, 'field' => 'additional_domains.0'], $report['invalid_fields'][2]);
        self::assertStringNotContainsString('bad.example.org', json_encode($report));
    }

    public function test_empty_snapshot_does_not_greenlight_planning(): void
    {
        self::assertFalse(DomainOwnershipPreflight::inspect([], [])['can_plan_backfill']);
    }

    public function test_duplicate_space_rows_are_not_accepted_as_a_complete_snapshot(): void
    {
        $row = ['id' => 1, 'primary_domain' => 'class.example.org', 'additional_domains' => null];
        $this->expectException(InvalidArgumentException::class);

        DomainOwnershipPreflight::inspect([$row, $row], []);
    }
}
