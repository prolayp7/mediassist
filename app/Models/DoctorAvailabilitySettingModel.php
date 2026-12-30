<?php

namespace App\Models;

use CodeIgniter\Model;

class DoctorAvailabilitySettingModel extends Model
{
    protected $table            = 'doctor_availability_settings';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'doctor_profile_id',
        'timezone',
        'appointment_duration_minutes',
        'buffer_minutes',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find availability settings for a doctor.
     */
    public function findByDoctorProfileId(int $doctorProfileId): ?array
    {
        return $this->where(
            'doctor_profile_id',
            $doctorProfileId
        )->first();
    }

    /**
     * Check whether a doctor has active availability settings.
     */
    public function hasActiveSettings(int $doctorProfileId): bool
    {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('is_active', 1)
            ->countAllResults() > 0;
    }
}