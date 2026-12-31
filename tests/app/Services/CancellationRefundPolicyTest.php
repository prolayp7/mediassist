<?php

namespace Tests\App\Services;

use App\Services\CancellationRefundPolicy;
use CodeIgniter\Test\CIUnitTestCase;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class CancellationRefundPolicyTest extends CIUnitTestCase
{
    public function testRefundIsEligibleAtExactlyTwentyFourHours(): void
    {
        $now = new DateTimeImmutable(
            '2026-12-31 12:00:00',
            new DateTimeZone('UTC')
        );

        $this->assertTrue(
            CancellationRefundPolicy::isEligible(
                '2027-01-01 12:00:00',
                $now
            )
        );
    }

    public function testRefundIsNotEligibleInsideTwentyFourHours(): void
    {
        $now = new DateTimeImmutable(
            '2026-12-31 12:00:00',
            new DateTimeZone('UTC')
        );

        $this->assertFalse(
            CancellationRefundPolicy::isEligible(
                '2027-01-01 11:59:59',
                $now
            )
        );
    }

    public function testRefundIsEligibleMoreThanTwentyFourHoursAhead(): void
    {
        $now = new DateTimeImmutable(
            '2026-12-31 12:00:00',
            new DateTimeZone('UTC')
        );

        $this->assertTrue(
            CancellationRefundPolicy::isEligible(
                '2027-01-02 12:00:00',
                $now
            )
        );
    }

    public function testInvalidAppointmentTimeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CancellationRefundPolicy::isEligible('not-a-date');
    }
}
