<?php

namespace App\Services;

use App\Models\{UserModel,PatientProfileModel};
use App\Services\{AuthorizationService,AuditLogService};

use CodeIgniter\Database\BaseConnection;
use Config\Database;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

class PatientProfileService
{
    private BaseConnection $db;

    private UserModel $userModel;

    private PatientProfileModel $patientProfileModel;

    private AuditLogService $auditLogService;

    private AuthorizationService $authorizationService;

    public function __construct(
        ?BaseConnection $db = null,
        ?UserModel $userModel = null,
        ?PatientProfileModel $patientProfileModel = null,
        ?AuditLogService $auditLogService = null,
        ?AuthorizationService $authorizationService = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->userModel = $userModel ?? new UserModel();

        $this->patientProfileModel = $patientProfileModel
            ?? new PatientProfileModel();

        $this->auditLogService = $auditLogService
            ?? new AuditLogService();

        $this->authorizationService = $authorizationService
        ?? new AuthorizationService();
    }

    /**
     * Create patient profile for an existing user.
     */
    public function createProfile(
        int $userId,
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'Invalid user ID.'
            );
        }

        $user = $this->userModel->find($userId);

        if ($user === null || $user['status'] !== 'active') {
            throw new RuntimeException(
                'Active user account not found.'
            );
        }

        if ($this->patientProfileModel->findByUserId($userId) !== null) {
            throw new RuntimeException(
                'Patient profile already exists.'
            );
        }

        $validatedData = $this->validateProfileData($data, true);

        $this->db->transBegin();

        try {
            $profileId = $this->patientProfileModel->insert([
                'user_id'               => $userId,
                'date_of_birth'         => $validatedData['date_of_birth'],
                'gender'                => $validatedData['gender'],
                'emergency_contact_name' => $validatedData['emergency_contact_name'],
                'emergency_contact_phone' => $validatedData['emergency_contact_phone'],
            ], true);

            if (! $profileId) {
                throw new RuntimeException(
                    'Unable to create patient profile.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'patient.profile_created',
                'patient_profile',
                (int) $profileId,
                [],
                [
                    'user_id' => $userId,
                ],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getProfileResponseInternally($profileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Retrieve an authorized patient profile.
     */
    public function getProfileById(
        int $profileId,
        ?int $actorUserId = null
    ): array {
        if ($profileId <= 0) {
            throw new InvalidArgumentException(
                'A valid patient profile ID is required.'
            );
        }

        if ($actorUserId === null || $actorUserId <= 0) {
            throw new \DomainException(
                'Authenticated user context is required.'
            );
        }

        $profile = $this->patientProfileModel
            ->findByProfileId($profileId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        $this->assertCanViewProfile($profile, $actorUserId);

        $profileWithUser = $this->patientProfileModel
            ->findProfileWithUser($profileId);

        if ($profileWithUser === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        return $this->formatProfileResponse($profileWithUser);
    }
    

    /**
     * Retrieve patient profile by user ID.
     */
    public function getProfileByUserId(int $userId): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'Invalid user ID.'
            );
        }

        $profile = $this->patientProfileModel
            ->findByUserId($userId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        return $this->getProfileById((int) $profile['id']);
    }

    /**
     * Retrieve the authenticated patient's own profile.
     */
    public function getAuthenticatedPatientProfile(
        int $authenticatedUserId
    ): array {
        if ($authenticatedUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated user ID is required.'
            );
        }

        if (!$this->authorizationService->hasRole(
            $authenticatedUserId,
            'patient'
        )) {
            throw new \DomainException(
                'Patient access is not authorized.'
            );
        }

        $profile = $this->patientProfileModel
            ->findByUserId($authenticatedUserId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        return $this->getProfileResponseInternally(
            (int) $profile['id']
        );
    }

    /**
     * Update patient profile.
     */
    public function updateProfile(
        int $profileId,
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if ($profileId <= 0) {
            throw new InvalidArgumentException(
                'Invalid patient profile ID.'
            );
        }

        if ($actorUserId === null || $actorUserId <= 0) {
            throw new \DomainException(
                'Authenticated user context is required.'
            );
        }

        $profile = $this->patientProfileModel
            ->findByProfileId($profileId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        $this->assertCanUpdateProfile(
            $profile,
            $actorUserId
        );

        $profile = $this->patientProfileModel->findByProfileId($profileId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        $updates = $this->validateProfileData($data, false);

        if ($updates === []) {
            throw new InvalidArgumentException(
                'No valid patient profile fields provided.'
            );
        }

        $this->db->transBegin();

        try {
            if (! $this->patientProfileModel->update(
                $profileId,
                $updates
            )) {
                throw new RuntimeException(
                    'Unable to update patient profile.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'patient.profile_updated',
                'patient_profile',
                $profileId,
                $profile,
                $updates,
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getProfileResponseInternally($profileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Soft-delete a patient account and invalidate its existing access tokens.
     */
    public function softDeletePatient(
        int $userId,
        int $actorUserId,
        array $context = []
    ): array {
        $patient = $this->getManageablePatientAccount($userId, $actorUserId);

        if ($patient['deleted_at'] !== null) {
            throw new InvalidArgumentException('Patient is already deleted.');
        }

        $deletedAt = date('Y-m-d H:i:s');
        $this->db->transBegin();

        try {
            $updated = $this->db->table('users')
                ->where('id', $userId)
                ->where('deleted_at', null)
                ->set('deleted_at', $deletedAt)
                ->set('updated_at', $deletedAt)
                ->set('token_version', 'COALESCE(token_version, 0) + 1', false)
                ->update();

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException('Unable to soft-delete patient.');
            }

            $this->auditLogService->record(
                actorUserId: $actorUserId,
                action: 'patient.soft_deleted',
                entityType: 'patient',
                entityId: $userId,
                oldValues: ['deleted_at' => null],
                newValues: ['deleted_at' => $deletedAt],
                ipAddress: $context['ip_address'] ?? null,
                userAgent: $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return [
                'user_id' => $userId,
                'deleted_at' => $deletedAt,
            ];
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Restore a soft-deleted patient account without changing its status.
     */
    public function restorePatient(
        int $userId,
        int $actorUserId,
        array $context = []
    ): array {
        $patient = $this->getManageablePatientAccount($userId, $actorUserId);

        if ($patient['deleted_at'] === null) {
            throw new InvalidArgumentException('Patient is not deleted.');
        }

        $restoredAt = date('Y-m-d H:i:s');
        $this->db->transBegin();

        try {
            $updated = $this->db->table('users')
                ->where('id', $userId)
                ->where('deleted_at IS NOT NULL', null, false)
                ->set('deleted_at', null)
                ->set('updated_at', $restoredAt)
                ->set('token_version', 'COALESCE(token_version, 0) + 1', false)
                ->update();

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException('Unable to restore patient.');
            }

            $this->auditLogService->record(
                actorUserId: $actorUserId,
                action: 'patient.restored',
                entityType: 'patient',
                entityId: $userId,
                oldValues: ['deleted_at' => $patient['deleted_at']],
                newValues: ['deleted_at' => null],
                ipAddress: $context['ip_address'] ?? null,
                userAgent: $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return [
                'user_id' => $userId,
                'deleted_at' => null,
            ];
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Validate and normalize patient profile data.
     */
    private function validateProfileData(
        array $data,
        bool $isCreate
    ): array {
        $allowedFields = [
            'date_of_birth',
            'gender',
            'emergency_contact_name',
            'emergency_contact_phone',
        ];

        // Reject unexpected fields.
        $unexpectedFields = array_diff(
            array_keys($data),
            $allowedFields
        );

        if ($unexpectedFields !== []) {
            throw new InvalidArgumentException(
                'Unexpected patient profile fields: '
                . implode(', ', $unexpectedFields)
            );
        }

        $validated = [];

        foreach ($allowedFields as $field) {
            if (!array_key_exists($field, $data)) {
                if ($isCreate) {
                    $validated[$field] = null;
                }

                continue;
            }

            $value = $data[$field];

            // Nullable fields accept null.
            if ($value === null) {
                $validated[$field] = null;
                continue;
            }

            // Reject arrays, objects, booleans and other non-string values.
            if (!is_string($value)) {
                throw new InvalidArgumentException(
                    ucfirst(str_replace('_', ' ', $field))
                    . ' must be a string or null.'
                );
            }

            $value = trim($value);

            // Normalize empty strings to null.
            if ($value === '') {
                $validated[$field] = null;
                continue;
            }

            switch ($field) {
                case 'date_of_birth':
                    if (!preg_match(
                        '/^\d{4}-\d{2}-\d{2}$/',
                        $value
                    )) {
                        throw new InvalidArgumentException(
                            'Date of birth must use YYYY-MM-DD format.'
                        );
                    }

                    [$year, $month, $day] = array_map(
                        'intval',
                        explode('-', $value)
                    );

                    if (!checkdate($month, $day, $year)) {
                        throw new InvalidArgumentException(
                            'Date of birth is not a valid calendar date.'
                        );
                    }

                    if ($value > date('Y-m-d')) {
                        throw new InvalidArgumentException(
                            'Date of birth cannot be in the future.'
                        );
                    }

                    $validated[$field] = $value;
                    break;

                case 'gender':
                    $value = strtolower($value);

                    $allowedGenders = [
                        'male',
                        'female',
                        'other',
                        'prefer_not_to_say',
                    ];

                    if (!in_array($value, $allowedGenders, true)) {
                        throw new InvalidArgumentException(
                            'Invalid gender value.'
                        );
                    }

                    $validated[$field] = $value;
                    break;

                case 'emergency_contact_name':
                    if (mb_strlen($value) > 150) {
                        throw new InvalidArgumentException(
                            'Emergency contact name cannot exceed 150 characters.'
                        );
                    }

                    if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
                        throw new InvalidArgumentException(
                            'Emergency contact name contains invalid characters.'
                        );
                    }

                    $validated[$field] = $value;
                    break;

                case 'emergency_contact_phone':
                    if (strlen($value) > 20) {
                        throw new InvalidArgumentException(
                            'Emergency contact phone cannot exceed 20 characters.'
                        );
                    }

                    if (!preg_match('/^[0-9+\-\s()]+$/', $value)) {
                        throw new InvalidArgumentException(
                            'Emergency contact phone contains invalid characters.'
                        );
                    }

                    $digits = preg_replace('/\D/', '', $value);

                    if (strlen($digits) < 7 || strlen($digits) > 15) {
                        throw new InvalidArgumentException(
                            'Emergency contact phone must contain between 7 and 15 digits.'
                        );
                    }

                    $validated[$field] = $value;
                    break;
            }
        }

        return $validated;
    }

    /**
     * Commit transaction or throw.
     */
    private function commitOrFail(): void
    {
        if ($this->db->transStatus() === false) {
            throw new RuntimeException(
                'Database transaction failed.'
            );
        }

        if (! $this->db->transCommit()) {
            throw new RuntimeException(
                'Unable to commit database transaction.'
            );
        }
    }

    private function getManageablePatientAccount(
        int $userId,
        int $actorUserId
    ): array {
        if ($userId <= 0 || $actorUserId <= 0) {
            throw new InvalidArgumentException('A valid user ID is required.');
        }

        if ($actorUserId === $userId) {
            throw new \DomainException('You cannot delete or restore your own account here.');
        }

        if (! $this->authorizationService->hasPermission($actorUserId, 'patients.manage')) {
            throw new \DomainException('You do not have permission to manage patients.');
        }

        $patient = $this->db->table('patient_profiles')
            ->select([
                'users.id',
                'users.deleted_at',
            ])
            ->join('users', 'users.id = patient_profiles.user_id', 'inner')
            ->where('users.id', $userId)
            ->get()
            ->getRowArray();

        if ($patient === null) {
            throw new RuntimeException('Patient profile not found.');
        }

        $roleSlugs = $this->db->table('user_roles')
            ->select('roles.slug')
            ->join('roles', 'roles.id = user_roles.role_id', 'inner')
            ->where('user_roles.user_id', $userId)
            ->get()
            ->getResultArray();
        $roles = array_column($roleSlugs, 'slug');

        if (! in_array('patient', $roles, true)) {
            throw new RuntimeException('Patient profile not found.');
        }

        if (array_diff($roles, ['patient']) !== []) {
            throw new \DomainException(
                'Accounts with other roles cannot be managed from the patient list.'
            );
        }

        return $patient;
    }


    /**
     * Return only explicitly approved patient profile fields.
     */
    private function formatProfileResponse(array $profile): array
    {
        $allowedFields = [
            'id',
            'name',
            'email',
            'phone',
            'date_of_birth',
            'gender',
            'emergency_contact_name',
            'emergency_contact_phone',
            'created_at',
            'updated_at',
        ];

        $response = array_intersect_key(
            $profile,
            array_flip($allowedFields)
        );
        $response['has_profile_picture'] =
            is_string($profile['profile_picture'] ?? null)
            && $profile['profile_picture'] !== '';

        return $response;
    }


    /**
     * Verify whether the authenticated user can view a patient profile.
     */
    private function assertCanViewProfile(
        array $profile,
        int $actorUserId
    ): void {
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated user ID is required.'
            );
        }

        // Patients can only view their own profiles.
        if ($this->authorizationService->hasRole(
            $actorUserId,
            'patient'
        )) {
            if ((int) $profile['user_id'] !== $actorUserId) {
                throw new \DomainException(
                    'You are not authorized to access this patient profile.'
                );
            }

            return;
        }

        // Non-patient users need the explicit view permission.
        if (!$this->authorizationService->hasPermission(
            $actorUserId,
            'patients.view'
        )) {
            throw new \DomainException(
                'You do not have permission to view patient profiles.'
            );
        }
    }


    /**
     * Verify whether the authenticated user can update a patient profile.
     */
    private function assertCanUpdateProfile(
        array $profile,
        int $actorUserId
    ): void {
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated user ID is required.'
            );
        }

        // Patient users can only update their own profiles.
        if ($this->authorizationService->hasRole(
            $actorUserId,
            'patient'
        )) {
            if ((int) $profile['user_id'] !== $actorUserId) {
                throw new \DomainException(
                    'You are not authorized to update this patient profile.'
                );
            }

            return;
        }

        // Other users need explicit management permission.
        if (!$this->authorizationService->hasPermission(
            $actorUserId,
            'patients.manage'
        )) {
            throw new \DomainException(
                'You do not have permission to update patient profiles.'
            );
        }
    }


    /**
     * Retrieve and sanitize a profile internally.
     *
     * Authorization must already have been established by the caller.
     */
    private function getProfileResponseInternally(int $profileId): array
    {
        $profile = $this->patientProfileModel
            ->findProfileWithUser($profileId);

        if ($profile === null) {
            throw new RuntimeException(
                'Patient profile not found.'
            );
        }

        return $this->formatProfileResponse($profile);
    }
}