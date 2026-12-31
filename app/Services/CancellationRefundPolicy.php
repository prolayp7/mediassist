<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class CancellationRefundPolicy
{
    public static function isEligible(
        string $appointmentStartUtc,
        ?DateTimeImmutable $now = null
    ): bool {
        try {
            $start = new DateTimeImmutable(
                $appointmentStartUtc,
                new DateTimeZone('UTC')
            );
        } catch (\Throwable $e) {
            throw new InvalidArgumentException(
                'Appointment start time is invalid.',
                0,
                $e
            );
        }

        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $start->getTimestamp() - $now->getTimestamp() >= 86400;
    }
}
