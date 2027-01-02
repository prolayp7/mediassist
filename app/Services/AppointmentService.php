<?php

namespace App\Services;

use App\Models\{AppointmentModel,PatientProfileModel,DoctorProfileModel,UserModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use App\Exceptions\IdempotencyConflictException;
use App\Services\Agent\AgentExecutionDeadline;

class AppointmentService
{
    private BaseConnection $db;

    private AppointmentModel $appointmentModel;
    private PatientProfileModel $patientProfileModel;
    private DoctorProfileModel $doctorProfileModel;
    private UserModel $userModel;

    private AuthorizationService $authorizationService;
    private AuditLogService $auditLogService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AppointmentModel $appointmentModel = null,
        ?PatientProfileModel $patientProfileModel = null,
        ?DoctorProfileModel $doctorProfileModel = null,
        ?UserModel $userModel = null,
        ?AuthorizationService $authorizationService = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->appointmentModel =
            $appointmentModel ?? new AppointmentModel($this->db);

        $this->patientProfileModel =
            $patientProfileModel ?? new PatientProfileModel($this->db);

        $this->doctorProfileModel =
            $doctorProfileModel ?? new DoctorProfileModel($this->db);

        $this->userModel =
            $userModel ?? new UserModel($this->db);

        $this->authorizationService =
            $authorizationService ?? new AuthorizationService();

        $this->auditLogService =$auditLogService ?? new AuditLogService(
            null,
            $this->db
        );
    }

    /**
     * Create an appointment for the authenticated patient.
     */
    public function createAppointment(
    int $actorUserId,
    array $data,
    array $context = []
): array {
    if ($actorUserId <= 0) {
        throw new InvalidArgumentException(
            'A valid authenticated user ID is required.'
        );
    }

    if (!$this->authorizationService->hasRole(
        $actorUserId,
        'patient'
    )) {
        throw new DomainException(
            'Only patients can book appointments.'
        );
    }

    $allowedFields = [
        'doctor_profile_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'timezone',
        'consultation_mode',
        'reason_for_visit',
        'idempotency_key',
    ];

    $this->assertAllowedFields($data, $allowedFields);

    $patient = $this->patientProfileModel
        ->findByUserId($actorUserId);

    if ($patient === null) {
        throw new RuntimeException(
            'Patient profile not found.'
        );
    }

    $patientUser = $this->userModel->find($actorUserId);

    if (
        $patientUser === null
        || $patientUser['status'] !== 'active'
    ) {
        throw new DomainException(
            'Patient account is not active.'
        );
    }

    $doctorProfileId = $data['doctor_profile_id'] ?? null;

    if (
        !is_int($doctorProfileId)
        || $doctorProfileId <= 0
    ) {
        throw new InvalidArgumentException(
            'A valid doctor profile ID is required.'
        );
    }

    $doctor = $this->doctorProfileModel->find(
        $doctorProfileId
    );

    if (
        $doctor === null
        || $doctor['verification_status'] !== 'verified'
    ) {
        throw new DomainException(
            'The selected doctor is not available for appointments.'
        );
    }

    $doctorUser = $this->userModel->find(
        (int) $doctor['user_id']
    );

    if (
        $doctorUser === null
        || $doctorUser['status'] !== 'active'
    ) {
        throw new DomainException(
            'The selected doctor account is not active.'
        );
    }

    $startAt = $this->normalizeUtcDateTime(
        $data['scheduled_start_at'] ?? null
    );

    $endAt = $this->normalizeUtcDateTime(
        $data['scheduled_end_at'] ?? null
    );

    if ($endAt <= $startAt) {
        throw new InvalidArgumentException(
            'Appointment end time must be after start time.'
        );
    }

    if (
        $startAt <= new DateTimeImmutable(
            'now',
            new DateTimeZone('UTC')
        )
    ) {
        throw new InvalidArgumentException(
            'Appointment must be scheduled in the future.'
        );
    }

    // Prevent unreasonable appointment durations.
    $duration = $endAt->getTimestamp() - $startAt->getTimestamp();

    if ($duration < 5 * 60 || $duration > 4 * 60 * 60) {
        throw new InvalidArgumentException(
            'Appointment duration must be between 5 minutes and 4 hours.'
        );
    }

    $timezone = $data['timezone'] ?? 'UTC';

    if (!is_string($timezone)) {
        throw new InvalidArgumentException(
            'Timezone must be a valid string.'
        );
    }

    try {
        new DateTimeZone($timezone);
    } catch (Throwable) {
        throw new InvalidArgumentException(
            'Invalid appointment timezone.'
        );
    }

    $mode = $data['consultation_mode'] ?? 'in_person';

    if (
        !is_string($mode)
        || !in_array(
            $mode,
            [
                AppointmentModel::MODE_IN_PERSON,
                AppointmentModel::MODE_VIDEO,
            ],
            true
        )
    ) {
        throw new InvalidArgumentException(
            'Invalid consultation mode.'
        );
    }

    $reason = $data['reason_for_visit'] ?? null;

    if ($reason !== null) {
        if (!is_string($reason)) {
            throw new InvalidArgumentException(
                'Reason for visit must be a string or null.'
            );
        }

        $reason = trim($reason);

        if (mb_strlen($reason) > 2000) {
            throw new InvalidArgumentException(
                'Reason for visit cannot exceed 2000 characters.'
            );
        }

        if ($reason === '') {
            $reason = null;
        }
    }

    $idempotencyKey = $data['idempotency_key'] ?? null;

    if ($idempotencyKey !== null) {
        if (
            !is_string($idempotencyKey)
            || !preg_match(
                '/^[a-zA-Z0-9._:-]{16,100}$/',
                $idempotencyKey
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid idempotency key.'
            );
        }
    }

    // Prepare appointment data.
    $appointmentData = [
        'appointment_number' => $this->generateAppointmentNumber(),

        'patient_profile_id' => (int) $patient['id'],
        'doctor_profile_id' => $doctorProfileId,

        'scheduled_start_at' => $startAt->format('Y-m-d H:i:s'),
        'scheduled_end_at' => $endAt->format('Y-m-d H:i:s'),

        'timezone' => $timezone,

        'status' => AppointmentModel::STATUS_PENDING,

        'consultation_mode' => $mode,

        'reason_for_visit' => $reason,

        'created_by_user_id' => $actorUserId,
        'idempotency_key' => $idempotencyKey,
    ];

    /*
     * Transaction retry configuration.
     *
     * 1213 = MySQL deadlock
     * 1205 = MySQL lock wait timeout
     */
    $maxAttempts = 3;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $this->db->transBegin();

        try {
            /*
             * Always acquire locks in this order:
             *
             * 1. Doctor profile
             * 2. Patient profile
             */

            $lockedDoctor = $this->lockDoctorForBooking(
                $doctorProfileId
            );

            $lockedPatient = $this->lockPatientForBooking(
                (int) $patient['id'],
                $actorUserId
            );

            /*
             * Idempotency check.
             */
            if ($idempotencyKey !== null) {
                $existing = $this->appointmentModel
                    ->findByIdempotencyKey(
                        $idempotencyKey,
                        $actorUserId
                    );

                if ($existing !== null) {
                    if (!$this->isSameBookingRequest(
                        $existing,
                        $appointmentData
                    )) {
                        throw new IdempotencyConflictException(
                            'This idempotency key has already been used with different booking details.'
                        );
                    }

                    $this->commitOrFail();

                    return $this->formatAppointmentResponse(
                        $existing
                    );
                }
            }

            /*
             * Recheck availability while holding locks.
             */
            $this->assertDoctorHasNoOverlap(
                $doctorProfileId,
                $appointmentData['scheduled_start_at'],
                $appointmentData['scheduled_end_at']
            );

            $this->assertPatientHasNoOverlap(
                (int) $lockedPatient['id'],
                $appointmentData['scheduled_start_at'],
                $appointmentData['scheduled_end_at']
            );

            /*
             * Snapshot doctor's current consultation fee.
             */
            $appointmentData['consultation_fee'] = number_format(
                (float) $lockedDoctor['consultation_fee'],
                2,
                '.',
                ''
            );

            /*
             * Create appointment.
             */
            $appointmentId = $this->appointmentModel->insert(
                $appointmentData
            );

            if (!$appointmentId) {
                throw new RuntimeException(
                    'Unable to create appointment.'
                );
            }

            $appointmentId = (int) $appointmentId;

            /*
             * Record audit log inside the same transaction.
             */
            $this->recordAudit(
                $actorUserId,
                'appointment.created',
                $appointmentId,
                [],
                [
                    'appointment_number' =>
                        $appointmentData['appointment_number'],

                    'patient_profile_id' =>
                        $appointmentData['patient_profile_id'],

                    'doctor_profile_id' =>
                        $appointmentData['doctor_profile_id'],

                    'scheduled_start_at' =>
                        $appointmentData['scheduled_start_at'],

                    'scheduled_end_at' =>
                        $appointmentData['scheduled_end_at'],

                    'status' =>
                        AppointmentModel::STATUS_PENDING,
                ],
                $context
            );

            /*
             * Fetch appointment before committing.
             */
            $appointment = $this->appointmentModel->find(
                $appointmentId
            );

            if ($appointment === null) {
                throw new RuntimeException(
                    'Appointment was created but could not be retrieved.'
                );
            }

            /*
             * Commit transaction.
             */
            $this->commitOrFail();

            return $this->formatAppointmentResponse(
                $appointment
            );

        } catch (Throwable $e) {
            /*
             * Capture database error before rollback.
             */
            $dbError = $this->db->error();

            $databaseErrorCode = (int) (
                $dbError['code'] ?? $e->getCode()
            );

            /*
             * Roll back the failed transaction.
             */
            $this->db->transRollback();

            /*
             * Retry deadlocks and lock wait timeouts only.
             */
            $isRetryable = in_array(
                $databaseErrorCode,
                [1213, 1205],
                true
            );

            if ($isRetryable && $attempt < $maxAttempts) {
                $this->db->resetTransStatus();

                // Bounded backoff: 100ms, then 200ms.
                usleep(100000 * $attempt);

                continue;
            }

            /*
             * Recover concurrent idempotent requests.
             */
            if (
                $idempotencyKey !== null
                && $databaseErrorCode === 1062
            ) {
                $existing = $this->appointmentModel
                    ->findByIdempotencyKey(
                        $idempotencyKey,
                        $actorUserId
                    );

                if ($existing !== null) {
                    if (!$this->isSameBookingRequest(
                        $existing,
                        $appointmentData
                    )) {
                        throw new IdempotencyConflictException(
                            'This idempotency key has already been used with different booking details.'
                        );
                    }

                    return $this->formatAppointmentResponse(
                        $existing
                    );
                }
            }

            throw $e;
        }
    }

    throw new RuntimeException(
        'Unable to create appointment after multiple attempts.'
    );
}

    /**
     * Determine if an exception is a duplicate-key violation.
     */
    public function changeAppointmentStatus(
        int $appointmentId,
        int $actorUserId,
        string $newStatus,
        ?string $reason = null,
        array $context = []
    ): array {
        if ($appointmentId <= 0 || $actorUserId <= 0) {
            throw new InvalidArgumentException(
                'Valid appointment and user IDs are required.'
            );
        }

        if (!AppointmentModel::isValidStatus($newStatus)) {
            throw new InvalidArgumentException(
                'Invalid appointment status.'
            );
        }

        // Validate cancellation reason before starting the transaction.
        if ($reason !== null) {
            $reason = trim($reason);

            if (mb_strlen($reason) > 500) {
                throw new InvalidArgumentException(
                    'Cancellation reason cannot exceed 500 characters.'
                );
            }

            if ($reason === '') {
                $reason = null;
            }
        }

        if (
            $newStatus !== AppointmentModel::STATUS_CANCELLED
            && $reason !== null
        ) {
            throw new InvalidArgumentException(
                'A reason can only be provided when cancelling an appointment.'
            );
        }

        $this->db->transBegin();

        try {
            // 1. Lock the appointment row.
            $appointment = $this->lockAppointment($appointmentId);

            // 2. Recheck authorization using the locked appointment.
            $accessContext = $this->assertCanChangeAppointmentStatus(
                $appointment,
                $actorUserId,
                $newStatus
            );

            // 3. Read the latest status after acquiring the lock.
            $currentStatus = $appointment['status'];

            // 4. Validate the status transition.
            $this->assertStatusTransition(
                $appointment,
                $currentStatus,
                $newStatus
            );

            // 5. Prepare updates.
            $updates = [
                'status' => $newStatus,
            ];

            $now = gmdate('Y-m-d H:i:s');

            if ($newStatus === AppointmentModel::STATUS_CONFIRMED) {
                $updates['confirmed_at'] = $now;
            }

            if ($newStatus === AppointmentModel::STATUS_CANCELLED) {
                $updates['cancelled_at'] = $now;
                $updates['cancelled_by_user_id'] = $actorUserId;
                $updates['cancellation_reason'] = $reason;
            }

            if ($newStatus === AppointmentModel::STATUS_COMPLETED) {
                $updates['completed_at'] = $now;
            }

            // 6. Update the appointment.
            if (!$this->appointmentModel->update(
                $appointmentId,
                $updates
            )) {
                throw new RuntimeException(
                    'Unable to update appointment status.'
                );
            }

            if (
                $newStatus === AppointmentModel::STATUS_CANCELLED
                && !empty($appointment['availability_slot_id'])
            ) {
                $released = $this->db->query(
                    "UPDATE availability_slots
                    SET status = 'available',
                        hold_expires_at = NULL,
                        updated_at = UTC_TIMESTAMP()
                    WHERE id = ? AND status IN ('held', 'booked')",
                    [(int) $appointment['availability_slot_id']]
                );
                if ($released === false) {
                    throw new RuntimeException(
                        'Unable to release the canceled appointment slot.'
                    );
                }
            }

            // 7. Record audit entry in the same transaction.
            $this->recordAudit(
                $actorUserId,
                'appointment.status_changed',
                $appointmentId,
                ['status' => $currentStatus],
                ['status' => $newStatus],
                $context
            );

            // 8. Fetch updated details before committing.
            $updatedAppointmentDetails =
                $this->appointmentModel->findWithDetails(
                    $appointmentId
                );

            if ($updatedAppointmentDetails === null) {
                throw new RuntimeException(
                    'Updated appointment details could not be retrieved.'
                );
            }

            // 9. Commit all changes.
            $this->commitOrFail();

            return $this->formatAuthorizedAppointmentResponse(
                $updatedAppointmentDetails,
                $accessContext
            );

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    public function authorizeCancellation(
        int $appointmentId,
        int $actorUserId
    ): void {
        $appointment = $this->appointmentModel->find($appointmentId);
        if ($appointment === null) {
            throw new DomainException('Appointment not found.');
        }

        $this->assertCanChangeAppointmentStatus(
            $appointment,
            $actorUserId,
            AppointmentModel::STATUS_CANCELLED
        );
    }

    /**
     * Get appointments belonging to the authenticated patient.
     */
    public function getPatientAppointments(
        int $actorUserId,
        ?string $status = null,
        int $limit = 20,
        int $offset = 0,
        ?AgentExecutionDeadline $deadline = null
    ): array {
        $deadline?->assertActive();
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated user ID is required.'
            );
        }

        if (!$this->authorizationService->hasRole(
            $actorUserId,
            'patient',
            $deadline
        )) {
            throw new DomainException(
                'Patient access is not authorized.'
            );
        }

        $patient = $this->patientProfileModel
            ->findByUserId($actorUserId);
        $deadline?->assertActive();

        if ($patient === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        $this->validatePagination($limit, $offset);
        $this->validateOptionalStatus($status);

        $appointments = $this->appointmentModel
            ->getPatientAppointments(
                (int) $patient['id'],
                $status,
                $limit,
                $offset
            );
        $deadline?->assertActive();

        return array_map(
            fn ($appointment) =>
                $this->formatAppointmentResponse($appointment),
            $appointments
        );
    }

    /**
     * Get appointments belonging to the authenticated doctor.
     */
    public function getDoctorAppointments(
        int $actorUserId,
        ?string $status = null,
        int $limit = 20,
        int $offset = 0
    ): array {
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated user ID is required.'
            );
        }

        if (!$this->authorizationService->hasRole(
            $actorUserId,
            'doctor'
        )) {
            throw new DomainException(
                'Doctor access is not authorized.'
            );
        }

        $doctor = $this->doctorProfileModel
            ->findByUserId($actorUserId);

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        $this->validatePagination($limit, $offset);
        $this->validateOptionalStatus($status);

        $appointments = $this->appointmentModel
            ->getDoctorAppointments(
                (int) $doctor['id'],
                $status,
                $limit,
                $offset
            );

        return array_map(
            fn ($appointment) =>
                $this->formatAppointmentResponse($appointment),
            $appointments
        );
    }

    /**
     * Validate whether an appointment status transition is allowed.
     *
     * Authorization and ownership are handled separately by
     * assertCanChangeAppointmentStatus().
     */
    private function assertStatusTransition(
        array $appointment,
        string $currentStatus,
        string $newStatus
    ): void {
        if ($currentStatus === $newStatus) {
            throw new DomainException(
                'Appointment already has this status.'
            );
        }

        $transitions = [
            AppointmentModel::STATUS_PENDING => [
                AppointmentModel::STATUS_CONFIRMED,
                AppointmentModel::STATUS_REJECTED,
                AppointmentModel::STATUS_CANCELLED,
            ],

            AppointmentModel::STATUS_PENDING_PAYMENT => [
                AppointmentModel::STATUS_CANCELLED,
            ],

            AppointmentModel::STATUS_CONFIRMED => [
                AppointmentModel::STATUS_CANCELLED,
                AppointmentModel::STATUS_COMPLETED,
                AppointmentModel::STATUS_NO_SHOW,
            ],
        ];

        if (!in_array(
            $newStatus,
            $transitions[$currentStatus] ?? [],
            true
        )) {
            throw new DomainException(
                'This appointment status transition is not permitted.'
            );
        }
    }

    /**
     * Normalize an ISO-8601 datetime with an explicit timezone
     * into UTC.
     */
    private function normalizeUtcDateTime(mixed $value): DateTimeImmutable
    {
        if (
            !is_string($value)
            || !preg_match(
                '/(?:Z|[+-]\d{2}:\d{2})$/',
                $value
            )
        ) {
            throw new InvalidArgumentException(
                'Appointment datetime must include a timezone offset.'
            );
        }

        try {
            return (new DateTimeImmutable($value))
                ->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new InvalidArgumentException(
                'Invalid appointment datetime.'
            );
        }
    }

    /**
     * Reject unexpected request fields.
     */
    private function assertAllowedFields(
        array $data,
        array $allowedFields
    ): void {
        $unexpected = array_diff(
            array_keys($data),
            $allowedFields
        );

        if ($unexpected !== []) {
            throw new InvalidArgumentException(
                'Unexpected appointment fields: '
                . implode(', ', $unexpected)
            );
        }
    }

    /**
     * Validate pagination values.
     */
    private function validatePagination(
        int $limit,
        int $offset
    ): void {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new InvalidArgumentException(
                'Invalid pagination parameters.'
            );
        }
    }

    /**
     * Validate an optional status filter.
     */
    private function validateOptionalStatus(
        ?string $status
    ): void {
        if (
            $status !== null
            && !AppointmentModel::isValidStatus($status)
        ) {
            throw new InvalidArgumentException(
                'Invalid appointment status filter.'
            );
        }
    }

    /**
     * Generate a public appointment reference.
     */
    private function generateAppointmentNumber(): string
    {
        return 'APT-' . strtoupper(bin2hex(random_bytes(8)));
    }

    /**
     * Return safe appointment fields for create and list responses.
     *
     * These responses are used for authenticated appointment operations.
     * Internal profile IDs and security-sensitive fields are excluded.
     */
    private function formatAppointmentResponse(
        array $appointment
    ): array {
        $allowedFields = [
            'id',
            'appointment_number',
            'scheduled_start_at',
            'scheduled_end_at',
            'timezone',
            'status',
            'consultation_mode',
            'consultation_fee',
            'reason_for_visit',
            'cancellation_reason',
            'confirmed_at',
            'cancelled_at',
            'completed_at',
            'created_at',
            'updated_at',
            'doctor_name',
            'doctor_qualification',
            'patient_name',
        ];

        return array_intersect_key(
            $appointment,
            array_flip($allowedFields)
        );
    }

    /**
     * Write an appointment audit record.
     */
    private function recordAudit(
        int $actorUserId,
        string $action,
        int $appointmentId,
        array $oldValues,
        array $newValues,
        array $context
    ): void {
        $this->auditLogService->record(
            $actorUserId,
            $action,
            'appointment',
            $appointmentId,
            $oldValues,
            $newValues,
            [],
            $context['ip_address'] ?? null,
            $context['user_agent'] ?? null
        );
    }

    /**
     * Commit the current transaction.
     */
    private function commitOrFail(): void
    {
        if (!$this->db->transStatus()) {
            throw new RuntimeException(
                'Appointment transaction failed.'
            );
        }

        $this->db->transCommit();

        if (!$this->db->transStatus()) {
            throw new RuntimeException(
                'Unable to commit appointment transaction.'
            );
        }
    }

    /**
     * Authorize appointment viewing.
     */
    private function assertCanViewAppointment(
        array $appointment,
        int $actorUserId,
        ?AgentExecutionDeadline $deadline = null
    ): string {
        $deadline?->assertActive();
        if ($actorUserId <= 0) {
            throw new \DomainException('Authentication required.');
        }

        // Patient ownership
        if ($this->authorizationService->hasRole(
            $actorUserId,
            'patient',
            $deadline
        )) {
            $patientProfile = $this->patientProfileModel
                ->findByUserId($actorUserId);
            $deadline?->assertActive();

            if (
                !$patientProfile
                || (int) $patientProfile['user_id'] !== $actorUserId
                || (int) $patientProfile['id'] !==
                    (int) $appointment['patient_profile_id']
            ) {
                throw new DomainException(
                    'You are not authorized to view this appointment.'
                );
            }

            return 'patient';
        }

        // Doctor ownership
        if ($this->authorizationService->hasRole(
            $actorUserId,
            'doctor',
            $deadline
        )) {
            $doctorProfile = $this->doctorProfileModel
                ->findByUserId($actorUserId);
            $deadline?->assertActive();

            if (
                !$doctorProfile ||
                (int) $doctorProfile['id'] !==
                    (int) $appointment['doctor_profile_id']
            ) {
                throw new \DomainException(
                    'You are not authorized to view this appointment.'
                );
            }

            return 'doctor';
        }

        // Administrative access
        if (
            $this->authorizationService->hasPermission(
                $actorUserId,
                'appointments.view',
                $deadline
            )
        ) {
            return 'admin';
        }

        throw new \DomainException(
            'You are not authorized to view this appointment.'
        );
    }

    /**
     * Authorize appointment status changes
     */
    private function assertCanChangeAppointmentStatus(
        array $appointment,
        int $actorUserId,
        string $newStatus
    ): string {
        if ($actorUserId <= 0) {
            throw new \DomainException('Authentication required.');
        }

        // Patient can only cancel their own appointment.
        if ($this->authorizationService->hasRole($actorUserId, 'patient')) {
            $patientProfile = $this->patientProfileModel
                ->findByUserId($actorUserId);

            if (
                !$patientProfile ||
                (int) $patientProfile['id'] !==
                    (int) $appointment['patient_profile_id']
            ) {
                throw new \DomainException(
                    'You are not authorized to modify this appointment.'
                );
            }

            if ($newStatus !== AppointmentModel::STATUS_CANCELLED) {
                throw new \DomainException(
                    'Patients can only cancel their own appointments.'
                );
            }

            if (
                !$this->authorizationService->hasPermission(
                    $actorUserId,
                    'appointments.cancel'
                )
            ) {
                throw new \DomainException(
                    'You do not have permission to cancel appointments.'
                );
            }

            return 'patient';
        }

        // Doctor can only manage their own appointments.
        if ($this->authorizationService->hasRole($actorUserId, 'doctor')) {
            $doctorProfile = $this->doctorProfileModel
                ->findByUserId($actorUserId);

            if (
                !$doctorProfile ||
                (int) $doctorProfile['id'] !==
                    (int) $appointment['doctor_profile_id']
            ) {
                throw new \DomainException(
                    'You are not authorized to modify this appointment.'
                );
            }

            return 'doctor';
        }

        // Administrative access
        if (
            $this->authorizationService->hasPermission(
                $actorUserId,
                'appointments.update'
            )
        ) {
            return 'admin';
        }

        throw new \DomainException(
            'You are not authorized to modify this appointment.'
        );
    }


    /**
     * Add an authorized appointment detail.
     * existing AppointmentModel::findWithDetails() joins patient and doctor user information
     * That method should never be used to return appointment details before ownership has been verified.
     */
    public function getAppointmentById(
        int $appointmentId,
        int $actorUserId,
        ?AgentExecutionDeadline $deadline = null
    ): array {
        $deadline?->assertActive();
        if ($appointmentId <= 0 || $actorUserId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid appointment or user ID.'
            );
        }

        $appointment = $this->appointmentModel->find($appointmentId);
        $deadline?->assertActive();

        if (!$appointment) {
            throw new \DomainException('Appointment not found.');
        }

        $accessContext = $this->assertCanViewAppointment(
            $appointment,
            $actorUserId,
            $deadline
        );

        $details = $this->appointmentModel->findWithDetails(
            $appointmentId
        );
        $deadline?->assertActive();

        if (!$details) {
            throw new \DomainException('Appointment not found.');
        }

        return $this->formatAuthorizedAppointmentResponse(
            $details,
            $accessContext
        );
    }

    /**
     * Create role-specific response formatting
     */
    private function formatAuthorizedAppointmentResponse(
        array $appointment,
        string $accessContext
    ): array {
        $response = [
            'id' => (int) $appointment['id'],
            'appointment_number' => $appointment['appointment_number'],
            'scheduled_start_at' => $appointment['scheduled_start_at'],
            'scheduled_end_at' => $appointment['scheduled_end_at'],
            'timezone' => $appointment['timezone'],
            'status' => $appointment['status'],
            'consultation_mode' => $appointment['consultation_mode'],
            'consultation_fee' => $appointment['consultation_fee'],
            'created_at' => $appointment['created_at'],
            'updated_at' => $appointment['updated_at'],
        ];

        if ($accessContext === 'patient') {
            $response['doctor'] = [
                'name' => $appointment['doctor_name'],
                'qualification' => $appointment['doctor_qualification'],
            ];

            $response['reason_for_visit'] =
                $appointment['reason_for_visit'];

            $response['cancellation_reason'] =
                $appointment['cancellation_reason'];
        }

        if ($accessContext === 'doctor') {
            $response['patient'] = [
                'name' => $appointment['patient_name'],
                'email' => $appointment['patient_email'],
                'phone' => $appointment['patient_phone'],
                'date_of_birth' => $appointment['patient_date_of_birth'],
                'gender' => $appointment['patient_gender'],
                'emergency_contact_name' =>
                    $appointment['patient_emergency_contact_name'],
                'emergency_contact_phone' =>
                    $appointment['patient_emergency_contact_phone'],
            ];

            $response['reason_for_visit'] =
                $appointment['reason_for_visit'];

            $response['cancellation_reason'] =
                $appointment['cancellation_reason'];
        }

        if ($accessContext === 'admin') {
            $response['patient'] = [
                'name' => $appointment['patient_name'],
                'email' => $appointment['patient_email'],
            ];

            $response['doctor'] = [
                'name' => $appointment['doctor_name'],
                'email' => $appointment['doctor_email'],
                'qualification' => $appointment['doctor_qualification'],
            ];

            $response['reason_for_visit'] =
                $appointment['reason_for_visit'];

            $response['cancellation_reason'] =
                $appointment['cancellation_reason'];
        }

        return $response;
    }


    /**
     * Lock a doctor profile for booking to prevent concurrent appointment creation.
     *
     * This method should be called within a transaction to ensure that the doctor
     * profile is locked until the transaction is committed or rolled back.
     *
     * @param int $doctorProfileId The ID of the doctor profile to lock.
     * @return array The locked doctor profile data.
     * @throws DomainException If the doctor profile is not found or not available for booking.
     */

    private function lockDoctorForBooking(int $doctorProfileId): array
    {
        $doctor = $this->db->query(
            '
            SELECT
                dp.id,
                dp.user_id,
                dp.verification_status,
                dp.consultation_fee,
                u.status AS user_status
            FROM doctor_profiles dp
            INNER JOIN users u ON u.id = dp.user_id
            WHERE dp.id = ?
            FOR UPDATE
            ',
            [$doctorProfileId]
        )->getRowArray();

        if ($doctor === null) {
            throw new DomainException('Doctor profile not found.');
        }

        if (
            $doctor['verification_status'] !== 'verified'
            || $doctor['user_status'] !== 'active'
        ) {
            throw new DomainException(
                'Doctor is not currently available for appointments.'
            );
        }

        return $doctor;
    }


    /**
     * Determine if two booking requests are identical.
     *
     * This method compares the relevant fields of an existing appointment
     * and a new booking request to determine if they represent the same
     * appointment. It is used for idempotency checks.
     *
     * @param array $existing The existing appointment data.
     * @param array $requested The new booking request data.
     * @return bool True if the requests are identical; false otherwise.
     */
    private function isSameBookingRequest(
        array $existing,
        array $requested
    ): bool {
        return
            (int) $existing['patient_profile_id']
                === (int) $requested['patient_profile_id']
            && (int) $existing['doctor_profile_id']
                === (int) $requested['doctor_profile_id']
            && $existing['scheduled_start_at']
                === $requested['scheduled_start_at']
            && $existing['scheduled_end_at']
                === $requested['scheduled_end_at']
            && $existing['timezone']
                === $requested['timezone']
            && $existing['consultation_mode']
                === $requested['consultation_mode']
            && ($existing['reason_for_visit'] ?? null)
                === ($requested['reason_for_visit'] ?? null);
    }


    /**
     * Lock a patient profile for booking to prevent concurrent appointment creation.
     *
     * This method should be called within a transaction to ensure that the patient
     * profile is locked until the transaction is committed or rolled back.
     *
     * @param int $patientProfileId The ID of the patient profile to lock.
     * @param int $actorUserId The ID of the authenticated user attempting to book the appointment.
     * @return array The locked patient profile data.
     * @throws DomainException If the patient profile is not found, does not belong to the actor, or is not active.
     */
    private function lockPatientForBooking(
        int $patientProfileId,
        int $actorUserId
    ): array {
        $patient = $this->db->query(
            '
            SELECT
                pp.id,
                pp.user_id,
                u.status AS user_status
            FROM patient_profiles pp
            INNER JOIN users u ON u.id = pp.user_id
            WHERE pp.id = ?
            FOR UPDATE
            ',
            [$patientProfileId]
        )->getRowArray();

        if ($patient === null) {
            throw new DomainException('Patient profile not found.');
        }

        if ((int) $patient['user_id'] !== $actorUserId) {
            throw new DomainException(
                'You cannot book an appointment for another patient.'
            );
        }

        if ($patient['user_status'] !== 'active') {
            throw new DomainException(
                'Patient account is not active.'
            );
        }

        return $patient;
    }



    /**
     * Check for overlapping appointments for a doctor.
     *
     * This method checks if the specified doctor has any existing appointments
     * that overlap with the given start and end times. It considers only
     * appointments with statuses that block new bookings.
     *
     * @param int $doctorProfileId The ID of the doctor profile to check.
     * @param string $startAt The proposed appointment start time in UTC (Y-m-d H:i:s format).
     * @param string $endAt The proposed appointment end time in UTC (Y-m-d H:i:s format).
     * @throws DomainException If the doctor already has an overlapping appointment.
     */
    private function assertDoctorHasNoOverlap(
        int $doctorProfileId,
        string $startAt,
        string $endAt
    ): void {
        $statuses = AppointmentModel::getBlockingStatuses();

        $placeholders = implode(
            ', ',
            array_fill(0, count($statuses), '?')
        );

        $bindings = [
            $doctorProfileId,
            $endAt,
            $startAt,
            ...$statuses,
        ];

        $existing = $this->db->query(
            "
            SELECT id
            FROM appointments
            WHERE doctor_profile_id = ?
            AND scheduled_start_at < ?
            AND scheduled_end_at > ?
            AND status IN ({$placeholders})
            LIMIT 1
            ",
            $bindings
        )->getRowArray();

        if ($existing !== null) {
            throw new DomainException(
                'Doctor already has an appointment during this time.'
            );
        }
    }


    /**
     * Check for overlapping appointments for a patient.
     *
     * This method checks if the specified patient has any existing appointments
     * that overlap with the given start and end times. It considers only
     * appointments with statuses that block new bookings.
     *
     * @param int $patientProfileId The ID of the patient profile to check.
     * @param string $startAt The proposed appointment start time in UTC (Y-m-d H:i:s format).
     * @param string $endAt The proposed appointment end time in UTC (Y-m-d H:i:s format).
     * @throws DomainException If the patient already has an overlapping appointment.
     */
    private function assertPatientHasNoOverlap(
        int $patientProfileId,
        string $startAt,
        string $endAt
    ): void {
        $statuses = AppointmentModel::getBlockingStatuses();

        $placeholders = implode(
            ', ',
            array_fill(0, count($statuses), '?')
        );

        $bindings = [
            $patientProfileId,
            $endAt,
            $startAt,
            ...$statuses,
        ];

        $existing = $this->db->query(
            "
            SELECT id
            FROM appointments
            WHERE patient_profile_id = ?
            AND scheduled_start_at < ?
            AND scheduled_end_at > ?
            AND status IN ({$placeholders})
            LIMIT 1
            ",
            $bindings
        )->getRowArray();

        if ($existing !== null) {
            throw new DomainException(
                'You already have an appointment during this time.'
            );
        }
    }

    /**
     * Lock an appointment for update to prevent concurrent modifications.
     *
     * This method should be called within a transaction to ensure that the appointment
     * is locked until the transaction is committed or rolled back.
     *
     * @param int $appointmentId The ID of the appointment to lock.
     * @return array The locked appointment data.
     * @throws DomainException If the appointment is not found.
     */
    private function lockAppointment(int $appointmentId): array
    {
        $appointment = $this->db->query(
            'SELECT * FROM appointments WHERE id = ? FOR UPDATE',
            [$appointmentId]
        )->getRowArray();

        if ($appointment === null) {
            throw new \DomainException('Appointment not found.');
        }

        return $appointment;
    }
}