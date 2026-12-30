<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

spl_autoload_register(
    static function (string $class): void {
        $prefix = 'App\\';
        $baseDirectory = dirname(__DIR__, 2) . '/app/';

        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $relativeClass = substr($class, strlen($prefix));

        $file = $baseDirectory
            . str_replace('\\', '/', $relativeClass)
            . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
);

use App\Services\AvailabilitySlotService;

function verifyConflict(
    string $testName,
    bool $actual,
    bool $expected
): void {
    if ($actual !== $expected) {
        echo "FAILED: {$testName}\n";
        echo "Expected: " . ($expected ? 'true' : 'false') . "\n";
        echo "Actual: " . ($actual ? 'true' : 'false') . "\n";

        throw new RuntimeException(
            "Verification failed: {$testName}"
        );
    }

    echo "PASSED: {$testName}\n";
}

$service = new AvailabilitySlotService();

$utc = new DateTimeZone('UTC');

$appointments = [
    [
        'scheduled_start_at' => '2030-01-15 09:00:00',
        'scheduled_end_at' => '2030-01-15 10:00:00',
    ],
];

// Test 1: Direct overlap.
$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-15 09:30:00', $utc),
    new DateTimeImmutable('2030-01-15 10:30:00', $utc),
    $appointments,
    0
);

verifyConflict('Direct appointment overlap', $actual, true);


// Test 2: Candidate starts exactly when existing appointment ends.
$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-15 10:00:00', $utc),
    new DateTimeImmutable('2030-01-15 11:00:00', $utc),
    $appointments,
    0
);

verifyConflict('Adjacent appointments without buffer', $actual, false);


// Test 3: Buffer-time conflict.
$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-15 10:10:00', $utc),
    new DateTimeImmutable('2030-01-15 11:10:00', $utc),
    $appointments,
    15
);

verifyConflict('Buffer-time conflict', $actual, true);


// Test 4: Candidate starts after buffer has elapsed.
$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-15 10:15:00', $utc),
    new DateTimeImmutable('2030-01-15 11:15:00', $utc),
    $appointments,
    15
);

verifyConflict('Appointment after buffer period', $actual, false);


// Test 5: Appointment crossing local midnight.
$crossMidnightAppointments = [
    [
        'scheduled_start_at' => '2030-01-15 23:30:00',
        'scheduled_end_at' => '2030-01-16 00:30:00',
    ],
];

$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-16 00:15:00', $utc),
    new DateTimeImmutable('2030-01-16 01:00:00', $utc),
    $crossMidnightAppointments,
    0
);

verifyConflict('Appointment crossing midnight', $actual, true);


// Test 6: Appointment before candidate with buffer.
$earlyAppointment = [
    [
        'scheduled_start_at' => '2030-01-15 08:00:00',
        'scheduled_end_at' => '2030-01-15 08:45:00',
    ],
];

$actual = $service->hasAppointmentConflict(
    new DateTimeImmutable('2030-01-15 08:55:00', $utc),
    new DateTimeImmutable('2030-01-15 09:25:00', $utc),
    $earlyAppointment,
    15
);

verifyConflict('Buffer after an earlier appointment', $actual, true);


echo "\nAll appointment conflict checks passed.\n";