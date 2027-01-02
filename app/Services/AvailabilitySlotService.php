<?php

namespace App\Services;

use App\Models\{DoctorAvailabilitySettingModel,DoctorWeeklyAvailabilityModel,DoctorAvailabilityExceptionModel,AppointmentModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use App\Services\Agent\AgentExecutionDeadline;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use DomainException;

class AvailabilitySlotService
{
   
    private BaseConnection $db;
    private DoctorAvailabilitySettingModel $settingModel;
    private DoctorWeeklyAvailabilityModel $weeklyModel;
    private DoctorAvailabilityExceptionModel $exceptionModel;
    private AppointmentModel $appointmentModel;

    public function __construct(
        ?BaseConnection $db = null,
        ?DoctorAvailabilitySettingModel $settingModel = null,
        ?DoctorWeeklyAvailabilityModel $weeklyModel = null,
        ?DoctorAvailabilityExceptionModel $exceptionModel = null,
        ?AppointmentModel $appointmentModel = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->settingModel = $settingModel
            ?? new DoctorAvailabilitySettingModel($this->db);

        $this->weeklyModel = $weeklyModel
            ?? new DoctorWeeklyAvailabilityModel($this->db);

        $this->exceptionModel = $exceptionModel
            ?? new DoctorAvailabilityExceptionModel($this->db);

        $this->appointmentModel = $appointmentModel
            ?? new AppointmentModel($this->db);
    }

    /**
     * Create and validate an IANA timezone.
     */
    public function createTimezone(string $timezone): DateTimeZone
    {
        $timezone = trim($timezone);

        if ($timezone === '') {
            throw new InvalidArgumentException(
                'Timezone is required.'
            );
        }

        $validTimezones = DateTimeZone::listIdentifiers(
            DateTimeZone::ALL_WITH_BC
        );

        if (!in_array($timezone, $validTimezones, true)) {
            throw new InvalidArgumentException(
                'Invalid or unsupported timezone.'
            );
        }

        try {
            return new DateTimeZone($timezone);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException(
                'Unable to initialize the specified timezone.',
                0,
                $e
            );
        }
    }

    /**
     * Validate a local calendar date.
     */
    public function validateLocalDate(
        string $date,
        DateTimeZone $timezone
    ): DateTimeImmutable {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException(
                'Date must use YYYY-MM-DD format.'
            );
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date,
            $timezone
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
            || $parsed->format('Y-m-d') !== $date
        ) {
            throw new InvalidArgumentException(
                'Invalid calendar date.'
            );
        }

        return $parsed;
    }

    /**
     * Normalize and validate a local time.
     */
    public function normalizeLocalTime(string $time): string
    {
        $time = trim($time);

        if (!preg_match(
            '/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/',
            $time
        )) {
            throw new InvalidArgumentException(
                'Time must use HH:MM or HH:MM:SS format.'
            );
        }

        if (strlen($time) === 5) {
            $time .= ':00';
        }

        return $time;
    }

    /**
     * Convert a doctor's local date and time to UTC.
     *
     * Non-existent and ambiguous local times are rejected.
     * This avoids silently generating incorrect appointment times
     * during daylight-saving transitions.
     */
    public function convertLocalDateTimeToUtc(
        string $date,
        string $time,
        DateTimeZone $timezone
    ): DateTimeImmutable {
        $this->validateLocalDate(
            $date,
            $timezone
        );

        $time = $this->normalizeLocalTime($time);

        $localDateTime = $date . ' ' . $time;

        // Interpret the wall-clock components as UTC temporarily.
        // This gives us a timestamp representing the local components,
        // without applying the doctor's timezone offset yet.
        $wallClock = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $localDateTime,
            new DateTimeZone('UTC')
        );

        if ($wallClock === false) {
            throw new InvalidArgumentException(
                'Unable to parse local date and time.'
            );
        }

        $wallTimestamp = $wallClock->getTimestamp();

        // Collect timezone offsets around the requested local time.
        $transitions = $timezone->getTransitions(
            $wallTimestamp - 172800,
            $wallTimestamp + 172800
        );

        if ($transitions === false) {
            throw new InvalidArgumentException(
                'Timezone transition information is unavailable.'
            );
        }

        $offsets = [];

        foreach ($transitions as $transition) {
            $offsets[] = (int) $transition['offset'];
        }

        $offsets = array_unique($offsets);

        $validUtcCandidates = [];

        foreach ($offsets as $offset) {
            $utcTimestamp = $wallTimestamp - $offset;

            $candidateUtc = new DateTimeImmutable(
                '@' . $utcTimestamp
            );

            $candidateLocal = $candidateUtc->setTimezone(
                $timezone
            );

            if (
                $candidateLocal->format('Y-m-d H:i:s')
                === $localDateTime
            ) {
                $validUtcCandidates[$utcTimestamp] = $candidateUtc;
            }
        }

        $candidateCount = count($validUtcCandidates);

        if ($candidateCount === 0) {
            throw new InvalidArgumentException(
                'The requested local time does not exist because of a daylight-saving transition.'
            );
        }

        if ($candidateCount > 1) {
            throw new InvalidArgumentException(
                'The requested local time is ambiguous because of a daylight-saving transition.'
            );
        }

        return reset($validUtcCandidates);
    }

    /**
     * Convert a UTC DateTime object to the doctor's local timezone.
     */
    public function convertUtcToLocal(
        DateTimeInterface $utcDateTime,
        DateTimeZone $timezone
    ): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface(
            $utcDateTime
        )->setTimezone($timezone);
    }

    /**
     * Parse a database DATETIME value explicitly as UTC.
     */
    public function parseDatabaseUtcDateTime(
        string $dateTime
    ): DateTimeImmutable {
        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $dateTime,
            new DateTimeZone('UTC')
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
            || $parsed->format('Y-m-d H:i:s') !== $dateTime
        ) {
            throw new InvalidArgumentException(
                'Invalid UTC database datetime.'
            );
        }

        return $parsed;
    }


    /**
     * Select active weekly periods applicable to a local calendar date.
     */
    public function getApplicableWeeklyPeriods(
        string $date,
        DateTimeZone $timezone,
        array $weeklyPeriods
    ): array {
        $localDate = $this->validateLocalDate($date, $timezone);
        $dayOfWeek = (int) $localDate->format('w');

        $applicable = [];

        foreach ($weeklyPeriods as $period) {
            if (!is_array($period)) {
                throw new InvalidArgumentException(
                    'Invalid weekly availability record.'
                );
            }

            if ((int) ($period['is_active'] ?? 0) !== 1) {
                continue;
            }

            if ((int) ($period['day_of_week'] ?? -1) !== $dayOfWeek) {
                continue;
            }

            $effectiveFrom = $period['effective_from'] ?? null;
            $effectiveUntil = $period['effective_until'] ?? null;

            if (
                $effectiveFrom !== null
                && $date < $effectiveFrom
            ) {
                continue;
            }

            if (
                $effectiveUntil !== null
                && $date > $effectiveUntil
            ) {
                continue;
            }

            $start = $this->normalizeLocalTime(
                (string) ($period['start_time'] ?? '')
            );

            $end = $this->normalizeLocalTime(
                (string) ($period['end_time'] ?? '')
            );

            if ($start >= $end) {
                throw new InvalidArgumentException(
                    'Weekly availability start time must be earlier than end time.'
                );
            }

            $applicable[] = [
                'start_time' => $start,
                'end_time' => $end,
            ];
        }

        return $this->normalizeIntervals($applicable);
    }



    /**
     * Convert HH:MM:SS into seconds since midnight.
     */
    private function timeToSeconds(string $time): int
    {
        $time = $this->normalizeLocalTime($time);

        [$hours, $minutes, $seconds] = array_map(
            'intval',
            explode(':', $time)
        );

        return ($hours * 3600) + ($minutes * 60) + $seconds;
    }

    /**
     * Convert seconds since midnight into HH:MM:SS.
     */
    private function secondsToTime(int $seconds): string
    {
        if ($seconds < 0 || $seconds > 86399) {
            throw new InvalidArgumentException(
                'Invalid time interval boundary.'
            );
        }

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    }


    /**
     * Sort and merge overlapping or adjacent intervals.
     */
    private function normalizeIntervals(array $intervals): array
    {
        $normalized = [];

        foreach ($intervals as $interval) {
            $start = $this->normalizeLocalTime(
                (string) ($interval['start_time'] ?? '')
            );

            $end = $this->normalizeLocalTime(
                (string) ($interval['end_time'] ?? '')
            );

            if ($start >= $end) {
                throw new InvalidArgumentException(
                    'Availability interval must have a valid start and end time.'
                );
            }

            $normalized[] = [
                'start' => $this->timeToSeconds($start),
                'end' => $this->timeToSeconds($end),
            ];
        }

        usort(
            $normalized,
            static fn (array $a, array $b): int =>
                $a['start'] <=> $b['start']
        );

        $merged = [];

        foreach ($normalized as $interval) {
            $lastIndex = count($merged) - 1;

            if (
                $lastIndex >= 0
                && $interval['start'] <= $merged[$lastIndex]['end']
            ) {
                $merged[$lastIndex]['end'] = max(
                    $merged[$lastIndex]['end'],
                    $interval['end']
                );

                continue;
            }

            $merged[] = $interval;
        }

        return array_map(
            fn (array $interval): array => [
                'start_time' => $this->secondsToTime($interval['start']),
                'end_time' => $this->secondsToTime($interval['end']),
            ],
            $merged
        );
    }


    /**
     * Subtract a closed interval from available intervals.
     */
    private function subtractInterval(
        array $availableIntervals,
        string $closedStart,
        string $closedEnd
    ): array {
        $closedStartSeconds = $this->timeToSeconds($closedStart);
        $closedEndSeconds = $this->timeToSeconds($closedEnd);

        if ($closedStartSeconds >= $closedEndSeconds) {
            throw new InvalidArgumentException(
                'Closed interval must have a valid start and end time.'
            );
        }

        $result = [];

        foreach ($availableIntervals as $interval) {
            $start = $this->timeToSeconds(
                $interval['start_time']
            );

            $end = $this->timeToSeconds(
                $interval['end_time']
            );

            // No overlap.
            if (
                $closedEndSeconds <= $start
                || $closedStartSeconds >= $end
            ) {
                $result[] = $interval;
                continue;
            }

            // Availability before the closure.
            if ($closedStartSeconds > $start) {
                $result[] = [
                    'start_time' => $this->secondsToTime($start),
                    'end_time' => $this->secondsToTime(
                        min($closedStartSeconds, $end)
                    ),
                ];
            }

            // Availability after the closure.
            if ($closedEndSeconds < $end) {
                $result[] = [
                    'start_time' => $this->secondsToTime(
                        max($closedEndSeconds, $start)
                    ),
                    'end_time' => $this->secondsToTime($end),
                ];
            }
        }

        return $result;
    }


    /**
     * Apply date-specific exceptions to weekly availability.
     */
    public function resolveEffectiveIntervals(
        string $date,
        DateTimeZone $timezone,
        array $weeklyPeriods,
        array $exceptions
    ): array {
        // Start with the applicable weekly schedule.
        $intervals = $this->getApplicableWeeklyPeriods(
            $date,
            $timezone,
            $weeklyPeriods
        );

        $applicableExceptions = [];

        foreach ($exceptions as $exception) {
            if (!is_array($exception)) {
                throw new InvalidArgumentException(
                    'Invalid availability exception record.'
                );
            }

            if (($exception['exception_date'] ?? null) !== $date) {
                continue;
            }

            $type = $exception['exception_type'] ?? null;

            if (!in_array($type, ['open', 'closed'], true)) {
                throw new InvalidArgumentException(
                    'Invalid availability exception type.'
                );
            }

            $applicableExceptions[] = $exception;
        }

        // A full-day closure overrides everything.
        foreach ($applicableExceptions as $exception) {
            if (
                $exception['exception_type'] === 'closed'
                && ($exception['start_time'] ?? null) === null
                && ($exception['end_time'] ?? null) === null
            ) {
                return [];
            }
        }

        // Apply partial closures.
        foreach ($applicableExceptions as $exception) {
            if ($exception['exception_type'] !== 'closed') {
                continue;
            }

            if (
                ($exception['start_time'] ?? null) === null
                || ($exception['end_time'] ?? null) === null
            ) {
                throw new InvalidArgumentException(
                    'Partial closure requires both start and end times.'
                );
            }

            $intervals = $this->subtractInterval(
                $intervals,
                $exception['start_time'],
                $exception['end_time']
            );
        }

        // Add additional opening intervals.
        foreach ($applicableExceptions as $exception) {
            if ($exception['exception_type'] !== 'open') {
                continue;
            }

            $start = $this->normalizeLocalTime(
                (string) ($exception['start_time'] ?? '')
            );

            $end = $this->normalizeLocalTime(
                (string) ($exception['end_time'] ?? '')
            );

            if ($start >= $end) {
                throw new InvalidArgumentException(
                    'Additional opening interval must have a valid start and end time.'
                );
            }

            $intervals[] = [
                'start_time' => $start,
                'end_time' => $end,
            ];
        }

        return $this->normalizeIntervals($intervals);
    }



    /**
     * Retrieve blocking appointments that may affect a doctor's local date.
     *
     * Appointment timestamps are stored in UTC.
     * The query range is expanded by the buffer duration.
     */
    public function getAppointmentsForLocalDate(
        int $doctorProfileId,
        string $date,
        DateTimeZone $timezone,
        int $bufferMinutes,
        ?AgentExecutionDeadline $deadline = null
    ): array {
        $deadline?->assertActive();
        if ($doctorProfileId <= 0) {
            throw new InvalidArgumentException(
                'Invalid doctor profile ID.'
            );
        }

        if ($bufferMinutes < 0 || $bufferMinutes > 1440) {
            throw new InvalidArgumentException(
                'Invalid appointment buffer duration.'
            );
        }

        $localStart = $this->validateLocalDate(
            $date,
            $timezone
        );

        $localEnd = $localStart->modify('+1 day');

        $utcTimezone = new DateTimeZone('UTC');

        // Convert local calendar-day boundaries to UTC.
        $utcStart = $localStart->setTimezone($utcTimezone);

        $utcEnd = $localEnd->setTimezone($utcTimezone);

        // Expand the query range to include appointments
        // that may conflict through buffer time.
        $queryStart = $utcStart->modify(
            "-{$bufferMinutes} minutes"
        );

        $queryEnd = $utcEnd->modify(
            "+{$bufferMinutes} minutes"
        );

        $appointments = $this->appointmentModel
            ->findDoctorOverlappingAppointments(
                $doctorProfileId,
                $queryStart->format('Y-m-d H:i:s'),
                $queryEnd->format('Y-m-d H:i:s')
            );
        $deadline?->assertActive();

        return $appointments;
    }


    /**
     * Determine whether a candidate appointment conflicts
     * with existing appointments, including buffer time.
     *
     * Candidate timestamps and database appointment timestamps
     * must both represent UTC.
     */
    public function hasAppointmentConflict(
        DateTimeInterface $candidateStartUtc,
        DateTimeInterface $candidateEndUtc,
        array $appointments,
        int $bufferMinutes
    ): bool {
        if ($bufferMinutes < 0 || $bufferMinutes > 1440) {
            throw new InvalidArgumentException(
                'Invalid appointment buffer duration.'
            );
        }

        $candidateStart = DateTimeImmutable::createFromInterface(
            $candidateStartUtc
        )->setTimezone(new DateTimeZone('UTC'));

        $candidateEnd = DateTimeImmutable::createFromInterface(
            $candidateEndUtc
        )->setTimezone(new DateTimeZone('UTC'));

        if ($candidateStart >= $candidateEnd) {
            throw new InvalidArgumentException(
                'Candidate appointment start must be earlier than end.'
            );
        }

        foreach ($appointments as $appointment) {
            if (
                !is_array($appointment)
                || !isset(
                    $appointment['scheduled_start_at'],
                    $appointment['scheduled_end_at']
                )
            ) {
                throw new InvalidArgumentException(
                    'Invalid appointment record.'
                );
            }

            $appointmentStart = $this->parseDatabaseUtcDateTime(
                $appointment['scheduled_start_at']
            );

            $appointmentEnd = $this->parseDatabaseUtcDateTime(
                $appointment['scheduled_end_at']
            );

            if ($appointmentStart >= $appointmentEnd) {
                throw new InvalidArgumentException(
                    'Existing appointment has an invalid time range.'
                );
            }

            // Apply buffer before and after the existing appointment.
            $blockedStart = $appointmentStart->modify(
                "-{$bufferMinutes} minutes"
            );

            $blockedEnd = $appointmentEnd->modify(
                "+{$bufferMinutes} minutes"
            );

            // Standard interval-overlap condition.
            if (
                $candidateStart < $blockedEnd
                && $candidateEnd > $blockedStart
            ) {
                return true;
            }
        }

        return false;
    }


    /**
     * Check whether a candidate slot is available
     * against existing doctor appointments.
     */
    public function isAppointmentSlotAvailable(
        int $doctorProfileId,
        string $date,
        DateTimeZone $timezone,
        DateTimeInterface $candidateStartUtc,
        DateTimeInterface $candidateEndUtc,
        int $bufferMinutes
    ): bool {
        $appointments = $this->getAppointmentsForLocalDate(
            $doctorProfileId,
            $date,
            $timezone,
            $bufferMinutes,
            $deadline
        );
        $deadline?->assertActive();

        return !$this->hasAppointmentConflict(
            $candidateStartUtc,
            $candidateEndUtc,
            $appointments,
            $bufferMinutes
        );
    }


    /**
     * Generate available appointment slots for a doctor and local date.
     *
     * This method is read-only. It does not reserve or create appointments.
     */
    public function getAvailableSlots(
        int $doctorProfileId,
        string $date,
        ?DateTimeImmutable $nowUtc = null,
        ?AgentExecutionDeadline $deadline = null
    ): array {
        $deadline?->assertActive();
        if ($doctorProfileId <= 0) {
            throw new InvalidArgumentException(
                'Invalid doctor profile ID.'
            );
        }

        // 1. Retrieve doctor availability settings.
        $settings = $this->settingModel
            ->findByDoctorProfileId($doctorProfileId);
        $deadline?->assertActive();

        if ($settings === null) {
            throw new DomainException(
                'This doctor has not set up appointment times yet. '
                . 'Please choose another doctor or check back later.'
            );
        }

        $timezoneName = $settings['timezone'] ?? null;

        if (!is_string($timezoneName) || trim($timezoneName) === '') {
            throw new DomainException(
                'Doctor availability timezone is not configured.'
            );
        }

        $timezone = $this->createTimezone($timezoneName);

        // 2. Validate the requested local date.
        $localDate = $this->validateLocalDate($date, $timezone);

        $appointmentDuration = filter_var(
            $settings['appointment_duration_minutes'] ?? null,
            FILTER_VALIDATE_INT
        );

        $bufferMinutes = filter_var(
            $settings['buffer_minutes'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $appointmentDuration === false
            || $appointmentDuration < 5
            || $appointmentDuration > 240
        ) {
            throw new DomainException(
                'Invalid doctor appointment duration configuration.'
            );
        }

        if (
            $bufferMinutes === false
            || $bufferMinutes < 0
            || $bufferMinutes > 1440
        ) {
            throw new DomainException(
                'Invalid doctor appointment buffer configuration.'
            );
        }

        $result = [
            'doctor_profile_id' => $doctorProfileId,
            'date' => $date,
            'timezone' => $timezoneName,
            'appointment_duration_minutes' => $appointmentDuration,
            'buffer_minutes' => $bufferMinutes,
            'slots' => [],
        ];

        // 3. Inactive availability settings produce no slots.
        if ((int) ($settings['is_active'] ?? 0) !== 1) {
            return $result;
        }

        // 4. Retrieve weekly schedules applicable to this date.
        $dayOfWeek = (int) $localDate->format('w');
        $weeklyPeriods = $this->weeklyModel
            ->findApplicableByDoctorAndDate(
                $doctorProfileId,
                $dayOfWeek,
                $date
            );
        $deadline?->assertActive();

        // 5. Retrieve exceptions for this date.
        $exceptions = $this->exceptionModel
            ->findByDoctorAndDate(
                $doctorProfileId,
                $date
            );
        $deadline?->assertActive();

        // 6. Resolve the effective local working intervals.
        $intervals = $this->resolveEffectiveIntervals(
            $date,
            $timezone,
            $weeklyPeriods,
            $exceptions
        );

        if ($intervals === []) {
            return $result;
        }

        // 7. Retrieve existing blocking appointments.
        $appointments = $this->getAppointmentsForLocalDate(
            $doctorProfileId,
            $date,
            $timezone,
            $bufferMinutes
        );

        $utcTimezone = new DateTimeZone('UTC');

        $nowUtc = ($nowUtc ?? new DateTimeImmutable('now', $utcTimezone))
            ->setTimezone($utcTimezone);

        $durationSeconds = $appointmentDuration * 60;
        $bufferSeconds = $bufferMinutes * 60;
        $stepSeconds = $durationSeconds + $bufferSeconds;

        // 8. Generate candidate slots.
        foreach ($intervals as $interval) {
            $intervalStart = $this->timeToSeconds(
                $interval['start_time']
            );

            $intervalEnd = $this->timeToSeconds(
                $interval['end_time']
            );

            for (
                $candidateStart = $intervalStart;
                $candidateStart + $durationSeconds <= $intervalEnd;
                $candidateStart += $stepSeconds
            ) {
                $candidateEnd = $candidateStart + $durationSeconds;

                $localStartTime = $this->secondsToTime(
                    $candidateStart
                );

                $localEndTime = $this->secondsToTime(
                    $candidateEnd
                );

                try {
                    // Convert the candidate's local start time to UTC.
                    $candidateStartUtc = $this->convertLocalDateTimeToUtc(
                        $date,
                        $localStartTime,
                        $timezone
                    );

                    // Appointment duration represents elapsed time, not wall-clock time.
                    // Therefore, calculate the end using UTC.
                    $candidateEndUtc = $candidateStartUtc->modify(
                        "+{$durationSeconds} seconds"
                    );

                    // Convert the calculated end back into the doctor's timezone.
                    $localStart = $this->convertUtcToLocal(
                        $candidateStartUtc,
                        $timezone
                    );

                    $localEnd = $this->convertUtcToLocal(
                        $candidateEndUtc,
                        $timezone
                    );

                    // Do not generate appointments extending into another local date.
                    if (
                        $localEnd->format('Y-m-d') !== $date
                    ) {
                        continue;
                    }

                    $localEndSeconds = $this->timeToSeconds(
                        $localEnd->format('H:i:s')
                    );

                    // Ensure the complete appointment fits inside the working interval.
                    if (
                        $localEndSeconds > $intervalEnd
                        || $localEndSeconds <= $candidateStart
                    ) {
                        continue;
                    }
                } catch (InvalidArgumentException $e) {
                    // Skip nonexistent or ambiguous DST start times.
                    continue;
                }

                // Ignore slots that have already started.
                if ($candidateStartUtc <= $nowUtc) {
                    continue;
                }

                // 10. Check existing appointment conflicts.
                if ($this->hasAppointmentConflict(
                    $candidateStartUtc,
                    $candidateEndUtc,
                    $appointments,
                    $bufferMinutes
                )) {
                    continue;
                }

                $localStart = $this->convertUtcToLocal(
                    $candidateStartUtc,
                    $timezone
                );

                $localEnd = $this->convertUtcToLocal(
                    $candidateEndUtc,
                    $timezone
                );

                $result['slots'][] = [
                    'local_start_at' => $localStart->format(
                        'Y-m-d\TH:i:sP'
                    ),
                    'local_end_at' => $localEnd->format(
                        'Y-m-d\TH:i:sP'
                    ),
                    'start_at_utc' => $candidateStartUtc->format(
                        'Y-m-d\TH:i:s\Z'
                    ),
                    'end_at_utc' => $candidateEndUtc->format(
                        'Y-m-d\TH:i:s\Z'
                    ),
                ];
            }
        }

        return $result;
    }

    
}