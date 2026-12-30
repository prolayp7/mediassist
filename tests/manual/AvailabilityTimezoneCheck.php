<?php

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

$service = new AvailabilitySlotService();

// Test 1: Asia/Kolkata
$timezone = $service->createTimezone('Asia/Kolkata');

$utc = $service->convertLocalDateTimeToUtc(
    '2030-01-15',
    '09:00:00',
    $timezone
);

echo "Test 1 - Normal conversion:\n";
echo $utc->format('Y-m-d\TH:i:s\Z') . PHP_EOL;

// Test 2: Non-existent DST time
$timezone = $service->createTimezone('Europe/Berlin');

try {
    $service->convertLocalDateTimeToUtc(
        '2030-03-31',
        '02:30:00',
        $timezone
    );

    echo "Test 2 FAILED: Non-existent time was accepted.\n";
} catch (InvalidArgumentException $e) {
    echo "Test 2 PASSED: Non-existent time rejected.\n";
}

// Test 3: Ambiguous DST time
try {
    $service->convertLocalDateTimeToUtc(
        '2030-10-27',
        '02:30:00',
        $timezone
    );

    echo "Test 3 FAILED: Ambiguous time was accepted.\n";
} catch (InvalidArgumentException $e) {
    echo "Test 3 PASSED: Ambiguous time rejected.\n";
}