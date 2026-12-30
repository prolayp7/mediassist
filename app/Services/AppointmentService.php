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

        $appointment = $this->appointmentModel->find($appointmentId);

        if (!$appointment) {
            throw new \DomainException('Appointment not found.');
        }

        $accessContext = $this->assertCanChangeAppointmentStatus(
            $appointment,
            $actorUserId,
            $newStatus
        );

        $currentStatus = $appointment['status'];

        $this->assertStatusTransition(
            $appointment,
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

        // Cancellation reason validation.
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

            $updatedAppointmentDetails =
                $this->appointmentModel->findWithDetails(
                    $appointmentId
                );

            if ($updatedAppointmentDetails === null) {
                throw new RuntimeException(
                    'Updated appointment details could not be retrieved.'
                );
            }

            return $this->formatAuthorizedAppointmentResponse(
                $updatedAppointmentDetails,
                $accessContext
            );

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
     * These responses are used for authenticated patient operations.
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
        int $actorUserId
    ): string {
        if ($actorUserId <= 0) {
            throw new \DomainException('Authentication required.');
        }

        // Patient ownership
        if ($this->authorizationService->hasRole($actorUserId, 'patient')) {
            $patientProfile = $this->patientProfileModel
                ->findByUserId($actorUserId);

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
        if ($this->authorizationService->hasRole($actorUserId, 'doctor')) {
            $doctorProfile = $this->doctorProfileModel
                ->findByUserId($actorUserId);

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
                'appointments.view'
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
        int $actorUserId
    ): array {
        if ($appointmentId <= 0 || $actorUserId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid appointment or user ID.'
            );
        }

        $appointment = $this->appointmentModel->find($appointmentId);

        if (!$appointment) {
            throw new \DomainException('Appointment not found.');
        }

        $accessContext = $this->assertCanViewAppointment(
            $appointment,
            $actorUserId
        );

        $details = $this->appointmentModel->findWithDetails(
            $appointmentId
        );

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
}