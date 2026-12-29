<?php

namespace App\Models;

use CodeIgniter\Model;

class DoctorSpecializationModel extends Model
{
    protected $table            = 'doctor_specializations';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'doctor_profile_id',
        'specialization_id',
        'created_at',
    ];

    protected $useTimestamps = false;

    /**
     * Assign specialization to doctor.
     *
     * The database composite unique constraint remains
     * the final protection against duplicate assignments.
     */
    public function assignSpecialization(
        int $doctorProfileId,
        int $specializationId
    ): bool {
        if ($doctorProfileId <= 0 || $specializationId <= 0) {
            throw new \InvalidArgumentException(
                'Invalid doctor or specialization ID.'
            );
        }

        $existing = $this->where([
            'doctor_profile_id' => $doctorProfileId,
            'specialization_id' => $specializationId,
        ])->first();

        if ($existing !== null) {
            return true;
        }

        return $this->insert([
            'doctor_profile_id' => $doctorProfileId,
            'specialization_id' => $specializationId,
            'created_at'        => date('Y-m-d H:i:s'),
        ]) !== false;
    }

    /**
     * Remove specialization from doctor.
     */
    public function removeSpecialization(
        int $doctorProfileId,
        int $specializationId
    ): bool {
        return $this->where([
            'doctor_profile_id' => $doctorProfileId,
            'specialization_id' => $specializationId,
        ])->delete() !== false;
    }

    /**
     * Get specializations assigned to a doctor.
     */
    public function getDoctorSpecializations(int $doctorProfileId): array
    {
        return $this->select([
                'specializations.id',
                'specializations.name',
                'specializations.slug',
                'specializations.description',
            ])
            ->join(
                'specializations',
                'specializations.id = doctor_specializations.specialization_id',
                'inner'
            )
            ->where('doctor_specializations.doctor_profile_id', $doctorProfileId)
            ->orderBy('specializations.name', 'ASC')
            ->findAll();
    }

    /**
     * Get doctors assigned to a specialization.
     */
    public function getSpecializationDoctors(int $specializationId): array
    {
        return $this->select([
                'doctor_profiles.id',
                'doctor_profiles.user_id',
                'doctor_profiles.qualification',
                'doctor_profiles.experience_years',
                'doctor_profiles.consultation_fee',
                'users.name',
            ])
            ->join(
                'doctor_profiles',
                'doctor_profiles.id = doctor_specializations.doctor_profile_id',
                'inner'
            )
            ->join(
                'users',
                'users.id = doctor_profiles.user_id',
                'inner'
            )
            ->where('doctor_specializations.specialization_id', $specializationId)
            ->where('doctor_profiles.verification_status', 'verified')
            ->where('users.status', 'active')
            ->orderBy('users.name', 'ASC')
            ->findAll();
    }
}