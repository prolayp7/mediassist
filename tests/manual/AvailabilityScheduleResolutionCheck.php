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

function verifyResult(
    string $testName,
    array $actual,
    array $expected
): void {
    if ($actual !== $expected) {
        echo "FAILED: {$testName}\n";
        echo 'Expected: ' . json_encode($expected) . "\n";
        echo 'Actual:   ' . json_encode($actual) . "\n";

        throw new RuntimeException(
            "Verification failed: {$testName}"
        );
    }

    echo "PASSED: {$testName}\n";
}

$service = new AvailabilitySlotService();

$timezone = new DateTimeZone('Asia/Kolkata');

$date = '2030-01-15';

// Tuesday = 2.
$weeklyPeriods = [
    [
        'day_of_week' => 2,
        'start_time' => '09:00:00',
        'end_time' => '13:00:00',
        'effective_from' => null,
        'effective_until' => null,
        'is_active' => 1,
    ],
    [
        'day_of_week' => 2,
        'start_time' => '15:00:00',
        'end_time' => '18:00:00',
        'effective_from' => null,
        'effective_until' => null,
        'is_active' => 1,
    ],
];

// Test 1: Weekly schedule without exceptions.
$actual = $service->resolveEffectiveIntervals(
    $date,
    $timezone,
    $weeklyPeriods,
    []
);

$expected = [
    [
        'start_time' => '09:00:00',
        'end_time' => '13:00:00',
    ],
    [
        'start_time' => '15:00:00',
        'end_time' => '18:00:00',
    ],
];

verifyResult('Weekly schedule resolution', $actual, $expected);


// Test 2: Partial closure.
$exceptions = [
    [
        'exception_date' => $date,
        'exception_type' => 'closed',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
    ],
];

$actual = $service->resolveEffectiveIntervals(
    $date,
    $timezone,
    $weeklyPeriods,
    $exceptions
);

$expected = [
    [
        'start_time' => '09:00:00',
        'end_time' => '10:00:00',
    ],
    [
        'start_time' => '11:00:00',
        'end_time' => '13:00:00',
    ],
    [
        'start_time' => '15:00:00',
        'end_time' => '18:00:00',
    ],
];

verifyResult('Partial closure resolution', $actual, $expected);


// Test 3: Additional opening.
$exceptions = [
    [
        'exception_date' => $date,
        'exception_type' => 'open',
        'start_time' => '19:00:00',
        'end_time' => '21:00:00',
    ],
];

$actual = $service->resolveEffectiveIntervals(
    $date,
    $timezone,
    $weeklyPeriods,
    $exceptions
);

$expected = [
    [
        'start_time' => '09:00:00',
        'end_time' => '13:00:00',
    ],
    [
        'start_time' => '15:00:00',
        'end_time' => '18:00:00',
    ],
    [
        'start_time' => '19:00:00',
        'end_time' => '21:00:00',
    ],
];

verifyResult('Additional opening resolution', $actual, $expected);


// Test 4: Full-day closure.
$exceptions = [
    [
        'exception_date' => $date,
        'exception_type' => 'closed',
        'start_time' => null,
        'end_time' => null,
    ],
];

$actual = $service->resolveEffectiveIntervals(
    $date,
    $timezone,
    $weeklyPeriods,
    $exceptions
);

$expected = [];

verifyResult('Full-day closure resolution', $actual, $expected);


// Test 5: Inactive weekly schedule.
$inactivePeriods = [
    [
        'day_of_week' => 2,
        'start_time' => '09:00:00',
        'end_time' => '13:00:00',
        'effective_from' => null,
        'effective_until' => null,
        'is_active' => 0,
    ],
];

$actual = $service->resolveEffectiveIntervals(
    $date,
    $timezone,
    $inactivePeriods,
    []
);

$expected = [];

verifyResult('Inactive weekly schedule', $actual, $expected);


echo "\nAll availability schedule resolution checks passed.\n";