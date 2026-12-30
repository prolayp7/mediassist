<?php

namespace App\Services;

use App\Models\{DoctorAvailabilitySettingModel,DoctorWeeklyAvailabilityModel,DoctorAvailabilityExceptionModel,DoctorProfileModel};
use App\Services\{AuthorizationService,AuditLogService};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use App\Exceptions\{AuthorizationException,ResourceNotFoundException};
use Throwable;

class DoctorAvailabilityService
{
    private BaseConnection $db;

    private DoctorAvailabilitySettingModel $settingModel;
    private DoctorWeeklyAvailabilityModel $weeklyModel;
    private DoctorAvailabilityExceptionModel $exceptionModel;
    private DoctorProfileModel $doctorProfileModel;
    private AuthorizationService $authorizationService;
    private AuditLogService $auditLogService;

    public function __construct(
        ?BaseConnection $db = null,
        ?DoctorAvailabilitySettingModel $settingModel = null,
        ?DoctorWeeklyAvailabilityModel $weeklyModel = null,
        ?DoctorAvailabilityExceptionModel $exceptionModel = null,
        ?DoctorProfileModel $doctorProfileModel = null,
        ?AuthorizationService $authorizationService = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->settingModel =
            $settingModel ?? new DoctorAvailabilitySettingModel($this->db);

        $this->weeklyModel =
            $weeklyModel ?? new DoctorWeeklyAvailabilityModel($this->db);

        $this->exceptionModel =
            $exceptionModel ?? new DoctorAvailabilityExceptionModel($this->db);

        $this->doctorProfileModel =
            $doctorProfileModel ?? new DoctorProfileModel($this->db);

        $this->authorizationService =
            $authorizationService ?? new AuthorizationService();

        $this->auditLogService = 
        $auditLogService ?? new AuditLogService(null, $this->db);
    }

    /**
     * Ensure the actor can manage the requested doctor's availability.
     *
     * Access is granted to:
     * - The doctor who owns the profile.
     * - An administrator with doctor.availability.manage permission.
     * - A super-admin through the existing permission bypass.
     */
    private function assertCanManageDoctorAvailability(
        int $doctorProfileId,
        int $actorUserId
    ): array {
        if ($doctorProfileId <= 0 || $actorUserId <= 0) {
            throw new InvalidArgumentException(
                'Invalid doctor profile or user ID.'
            );
        }

        $doctor = $this->doctorProfileModel->find($doctorProfileId);

        if ($doctor === null) {
            throw new ResourceNotFoundException(
                'Doctor profile not found.'
            );
        }

        // The profile owner can manage their own availability.
        if ((int) $doctor['user_id'] === $actorUserId) {
            return $doctor;
        }

        // Administrative access requires an explicit permission.
        if (
            $this->authorizationService->hasPermission(
                $actorUserId,
                'doctor.availability.manage'
            )
        ) {
            return $doctor;
        }

        throw new AuthorizationException(
            'You are not authorized to manage this doctor availability.'
        );
    }
    

    /**
     * Validate an IANA timezone.
     */
    private function validateTimezone(string $timezone): string
    {
        $timezone = trim($timezone);

        if ($timezone === '') {
            throw new InvalidArgumentException(
                'Timezone is required.'
            );
        }

        try {
            new DateTimeZone($timezone);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                'Invalid timezone.'
            );
        }

        return $timezone;
    }

    /**
     * Validate an integer within a specified range.
     */
    private function validateInteger(
        mixed $value,
        string $field,
        int $minimum,
        int $maximum
    ): int {
        if (
            !is_int($value)
            && !(is_string($value) && ctype_digit($value))
        ) {
            throw new InvalidArgumentException(
                "{$field} must be an integer."
            );
        }

        $value = (int) $value;

        if ($value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException(
                "{$field} must be between {$minimum} and {$maximum}."
            );
        }

        return $value;
    }

    /**
     * Normalize and validate a time value.
     */
    private function validateTime(
        mixed $value,
        string $field
    ): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException(
                "{$field} must be a valid time."
            );
        }

        $value = trim($value);

        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value)) {
            throw new InvalidArgumentException(
                "{$field} must use HH:MM or HH:MM:SS format."
            );
        }

        return strlen($value) === 5
            ? $value . ':00'
            : $value;
    }

    /**
     * Validate a calendar date.
     */
    private function validateDate(
        mixed $value,
        string $field
    ): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException(
                "{$field} must be a valid date."
            );
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value
        );

        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date === false
            || ($errors !== false && (
                $errors['warning_count'] > 0
                || $errors['error_count'] > 0
            ))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new InvalidArgumentException(
                "{$field} must use YYYY-MM-DD format."
            );
        }

        return $value;
    }

    /**
     * Save or update a doctor's availability settings.
     */
    public function saveSettings(
        int $doctorProfileId,
        int $actorUserId,
        array $data
    ): array {
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        $timezone = $this->validateTimezone(
            $data['timezone'] ?? ''
        );

        $duration = $this->validateInteger(
            $data['appointment_duration_minutes'] ?? null,
            'Appointment duration',
            5,
            240
        );

        $buffer = $this->validateInteger(
            $data['buffer_minutes'] ?? 0,
            'Buffer minutes',
            0,
            1440
        );

        $isActive = $data['is_active'] ?? true;

        if (!is_bool($isActive) && !in_array($isActive, [0, 1], true)) {
            throw new InvalidArgumentException(
                'is_active must be a boolean value.'
            );
        }

        $settings = [
            'doctor_profile_id' => $doctorProfileId,
            'timezone' => $timezone,
            'appointment_duration_minutes' => $duration,
            'buffer_minutes' => $buffer,
            'is_active' => (int) $isActive,
        ];

        $this->executeAvailabilityTransaction(
            $doctorProfileId,
            function () use (
                $doctorProfileId,
                $actorUserId,
                $settings
            ): void {
                $existing = $this->settingModel
                    ->findByDoctorProfileId($doctorProfileId);

                $oldValues = [];

                if ($existing !== null) {
                    $oldValues = [
                        'timezone' => $existing['timezone'],
                        'appointment_duration_minutes' =>
                            (int) $existing['appointment_duration_minutes'],
                        'buffer_minutes' => (int) $existing['buffer_minutes'],
                        'is_active' => (int) $existing['is_active'],
                    ];

                    if (
                        $this->settingModel->update(
                            $existing['id'],
                            $settings
                        ) === false
                    ) {
                        throw new RuntimeException(
                            'Unable to update doctor availability settings.'
                        );
                    }
                } else {
                    if ($this->settingModel->insert($settings) === false) {
                        throw new RuntimeException(
                            'Unable to create doctor availability settings.'
                        );
                    }
                }

                $newValues = [
                    'timezone' => $settings['timezone'],
                    'appointment_duration_minutes' =>
                        $settings['appointment_duration_minutes'],
                    'buffer_minutes' => $settings['buffer_minutes'],
                    'is_active' => $settings['is_active'],
                ];

                // Audit must be written before the transaction commits.
                $this->auditLogService->record(
                    $actorUserId,
                    'doctor_availability.settings_updated',
                    'doctor_availability_settings',
                    $doctorProfileId,
                    $oldValues,
                    $newValues,
                    [
                        'operation' => $existing !== null ? 'update' : 'create',
                    ]
                );
            }
        );

        return $this->settingModel
            ->findByDoctorProfileId($doctorProfileId);
    }

    /**
     * Get a doctor's availability settings.
     */
    public function getSettings(
        int $doctorProfileId,
        int $actorUserId
    ): ?array {
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        return $this->settingModel
            ->findByDoctorProfileId($doctorProfileId);
    }

    /**
     * Check whether two date ranges overlap.
     *
     * A null start means no lower date boundary.
     * A null end means no upper date boundary.
     */
    private function dateRangesOverlap(
        ?string $firstStart,
        ?string $firstEnd,
        ?string $secondStart,
        ?string $secondEnd
    ): bool {
        $firstStart ??= '0000-01-01';
        $secondStart ??= '0000-01-01';

        $firstEnd ??= '9999-12-31';
        $secondEnd ??= '9999-12-31';

        return $firstStart <= $secondEnd
            && $secondStart <= $firstEnd;
    }

    /**
     * Validate weekly schedule periods.
     */
    private function validateWeeklyPeriods(array $periods): array
    {
        $validated = [];

        foreach ($periods as $period) {
            if (!is_array($period)) {
                throw new InvalidArgumentException(
                    'Each weekly availability period must be an object.'
                );
            }

            $day = $this->validateInteger(
                $period['day_of_week'] ?? null,
                'Day of week',
                0,
                6
            );

            $start = $this->validateTime(
                $period['start_time'] ?? null,
                'Start time'
            );

            $end = $this->validateTime(
                $period['end_time'] ?? null,
                'End time'
            );

            if ($start >= $end) {
                throw new InvalidArgumentException(
                    'Availability start time must be earlier than end time.'
                );
            }

            $effectiveFrom = isset($period['effective_from'])
                && $period['effective_from'] !== ''
                    ? $this->validateDate(
                        $period['effective_from'],
                        'Effective from'
                    )
                    : null;

            $effectiveUntil = isset($period['effective_until'])
                && $period['effective_until'] !== ''
                    ? $this->validateDate(
                        $period['effective_until'],
                        'Effective until'
                    )
                    : null;

            if (
                $effectiveFrom !== null
                && $effectiveUntil !== null
                && $effectiveFrom > $effectiveUntil
            ) {
                throw new InvalidArgumentException(
                    'Effective from cannot be later than effective until.'
                );
            }

            $validated[] = [
                'day_of_week' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'effective_from' => $effectiveFrom,
                'effective_until' => $effectiveUntil,
                'is_active' => 1,
            ];
        }

        $this->assertNoWeeklyOverlaps($validated);

        return $validated;
    }

    /**
     * Prevent overlapping weekly periods for the same weekday
     * when their effective date ranges overlap.
     */
    private function assertNoWeeklyOverlaps(array $periods): void
    {
        $count = count($periods);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $first = $periods[$i];
                $second = $periods[$j];

                if ($first['day_of_week'] !== $second['day_of_week']) {
                    continue;
                }

                if (
                    !$this->dateRangesOverlap(
                        $first['effective_from'],
                        $first['effective_until'],
                        $second['effective_from'],
                        $second['effective_until']
                    )
                ) {
                    continue;
                }

                if (
                    $first['start_time'] < $second['end_time']
                    && $second['start_time'] < $first['end_time']
                ) {
                    throw new DomainException(
                        'Weekly availability periods cannot overlap.'
                    );
                }
            }
        }
    }

    /**
     * Replace all weekly availability periods for a doctor.
     *
     * An empty array clears the weekly schedule.
     */
    public function replaceWeeklyAvailability(
        int $doctorProfileId,
        int $actorUserId,
        array $periods
    ): array {
        // Verify that the actor can manage this doctor's availability.
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        // Validate and normalize the submitted weekly periods.
        $validatedPeriods = $this->validateWeeklyPeriods($periods);

        // Perform the replacement within a transaction and doctor-row lock.
        $this->executeAvailabilityTransaction(
            $doctorProfileId,
            function () use (
                $doctorProfileId,
                $actorUserId,
                $validatedPeriods
            ): void {
                // Capture the previous schedule before deleting it.
                $existingPeriods = $this->weeklyModel
                    ->where('doctor_profile_id', $doctorProfileId)
                    ->findAll();

                $auditFields = [
                    'day_of_week',
                    'start_time',
                    'end_time',
                    'effective_from',
                    'effective_until',
                    'is_active',
                ];

                $oldValues = $this->prepareAvailabilityAuditSnapshot(
                    $existingPeriods,
                    $auditFields
                );

                // Validate against existing additional-opening exceptions.
                $this->assertWeeklyPeriodsDoNotOverlapOpenExceptions(
                    $doctorProfileId,
                    $validatedPeriods
                );

                // Delete existing weekly periods.
                if (
                    $this->weeklyModel
                        ->where('doctor_profile_id', $doctorProfileId)
                        ->delete() === false
                ) {
                    throw new RuntimeException(
                        'Unable to remove existing weekly availability.'
                    );
                }

                // Insert replacement periods.
                foreach ($validatedPeriods as $period) {
                    $period['doctor_profile_id'] = $doctorProfileId;

                    if ($this->weeklyModel->insert($period) === false) {
                        throw new RuntimeException(
                            'Unable to save weekly availability.'
                        );
                    }
                }

                $newValues = $this->prepareAvailabilityAuditSnapshot(
                    $validatedPeriods,
                    $auditFields
                );

                // Record the entire schedule replacement as one audit event.
                $this->auditLogService->record(
                    $actorUserId,
                    'doctor_availability.weekly_replaced',
                    'doctor_weekly_availability',
                    $doctorProfileId,
                    $oldValues,
                    $newValues,
                    [
                        'old_period_count' => count($oldValues),
                        'new_period_count' => count($newValues),
                    ]
                );
            }
        );

        // Return the newly saved active weekly availability.
        return $this->weeklyModel
            ->findActiveByDoctorProfileId($doctorProfileId);
    }



    /**
     * Get weekly availability for a doctor.
     */
    public function getWeeklyAvailability(
        int $doctorProfileId,
        int $actorUserId
    ): array {
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        return $this->weeklyModel
            ->findActiveByDoctorProfileId($doctorProfileId);
    }


    /**
     * Validate date-specific availability exceptions.
     *
     * Supported:
     * - Full-day closure: closed, with null start/end.
     * - Partial closure: closed, with start/end.
     * - Additional opening: open, with start/end.
     */
    private function validateExceptions(array $exceptions): array
    {
        $validated = [];

        foreach ($exceptions as $exception) {
            if (!is_array($exception)) {
                throw new InvalidArgumentException(
                    'Each availability exception must be an object.'
                );
            }

            $date = $this->validateDate(
                $exception['exception_date'] ?? null,
                'Exception date'
            );

            $type = $exception['exception_type'] ?? null;

            if (!is_string($type)) {
                throw new InvalidArgumentException(
                    'Exception type must be a string.'
                );
            }

            $type = strtolower(trim($type));

            if (!in_array($type, ['open', 'closed'], true)) {
                throw new InvalidArgumentException(
                    'Exception type must be open or closed.'
                );
            }

            $start = $exception['start_time'] ?? null;
            $end = $exception['end_time'] ?? null;

            $isFullDayClosure = (
                $type === 'closed'
                && ($start === null || $start === '')
                && ($end === null || $end === '')
            );

            if ($isFullDayClosure) {
                $start = null;
                $end = null;
            } else {
                if (
                    $start === null || $start === ''
                    || $end === null || $end === ''
                ) {
                    throw new InvalidArgumentException(
                        'Both start_time and end_time are required for partial exceptions.'
                    );
                }

                $start = $this->validateTime(
                    $start,
                    'Exception start time'
                );

                $end = $this->validateTime(
                    $end,
                    'Exception end time'
                );

                if ($start >= $end) {
                    throw new InvalidArgumentException(
                        'Exception start time must be earlier than end time.'
                    );
                }
            }

            $reason = $exception['reason'] ?? null;

            if ($reason !== null) {
                if (!is_string($reason)) {
                    throw new InvalidArgumentException(
                        'Exception reason must be a string.'
                    );
                }

                $reason = trim($reason);

                if (mb_strlen($reason) > 255) {
                    throw new InvalidArgumentException(
                        'Exception reason cannot exceed 255 characters.'
                    );
                }

                $reason = $reason === '' ? null : $reason;
            }

            $validated[] = [
                'exception_date' => $date,
                'exception_type' => $type,
                'start_time' => $start,
                'end_time' => $end,
                'reason' => $reason,
            ];
        }

        return $validated;
    }


    /**
     * Prevent overlapping exceptions on the same date.
     */
    private function assertNoExceptionOverlaps(array $exceptions): void
    {
        $count = count($exceptions);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $first = $exceptions[$i];
                $second = $exceptions[$j];

                if (
                    $first['exception_date']
                    !== $second['exception_date']
                ) {
                    continue;
                }

                // Full-day closure cannot coexist with another exception.
                if (
                    $first['start_time'] === null
                    || $second['start_time'] === null
                ) {
                    throw new DomainException(
                        'A full-day closure cannot coexist with other exceptions on the same date.'
                    );
                }

                $overlaps = (
                    $first['start_time'] < $second['end_time']
                    && $second['start_time'] < $first['end_time']
                );

                if ($overlaps) {
                    throw new DomainException(
                        'Availability exceptions cannot overlap on the same date.'
                    );
                }
            }
        }
    }


    /**
     * Prevent additional opening periods from overlapping
     * normal weekly availability.
     */
    private function assertOpenExceptionsDoNotOverlapWeekly(
        int $doctorProfileId,
        array $exceptions
    ): void {
        foreach ($exceptions as $exception) {
            if ($exception['exception_type'] !== 'open') {
                continue;
            }

            $date = new DateTimeImmutable(
                $exception['exception_date'],
                new DateTimeZone('UTC')
            );

            // PHP: Monday = 1, Sunday = 7.
            // Database: Sunday = 0, Monday = 1, ..., Saturday = 6.
            $dayOfWeek = (int) $date->format('w');

            $weeklyPeriods = $this->weeklyModel
                ->findApplicableByDoctorAndDate(
                    $doctorProfileId,
                    $dayOfWeek,
                    $exception['exception_date']
                );

            foreach ($weeklyPeriods as $weeklyPeriod) {
                $overlaps = (
                    $exception['start_time'] < $weeklyPeriod['end_time']
                    && $weeklyPeriod['start_time'] < $exception['end_time']
                );

                if ($overlaps) {
                    throw new DomainException(
                        'Additional opening hours cannot overlap existing weekly availability.'
                    );
                }
            }
        }
    }


    /**
     * Replace all availability exceptions for a particular date.
     *
     * Examples:
     *
     * Full-day closure:
     * [
     *     [
     *         'exception_date' => '2027-01-15',
     *         'exception_type' => 'closed',
     *         'start_time' => null,
     *         'end_time' => null,
     *         'reason' => 'Personal leave',
     *     ]
     * ]
     *
     * Partial closure:
     * [
     *     [
     *         'exception_date' => '2027-01-15',
     *         'exception_type' => 'closed',
     *         'start_time' => '12:00',
     *         'end_time' => '14:00',
     *         'reason' => 'Lunch break extension',
     *     ]
     * ]
     *
     * Additional opening:
     * [
     *     [
     *         'exception_date' => '2027-01-15',
     *         'exception_type' => 'open',
     *         'start_time' => '18:00',
     *         'end_time' => '20:00',
     *         'reason' => 'Special evening consultation',
     *     ]
     * ]
     */
    public function replaceDateExceptions(
        int $doctorProfileId,
        int $actorUserId,
        string $exceptionDate,
        array $exceptions
    ): array {
        // Verify authorization.
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        // Validate the requested date.
        $exceptionDate = $this->validateDate(
            $exceptionDate,
            'Exception date'
        );

        if (count($exceptions) > 50) {
            throw new InvalidArgumentException(
                'A maximum of 50 exceptions can be configured for one date.'
            );
        }

        // Validate and normalize exception data.
        $validated = $this->validateExceptions($exceptions);

        // Every exception must belong to the requested date.
        foreach ($validated as $exception) {
            if ($exception['exception_date'] !== $exceptionDate) {
                throw new InvalidArgumentException(
                    'All exceptions must belong to the requested date.'
                );
            }
        }

        // Execute all database-dependent validation and mutations
        // under the same doctor-profile lock.
        $this->executeAvailabilityTransaction(
            $doctorProfileId,
            function () use (
                $doctorProfileId,
                $actorUserId,
                $exceptionDate,
                $validated
            ): void {
                // Validate that exceptions do not overlap each other.
                $this->assertNoExceptionOverlaps($validated);

                // Validate additional openings against weekly availability.
                $this->assertOpenExceptionsDoNotOverlapWeekly(
                    $doctorProfileId,
                    $validated
                );

                // Capture existing exceptions before replacement.
                $existingExceptions = $this->exceptionModel
                    ->findByDoctorAndDate(
                        $doctorProfileId,
                        $exceptionDate
                    );

                $auditFields = [
                    'exception_date',
                    'exception_type',
                    'start_time',
                    'end_time',
                    'reason',
                ];

                $oldValues = $this->prepareAvailabilityAuditSnapshot(
                    $existingExceptions,
                    $auditFields
                );

                // Delete existing exceptions for this date.
                $deleted = $this->exceptionModel
                    ->where('doctor_profile_id', $doctorProfileId)
                    ->where('exception_date', $exceptionDate)
                    ->delete();

                if ($deleted === false) {
                    throw new RuntimeException(
                        'Unable to remove existing availability exceptions.'
                    );
                }

                // Insert replacement exceptions.
                foreach ($validated as $exception) {
                    $exception['doctor_profile_id'] = $doctorProfileId;

                    if ($this->exceptionModel->insert($exception) === false) {
                        throw new RuntimeException(
                            'Unable to save availability exception.'
                        );
                    }
                }

                $newValues = $this->prepareAvailabilityAuditSnapshot(
                    $validated,
                    $auditFields
                );

                // Record the replacement before transaction commit.
                $this->auditLogService->record(
                    $actorUserId,
                    'doctor_availability.exceptions_replaced',
                    'doctor_availability_exceptions',
                    $doctorProfileId,
                    $oldValues,
                    $newValues,
                    [
                        'exception_date' => $exceptionDate,
                        'old_exception_count' => count($oldValues),
                        'new_exception_count' => count($newValues),
                    ]
                );
            }
        );

        // Return the saved exceptions.
        return $this->exceptionModel->findByDoctorAndDate(
            $doctorProfileId,
            $exceptionDate
        );
    }


    /**
     * Get availability exceptions for a doctor on a specific date.
     */
    public function getDateExceptions(
        int $doctorProfileId,
        int $actorUserId,
        string $exceptionDate
    ): array {
        $this->assertCanManageDoctorAvailability(
            $doctorProfileId,
            $actorUserId
        );

        $exceptionDate = $this->validateDate(
            $exceptionDate,
            'Exception date'
        );

        return $this->exceptionModel
            ->findByDoctorAndDate(
                $doctorProfileId,
                $exceptionDate
            );
    }


    /**
     * Lock a doctor profile for availability modifications.
     *
     * All availability mutations must acquire this lock first.
     * Consider two requests arriving simultaneously:
     *   - Request A tries to replace weekly availability.
     *   - Request B tries to add an additional opening exception.
     *  Both requests must lock the same doctor profile before modifying availability.

     * Request B will wait until Request A commits or rolls back. This prevents both requests from validating against outdated availability data.
     */
    private function lockDoctorForAvailability(
        int $doctorProfileId
    ): array {
        $query = $this->db->query(
            'SELECT id, user_id
            FROM doctor_profiles
            WHERE id = ?
            FOR UPDATE',
            [$doctorProfileId]
        );

        if ($query === false) {
            throw new RuntimeException(
                'Unable to lock doctor availability record.'
            );
        }

        if ($query->getNumRows() !== 1) {
            throw new ResourceNotFoundException(
                'Doctor profile not found.'
            );
        }

        return $query->getRowArray();
    }


    /**
     * Execute an availability mutation with doctor-row locking,
     * transaction recovery, and bounded deadlock retries.
     */
    private function executeAvailabilityTransaction(
        int $doctorProfileId,
        callable $callback
    ): mixed {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $transactionStarted = false;

            try {
                if ($this->db->transBegin() === false) {
                    throw new RuntimeException(
                        'Unable to start availability transaction.'
                    );
                }

                $transactionStarted = true;

                // Serialize all availability mutations for this doctor.
                $this->lockDoctorForAvailability($doctorProfileId);

                // Execute the requested availability operation.
                $result = $callback();

                if ($this->db->transStatus() === false) {
                    throw new RuntimeException(
                        'Availability transaction failed.'
                    );
                }

                if ($this->db->transCommit() === false) {
                    throw new RuntimeException(
                        'Unable to commit availability transaction.'
                    );
                }

                return $result;

            } catch (Throwable $e) {
                // Preserve the original database error before rollback.
                $databaseError = $this->db->error();

                $databaseErrorCode = (int) (
                    $databaseError['code'] ?? 0
                );

                $exceptionCode = (int) $e->getCode();

                $retryableCodes = [1213, 1205];

                $shouldRetry = (
                    in_array($databaseErrorCode, $retryableCodes, true)
                    || in_array($exceptionCode, $retryableCodes, true)
                );

                // Roll back the failed transaction.
                if ($transactionStarted) {
                    try {
                        $this->db->transRollback();
                    } catch (Throwable $rollbackException) {
                        log_message(
                            'error',
                            'Availability transaction rollback failed: {message}',
                            [
                                'message' => $rollbackException->getMessage(),
                            ]
                        );
                    }
                }

                // Reset transaction status before another attempt.
                $this->db->resetTransStatus();

                // Do not retry ordinary application or validation errors.
                if (!$shouldRetry || $attempt === $maxAttempts) {
                    throw $e;
                }

                log_message(
                    'warning',
                    'Retrying availability transaction after MySQL concurrency error.',
                    [
                        'doctor_profile_id' => $doctorProfileId,
                        'attempt' => $attempt,
                        'mysql_error_code' => $databaseErrorCode,
                    ]
                );

                // Bounded backoff: 100ms, then 200ms.
                usleep(100000 * $attempt);
            }
        }

        throw new RuntimeException(
            'Availability transaction failed after maximum retry attempts.'
        );
    }



    /**
     * Ensure new weekly periods do not overlap existing additional openings.
     */
    private function assertWeeklyPeriodsDoNotOverlapOpenExceptions(
        int $doctorProfileId,
        array $weeklyPeriods
    ): void {
        $exceptions = $this->db->table('doctor_availability_exceptions')
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('exception_type', 'open')
            ->get()
            ->getResultArray();

        foreach ($exceptions as $exception) {
            $date = new DateTimeImmutable(
                $exception['exception_date'],
                new DateTimeZone('UTC')
            );

            $dayOfWeek = (int) $date->format('w');

            foreach ($weeklyPeriods as $period) {
                if ($period['day_of_week'] !== $dayOfWeek) {
                    continue;
                }

                if (
                    $period['effective_from'] !== null
                    && $exception['exception_date'] < $period['effective_from']
                ) {
                    continue;
                }

                if (
                    $period['effective_until'] !== null
                    && $exception['exception_date'] > $period['effective_until']
                ) {
                    continue;
                }

                $overlaps = (
                    $period['start_time'] < $exception['end_time']
                    && $exception['start_time'] < $period['end_time']
                );

                if ($overlaps) {
                    throw new DomainException(
                        'Weekly availability cannot overlap an existing additional opening.'
                    );
                }
            }
        }
    }


    /**
     * Remove database-generated fields from availability audit snapshots.
     */
    private function prepareAvailabilityAuditSnapshot(
        array $records,
        array $fields
    ): array {
        $snapshot = [];

        foreach ($records as $record) {
            $item = [];

            foreach ($fields as $field) {
                $item[$field] = $record[$field] ?? null;
            }

            $snapshot[] = $item;
        }

        return $snapshot;
    }

}