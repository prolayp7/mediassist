<?php

namespace App\Models;

use CodeIgniter\Model;

class DoctorProfileModel extends Model
{
    protected $table            = 'doctor_profiles';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'user_id',
        'registration_number',
        'qualification',
        'experience_years',
        'consultation_fee',
        'bio',
        'profile_picture',
        'verification_status',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find doctor profile by user ID.
     */
    public function findByUserId(int $userId): ?array
    {
        return $this->where('user_id', $userId)->first();
    }

    /**
     * Find doctor profile by registration number.
     */
    public function findByRegistrationNumber(string $registrationNumber): ?array
    {
        return $this->where(
            'registration_number',
            trim($registrationNumber)
        )->first();
    }

    /**
     * Get verified doctor profiles.
     */
    public function getVerifiedDoctors(): array
    {
        return $this->where('verification_status', 'verified')
            ->findAll();
    }

    /**
     * Get doctor profile with basic public user information.
     *
     * Password hashes and internal authentication fields
     * are deliberately excluded.
     */
    public function findPublicProfile(int $doctorProfileId): ?array
    {
        return $this->select([
                'doctor_profiles.id',
                'doctor_profiles.user_id',
                'users.name',
                'doctor_profiles.registration_number',
                'doctor_profiles.qualification',
                'doctor_profiles.experience_years',
                'doctor_profiles.consultation_fee',
                'doctor_profiles.bio',
                'doctor_profiles.verification_status',
            ])
            ->join(
                'users',
                'users.id = doctor_profiles.user_id',
                'inner'
            )
            ->where('doctor_profiles.id', $doctorProfileId)
            ->where('users.status', 'active')
            ->where('doctor_profiles.verification_status', 'verified')
            ->first();
    }
}