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
            $appointmentModel ?? new AppointmentModel();

        $this->patientProfileModel =
            $patientProfileModel ?? new PatientProfileModel();

        $this->doctorProfileModel =
            $doctorProfileModel ?? new DoctorProfileModel();

        $this->userModel =
            $userModel ?? new UserModel();

        $this->authorizationService =
            $authorizationService ?? new AuthorizationService();

        $this->auditLogService =
            $auditLogService ?? new AuditLogService();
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

        if ($startAt <= new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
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

            $existing = $this->appointmentModel
                ->findByIdempotencyKey($idempotencyKey);

            if ($existing !== null) {
                if (
                    (int) $existing['created_by_user_id']
                    !== $actorUserId
                ) {
                    throw new DomainException(
                        'Idempotency key is already associated with another request.'
                    );
                }

                return $this->formatAppointmentResponse($existing);
            }
        }

        // Snapshot the doctor's current consultation fee.
        $consultationFee = (float) $doctor['consultation_fee'];

        $appointmentData = [
            'appointment_number' => $this->generateAppointmentNumber(),

            'patient_profile_id' => (int) $patient['id'],
            'doctor_profile_id' => $doctorProfileId,

            'scheduled_start_at' => $startAt->format('Y-m-d H:i:s'),
            'scheduled_end_at' => $endAt->format('Y-m-d H:i:s'),

            'timezone' => $timezone,

            'status' => AppointmentModel::STATUS_PENDING,

            'consultation_mode' => $mode,
            'consultation_fee' => number_format(
                $consultationFee,
                2,
                '.',
                ''
            ),

            'reason_for_visit' => $reason,

            'created_by_user_id' => $actorUserId,
            'idempotency_key' => $idempotencyKey,
        ];

        // Initial overlap check. Concurrency protection is added
        // separately in Step 9.6.6.
        $doctorConflicts = $this->appointmentModel
            ->findDoctorOverlappingAppointments(
                $doctorProfileId,
                $appointmentData['scheduled_start_at'],
                $appointmentData['scheduled_end_at']
            );

        if ($doctorConflicts !== []) {
            throw new DomainException(
                'The selected doctor already has an appointment during this time.'
            );
        }

        $patientConflicts = $this->appointmentModel
            ->findPatientOverlappingAppointments(
                (int) $patient['id'],
                $appointmentData['scheduled_start_at'],
                $appointmentData['scheduled_end_at']
            );

        if ($patientConflicts !== []) {
            throw new DomainException(
                'You already have an appointment during this time.'
            );
        }

        $this->db->transBegin();

        try {
            $appointmentId = $this->appointmentModel->insert(
                $appointmentData
            );

            if (!$appointmentId) {
                throw new RuntimeException(
                    'Unable to create appointment.'
                );
            }

            $appointmentId = (int) $appointmentId;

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

            $this->commitOrFail();

            $appointment = $this->appointmentModel->find(
                $appointmentId
            );

            return $this->formatAppointmentResponse($appointment);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Confirm, reject, cancel, complete or mark an appointment
     * as no-show.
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

        $appointment = $this->appointmentModel->find(
            $appointmentId
        );

        if ($appointment === null) {
            throw new RuntimeException(
                'Appointment not found.'
            );
        }

        $currentStatus = $appointment['status'];

        $this->assertStatusTransition(
            $appointment,
            $actorUserId,
            $currentStatus,
            $newStatus
        );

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

        $this->db->transBegin();

        try {
            if (!$this->appointmentModel->update(
                $appointmentId,
                $updates
            )) {
                throw new RuntimeException(
                    'Unable to update appointment status.'
                );
            }

            $this->recordAudit(
                $actorUserId,
                'appointment.status_changed',
                $appointmentId,
                ['status' => $currentStatus],
                ['status' => $newStatus],
                $context
            );

            $this->commitOrFail();

            $updated = $this->appointmentModel->find(
                $appointmentId
            );

            return $this->formatAppointmentResponse($updated);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Get appointments belonging to the authenticated patient.
     */
    public function getPatientAppointments(
        int $actorUserId,
        ?string $status = null,
        int $limit = 20,
        int $offset = 0
    ): array {
        if (!$this->authorizationService->hasRole(
            $actorUserId,
            'patient'
        )) {
            throw new DomainException(
                'Patient access is not authorized.'
            );
        }

        $patient = $this->patientProfileModel
            ->findByUserId($actorUserId);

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
     * Validate appointment status transitions and actor permissions.
     */
    private function assertStatusTransition(
        array $appointment,
        int $actorUserId,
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

            AppointmentModel::STATUS_CONFIRMED => [
                AppointmentModel::STATUS_CANCELLED,
                AppointmentModel::STATUS_COMPLETED,
                AppointmentModel::STATUS_NO_SHOW,
            ],
        ];

        if (
            !in_array(
                $newStatus,
                $transitions[$currentStatus] ?? [],
                true
            )
        ) {
            throw new DomainException(
                'This appointment status transition is not permitted.'
            );
        }

        // Patient can cancel only their own appointment.
        if ($newStatus === AppointmentModel::STATUS_CANCELLED) {
            if ($this->authorizationService->hasRole(
                $actorUserId,
                'patient'
            )) {
                $patient = $this->patientProfileModel
                    ->findByUserId($actorUserId);

                if (
                    $patient === null
                    || (int) $patient['id']
                        !== (int) $appointment['patient_profile_id']
                ) {
                    throw new DomainException(
                        'You cannot cancel another patient appointment.'
                    );
                }

                if (!$this->authorizationService->hasPermission(
                    $actorUserId,
                    'appointments.cancel'
                )) {
                    throw new DomainException(
                        'You do not have permission to cancel appointments.'
                    );
                }

                return;
            }
        }

        // Doctor can manage only their own appointments.
        if ($this->authorizationService->hasRole(
            $actorUserId,
            'doctor'
        )) {
            $doctor = $this->doctorProfileModel
                ->findByUserId($actorUserId);

            if (
                $doctor === null
                || (int) $doctor['id']
                    !== (int) $appointment['doctor_profile_id']
            ) {
                throw new DomainException(
                    'You cannot manage another doctor\'s appointment.'
                );
            }

            if (!in_array($newStatus, [
                AppointmentModel::STATUS_CONFIRMED,
                AppointmentModel::STATUS_REJECTED,
                AppointmentModel::STATUS_COMPLETED,
                AppointmentModel::STATUS_NO_SHOW,
                AppointmentModel::STATUS_CANCELLED,
            ], true)) {
                throw new DomainException(
                    'Doctor is not permitted to perform this action.'
                );
            }

            return;
        }

        // Administrators require explicit update permission.
        if (!$this->authorizationService->hasPermission(
            $actorUserId,
            'appointments.update'
        )) {
            throw new DomainException(
                'You do not have permission to manage appointments.'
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
     * Return approved appointment fields only.
     */
    private function formatAppointmentResponse(
        array $appointment
    ): array {
        $allowedFields = [
            'id',
            'appointment_number',
            'patient_profile_id',
            'doctor_profile_id',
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
}