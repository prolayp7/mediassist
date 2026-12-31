<?php

namespace App\Models;

use CodeIgniter\Model;

class AppointmentModel extends Model
{
    protected $table            = 'appointments';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'appointment_number',
        'patient_profile_id',
        'doctor_profile_id',
        'availability_slot_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'timezone',
        'status',
        'consultation_mode',
        'consultation_fee',
        'reason_for_visit',
        'cancellation_reason',
        'created_by_user_id',
        'cancelled_by_user_id',
        'idempotency_key',
        'confirmed_at',
        'cancelled_at',
        'completed_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Supported appointment statuses.
     */
    public const STATUS_PENDING   = 'pending';
    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_NO_SHOW   = 'no_show';
    public const STATUS_EXPIRED  = 'expired';
    public const STATUS_REFUNDED = 'refunded';

    /**
     * Supported consultation modes.
     */
    public const MODE_IN_PERSON = 'in_person';
    public const MODE_VIDEO     = 'video';

    /**
     * Return all supported statuses.
     */
    public static function getAllowedStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PENDING_PAYMENT,
            self::STATUS_CONFIRMED,
            self::STATUS_REJECTED,
            self::STATUS_CANCELLED,
            self::STATUS_COMPLETED,
            self::STATUS_NO_SHOW,
            self::STATUS_EXPIRED,
            self::STATUS_REFUNDED,
        ];
    }

    /**
     * Return active appointment statuses.
     *
     * These appointments block scheduling availability.
     */
    public static function getBlockingStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PENDING_PAYMENT,
            self::STATUS_CONFIRMED,
        ];
    }

    /**
     * Check whether a status is supported.
     */
    public static function isValidStatus(string $status): bool
    {
        return in_array(
            $status,
            self::getAllowedStatuses(),
            true
        );
    }

    /**
     * Check whether an appointment blocks availability.
     */
    public static function isBlockingStatus(string $status): bool
    {
        return in_array(
            $status,
            self::getBlockingStatuses(),
            true
        );
    }

    /**
     * Find appointment by public appointment number.
     */
    public function findByAppointmentNumber(
        string $appointmentNumber
    ): ?array {
        return $this->where(
            'appointment_number',
            $appointmentNumber
        )->first();
    }

    /**
     * Find appointment by idempotency key.
     */
    public function findByIdempotencyKey(
        string $idempotencyKey,
        ?int $createdByUserId = null
    ): ?array {
        $builder = $this->where('idempotency_key', $idempotencyKey);

        if ($createdByUserId !== null) {
            $builder->where('created_by_user_id', $createdByUserId);
        }

        return $builder->first();
    }

    

    /**
     * Get appointment by ID with patient and doctor details.
     */
    public function findWithDetails(int $appointmentId): ?array
    {
        return $this->select([
            'appointments.*',
            'patient_users.name AS patient_name',
            'patient_users.email AS patient_email',
            'patient_users.phone AS patient_phone',
            'patient_profiles.date_of_birth AS patient_date_of_birth',
            'patient_profiles.gender AS patient_gender',
            'patient_profiles.emergency_contact_name AS patient_emergency_contact_name',
            'patient_profiles.emergency_contact_phone AS patient_emergency_contact_phone',
            'doctor_users.name AS doctor_name',
            'doctor_users.email AS doctor_email',
            'doctor_profiles.qualification AS doctor_qualification',
        ])
            ->join(
                'patient_profiles',
                'patient_profiles.id = appointments.patient_profile_id',
                'inner'
            )
            ->join(
                'users AS patient_users',
                'patient_users.id = patient_profiles.user_id',
                'inner'
            )
            ->join(
                'doctor_profiles',
                'doctor_profiles.id = appointments.doctor_profile_id',
                'inner'
            )
            ->join(
                'users AS doctor_users',
                'doctor_users.id = doctor_profiles.user_id',
                'inner'
            )
            ->where('appointments.id', $appointmentId)
            ->first();
    }

    /**
     * Get appointments belonging to a patient.
     */
    public function getPatientAppointments(
        int $patientProfileId,
        ?string $status = null,
        int $limit = 20,
        int $offset = 0
    ): array {
        $builder = $this
            ->select([
                'appointments.*',
                'doctor_users.name AS doctor_name',
                'doctor_profiles.qualification AS doctor_qualification',
            ])
            ->join(
                'doctor_profiles',
                'doctor_profiles.id = appointments.doctor_profile_id',
                'inner'
            )
            ->join(
                'users AS doctor_users',
                'doctor_users.id = doctor_profiles.user_id',
                'inner'
            )
            ->where(
                'appointments.patient_profile_id',
                $patientProfileId
            );

        if ($status !== null) {
            $builder->where('appointments.status', $status);
        }

        return $builder
            ->orderBy('appointments.scheduled_start_at', 'DESC')
            ->findAll($limit, $offset);
    }

    /**
     * Get appointments assigned to a doctor.
     */
    public function getDoctorAppointments(
        int $doctorProfileId,
        ?string $status = null,
        int $limit = 20,
        int $offset = 0
    ): array {
        $builder = $this->select([
            'appointments.*',
            'patient_users.name AS patient_name',
        ])
            ->join(
                'patient_profiles',
                'patient_profiles.id = appointments.patient_profile_id',
                'inner'
            )
            ->join(
                'users AS patient_users',
                'patient_users.id = patient_profiles.user_id',
                'inner'
            )
            ->where(
                'appointments.doctor_profile_id',
                $doctorProfileId
            );

        if ($status !== null) {
            $builder->where('appointments.status', $status);
        }

        return $builder
            ->orderBy('appointments.scheduled_start_at', 'ASC')
            ->findAll($limit, $offset);
    }

    /**
     * Find overlapping appointments for a doctor.
     *
     * Overlap condition:
     * existing_start < requested_end
     * AND existing_end > requested_start
     */
    public function findDoctorOverlappingAppointments(
        int $doctorProfileId,
        string $startAt,
        string $endAt,
        ?int $excludeAppointmentId = null
    ): array {
        $builder = $this->where(
            'doctor_profile_id',
            $doctorProfileId
        )
            ->whereIn(
                'status',
                self::getBlockingStatuses()
            )
            ->where('scheduled_start_at <', $endAt)
            ->where('scheduled_end_at >', $startAt);

        if ($excludeAppointmentId !== null) {
            $builder->where(
                'id !=',
                $excludeAppointmentId
            );
        }

        return $builder->findAll();
    }

    /**
     * Find overlapping appointments for a patient.
     */
    public function findPatientOverlappingAppointments(
        int $patientProfileId,
        string $startAt,
        string $endAt,
        ?int $excludeAppointmentId = null
    ): array {
        $builder = $this->where(
            'patient_profile_id',
            $patientProfileId
        )
            ->whereIn(
                'status',
                self::getBlockingStatuses()
            )
            ->where('scheduled_start_at <', $endAt)
            ->where('scheduled_end_at >', $startAt);

        if ($excludeAppointmentId !== null) {
            $builder->where(
                'id !=',
                $excludeAppointmentId
            );
        }

        return $builder->findAll();
    }

    /**
     * Get upcoming appointments for a doctor.
     */
    public function getUpcomingDoctorAppointments(
        int $doctorProfileId,
        string $currentUtc,
        int $limit = 20
    ): array {
        return $this->where(
            'doctor_profile_id',
            $doctorProfileId
        )
            ->whereIn(
                'status',
                self::getBlockingStatuses()
            )
            ->where('scheduled_start_at >=', $currentUtc)
            ->orderBy('scheduled_start_at', 'ASC')
            ->findAll($limit);
    }

    /**
     * Get upcoming appointments for a patient.
     */
    public function getUpcomingPatientAppointments(
        int $patientProfileId,
        string $currentUtc,
        int $limit = 20
    ): array {
        return $this->where(
            'patient_profile_id',
            $patientProfileId
        )
            ->whereIn(
                'status',
                self::getBlockingStatuses()
            )
            ->where('scheduled_start_at >=', $currentUtc)
            ->orderBy('scheduled_start_at', 'ASC')
            ->findAll($limit);
    }

    /**
     * Get appointment records within a date range.
     */
    public function getAppointmentsBetween(
        string $startAt,
        string $endAt,
        ?int $doctorProfileId = null
    ): array {
        $builder = $this
            ->where('scheduled_start_at >=', $startAt)
            ->where('scheduled_start_at <', $endAt);

        if ($doctorProfileId !== null) {
            $builder->where(
                'doctor_profile_id',
                $doctorProfileId
            );
        }

        return $builder
            ->orderBy('scheduled_start_at', 'ASC')
            ->findAll();
    }
}