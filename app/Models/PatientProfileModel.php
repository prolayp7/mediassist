<?php

namespace App\Models;

use CodeIgniter\Model;

class PatientProfileModel extends Model
{
    protected $table            = 'patient_profiles';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'user_id',
        'date_of_birth',
        'gender',
        'address',
        'profile_picture',
        'emergency_contact_name',
        'emergency_contact_phone',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Find patient profile by user ID.
     */
    public function findByUserId(int $userId): ?array
    {
        return $this->where('user_id', $userId)->first();
    }

    /**
     * Find patient profile by profile ID.
     */
    public function findByProfileId(int $profileId): ?array
    {
        return $this->find($profileId);
    }

    /**
     * Find patient profile with basic user information.
     *
     * This method does not expose authentication fields.
     * Authorization and ownership must be checked by the
     * calling service before returning patient information.
     */
    public function findProfileWithUser(int $profileId): ?array
    {
        return $this->select([
                'patient_profiles.id',
                'patient_profiles.user_id',
                'users.name',
                'users.email',
                'users.phone',
                'patient_profiles.date_of_birth',
                'patient_profiles.gender',
                'patient_profiles.profile_picture',
                'patient_profiles.emergency_contact_name',
                'patient_profiles.emergency_contact_phone',
                'patient_profiles.created_at',
                'patient_profiles.updated_at',
            ])
            ->join(
                'users',
                'users.id = patient_profiles.user_id',
                'inner'
            )
            ->where('patient_profiles.id', $profileId)
            ->where('users.status', 'active')
            ->first();
    }
}