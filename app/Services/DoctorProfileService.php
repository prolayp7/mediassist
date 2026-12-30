<?php

namespace App\Services;

use App\Models\{UserModel,RoleModel,UserRoleModel,DoctorProfileModel,SpecializationModel,DoctorSpecializationModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DoctorProfileService
{
    private BaseConnection $db;

    private UserModel $userModel;
    private RoleModel $roleModel;
    private UserRoleModel $userRoleModel;

    private DoctorProfileModel $doctorProfileModel;
    private SpecializationModel $specializationModel;
    private DoctorSpecializationModel $doctorSpecializationModel;

    private AuditLogService $auditLogService;

    public function __construct(
        ?BaseConnection $db = null,
        ?UserModel $userModel = null,
        ?RoleModel $roleModel = null,
        ?UserRoleModel $userRoleModel = null,
        ?DoctorProfileModel $doctorProfileModel = null,
        ?SpecializationModel $specializationModel = null,
        ?DoctorSpecializationModel $doctorSpecializationModel = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->userModel = $userModel ?? new UserModel();
        $this->roleModel = $roleModel ?? new RoleModel();
        $this->userRoleModel = $userRoleModel ?? new UserRoleModel();

        $this->doctorProfileModel = $doctorProfileModel
            ?? new DoctorProfileModel();

        $this->specializationModel = $specializationModel
            ?? new SpecializationModel();

        $this->doctorSpecializationModel = $doctorSpecializationModel
            ?? new DoctorSpecializationModel();

        $this->auditLogService = $auditLogService
            ?? new AuditLogService();
    }

    /**
     * Register a new doctor.
     *
     * Creates:
     * 1. User account.
     * 2. Doctor role assignment.
     * 3. Doctor profile.
     * 4. Specialization assignments.
     *
     * Initial verification status is always pending.
     */
    public function registerDoctor(
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        $name = trim((string) ($data['name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $phone = trim((string) ($data['phone'] ?? ''));

        $registrationNumber = trim(
            (string) ($data['registration_number'] ?? '')
        );

        $qualification = trim(
            (string) ($data['qualification'] ?? '')
        );

        $experienceYears = $data['experience_years'] ?? 0;
        $consultationFee = $data['consultation_fee'] ?? 0;

        $bio = isset($data['bio'])
            ? trim((string) $data['bio'])
            : null;

        $specializationIds = $data['specialization_ids'] ?? [];

        $this->validateRegistrationData(
            $name,
            $email,
            $password,
            $registrationNumber,
            $qualification,
            $experienceYears,
            $consultationFee,
            $specializationIds
        );

        if ($this->userModel->findByEmail($email) !== null) {
            throw new RuntimeException(
                'An account with this email already exists.'
            );
        }

        if (
            $this->doctorProfileModel
                ->findByRegistrationNumber($registrationNumber) !== null
        ) {
            throw new RuntimeException(
                'This medical registration number already exists.'
            );
        }

        $role = $this->roleModel->findBySlug('doctor');

        if ($role === null) {
            throw new RuntimeException(
                'Doctor role is not configured.'
            );
        }

        $this->validateActiveSpecializations($specializationIds);

        $this->db->transBegin();

        try {
            // 1. Create user account.
            $userId = $this->userModel->insert([
                'name'          => $name,
                'email'         => $email,
                'password_hash' => password_hash(
                    $password,
                    PASSWORD_DEFAULT
                ),
                'phone'         => $phone !== '' ? $phone : null,
                'status'        => 'active',
                'email_verified_at' => null,
            ], true);

            if (! $userId) {
                throw new RuntimeException(
                    'Unable to create doctor user account.'
                );
            }

            $userId = (int) $userId;

            // 2. Assign doctor role.
            if (! $this->userRoleModel->assignRole(
                $userId,
                (int) $role['id']
            )) {
                throw new RuntimeException(
                    'Unable to assign doctor role.'
                );
            }

            // 3. Create doctor profile.
            $doctorProfileId = $this->doctorProfileModel->insert([
                'user_id'             => $userId,
                'registration_number' => $registrationNumber,
                'qualification'       => $qualification,
                'experience_years'    => (int) $experienceYears,
                'consultation_fee'    => $consultationFee,
                'bio'                 => $bio !== '' ? $bio : null,
                'verification_status' => 'pending',
            ], true);

            if (! $doctorProfileId) {
                throw new RuntimeException(
                    'Unable to create doctor profile.'
                );
            }

            $doctorProfileId = (int) $doctorProfileId;

            // 4. Assign specializations.
            $this->syncSpecializations(
                $doctorProfileId,
                $specializationIds
            );

            // 5. Audit registration.
            $this->auditLogService->record(
                $actorUserId,
                'doctor.registered',
                'doctor_profile',
                $doctorProfileId,
                [],
                [
                    'user_id'             => $userId,
                    'registration_number' => $registrationNumber,
                    'verification_status' => 'pending',
                    'specialization_ids'  => $specializationIds,
                ],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getDoctorProfile($doctorProfileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Update doctor profile.
     *
     * Verification status cannot be changed through this method.
     */
    public function updateProfile(
        int $doctorProfileId,
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        $doctor = $this->doctorProfileModel->find($doctorProfileId);

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        $allowedFields = [
            'registration_number',
            'qualification',
            'experience_years',
            'consultation_fee',
            'bio',
        ];

        $unexpectedFields = array_diff(
            array_keys($data),
            $allowedFields
        );

        if ($unexpectedFields !== []) {
            throw new InvalidArgumentException(
                'Unsupported doctor profile fields provided.'
            );
        }

        // ADD STRICT TYPE VALIDATION HERE
        // First reject unsupported fields, then validate the types of accepted fields, and only then build the update payload.
        
        $stringFields = [
            'registration_number',
            'qualification',
            'bio',
        ];

        foreach ($stringFields as $field) {
            if (
                array_key_exists($field, $data)
                && $data[$field] !== null
                && ! is_string($data[$field])
            ) {
                throw new InvalidArgumentException(
                    "Invalid value for {$field}."
                );
            }
        }

        $updates = [];

        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if ($updates === []) {
            throw new InvalidArgumentException(
                'No valid doctor profile fields provided.'
            );
        }

        if (isset($updates['registration_number'])) {
            $updates['registration_number'] = trim(
                (string) $updates['registration_number']
            );

            if ($updates['registration_number'] === '') {
                throw new InvalidArgumentException(
                    'Registration number is required.'
                );
            }

            $existing = $this->doctorProfileModel
                ->where(
                    'registration_number',
                    $updates['registration_number']
                )
                ->where('id !=', $doctorProfileId)
                ->first();

            if ($existing !== null) {
                throw new RuntimeException(
                    'Registration number already exists.'
                );
            }
        }

        if (isset($updates['qualification'])) {
            $updates['qualification'] = trim(
                (string) $updates['qualification']
            );

            if ($updates['qualification'] === '') {
                throw new InvalidArgumentException(
                    'Qualification is required.'
                );
            }
        }

        if (isset($updates['experience_years'])) {
            if (
                filter_var(
                    $updates['experience_years'],
                    FILTER_VALIDATE_INT
                ) === false
                || (int) $updates['experience_years'] < 0
                || (int) $updates['experience_years'] > 100
            ) {
                throw new InvalidArgumentException(
                    'Invalid experience years.'
                );
            }

            $updates['experience_years'] = (int) $updates['experience_years'];
        }

        if (isset($updates['consultation_fee'])) {
            $fee = $updates['consultation_fee'];

            if (
                ! is_numeric($fee)
                || ! is_finite((float) $fee)
                || (float) $fee < 0
                || (float) $fee > 99999999.99
                || ! preg_match(
                    '/^\d{1,8}(\.\d{1,2})?$/',
                    (string) $fee
                )
            ) {
                throw new InvalidArgumentException(
                    'Invalid consultation fee.'
                );
            }

            $updates['consultation_fee'] = $fee;
        }

        if (isset($updates['bio'])) {
            $updates['bio'] = trim((string) $updates['bio']);
        }

        $this->db->transBegin();

        try {
            if (! $this->doctorProfileModel->update(
                $doctorProfileId,
                $updates
            )) {
                throw new RuntimeException(
                    'Unable to update doctor profile.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'doctor.profile_updated',
                'doctor_profile',
                $doctorProfileId,
                $doctor,
                $updates,
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getDoctorProfile($doctorProfileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Verify or reject a doctor.
     *
     * Administrative operation.
     */
    public function verifyDoctor(
        int $doctorProfileId,
        string $verificationStatus,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if (
            ! in_array(
                $verificationStatus,
                ['verified', 'rejected'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid verification status.'
            );
        }

        $doctor = $this->doctorProfileModel->find($doctorProfileId);

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        if ($doctor['verification_status'] === $verificationStatus) {
            return $this->getDoctorProfile($doctorProfileId);
        }

        $this->db->transBegin();

        try {
            if (! $this->doctorProfileModel->update(
                $doctorProfileId,
                [
                    'verification_status' => $verificationStatus,
                ]
            )) {
                throw new RuntimeException(
                    'Unable to update doctor verification status.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'doctor.verification_changed',
                'doctor_profile',
                $doctorProfileId,
                [
                    'verification_status' => $doctor['verification_status'],
                ],
                [
                    'verification_status' => $verificationStatus,
                ],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getDoctorProfile($doctorProfileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /**
     * Replace all doctor specializations.
     *
     * Existing assignments are replaced transactionally.
     */
    public function updateSpecializations(
        int $doctorProfileId,
        array $specializationIds,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        $doctor = $this->doctorProfileModel->find($doctorProfileId);

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        $specializationIds = $this->normalizeIds($specializationIds);

        $this->validateActiveSpecializations($specializationIds);

        $oldSpecializations = $this->doctorSpecializationModel
            ->getDoctorSpecializations($doctorProfileId);

        $oldIds = array_map(
            static fn(array $item): int => (int) $item['id'],
            $oldSpecializations
        );

        sort($oldIds);

        $this->db->transBegin();

        try {
            $this->syncSpecializations(
                $doctorProfileId,
                $specializationIds
            );

            $newIds = $specializationIds;
            sort($newIds);

            $this->auditLogService->record(
                $actorUserId,
                'doctor.specializations_updated',
                'doctor_profile',
                $doctorProfileId,
                [
                    'specialization_ids' => $oldIds,
                ],
                [
                    'specialization_ids' => $newIds,
                ],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();

            return $this->getDoctorProfile($doctorProfileId);

        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    public function softDeleteDoctor(
        int $userId,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if ($actorUserId === null || $actorUserId === $userId) {
            throw new \DomainException(
                'You cannot delete your own doctor account.'
            );
        }

        $account = $this->getManageableDoctorAccount($userId);

        if ($account['deleted_at'] !== null) {
            return $account;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->transBegin();

        try {
            $updated = $this->db->table('users')
                ->where('id', $userId)
                ->where('deleted_at', null)
                ->set('deleted_at', $now)
                ->set('updated_at', $now)
                ->set('token_version', 'COALESCE(token_version, 0) + 1', false)
                ->update();

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to delete doctor account.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'doctor.soft_deleted',
                'doctor_profile',
                (int) $account['doctor_profile_id'],
                ['deleted_at' => null],
                ['deleted_at' => $now],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();
            $account['deleted_at'] = $now;

            return $account;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    public function restoreDoctor(
        int $userId,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if ($actorUserId === null || $actorUserId === $userId) {
            throw new \DomainException(
                'You cannot restore your own doctor account.'
            );
        }

        $account = $this->getManageableDoctorAccount($userId);

        if ($account['deleted_at'] === null) {
            return $account;
        }

        $now = date('Y-m-d H:i:s');
        $previousDeletedAt = $account['deleted_at'];
        $this->db->transBegin();

        try {
            $updated = $this->db->table('users')
                ->where('id', $userId)
                ->where('deleted_at IS NOT NULL', null, false)
                ->set('deleted_at', null)
                ->set('updated_at', $now)
                ->set('token_version', 'COALESCE(token_version, 0) + 1', false)
                ->update();

            if ($updated === false || $this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'Unable to restore doctor account.'
                );
            }

            $this->auditLogService->record(
                $actorUserId,
                'doctor.restored',
                'doctor_profile',
                (int) $account['doctor_profile_id'],
                ['deleted_at' => $previousDeletedAt],
                ['deleted_at' => null],
                [],
                $context['ip_address'] ?? null,
                $context['user_agent'] ?? null
            );

            $this->commitOrFail();
            $account['deleted_at'] = null;

            return $account;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * Retrieve doctor profile with user and specialization details.
     */
    public function getDoctorProfile(int $doctorProfileId): array
    {
        $doctor = $this->doctorProfileModel->find($doctorProfileId);

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        $user = $this->userModel->findPublicById(
            (int) $doctor['user_id']
        );

        return [
            'doctor' => $doctor,
            'user' => $user,
            'specializations' => $this->doctorSpecializationModel
                ->getDoctorSpecializations($doctorProfileId),
        ];
    }

    private function getManageableDoctorAccount(int $userId): array
    {
        $account = $this->db->table('users u')
            ->select([
                'u.id AS user_id',
                'u.deleted_at',
                'dp.id AS doctor_profile_id',
            ])
            ->join('doctor_profiles dp', 'dp.user_id = u.id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('u.id', $userId)
            ->where('r.slug', 'doctor')
            ->get()
            ->getRowArray();

        if ($account === null) {
            throw new RuntimeException('Doctor account not found.');
        }

        $hasAdditionalRole = $this->db->table('user_roles ur')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('ur.user_id', $userId)
            ->where('r.slug !=', 'doctor')
            ->countAllResults() > 0;

        if ($hasAdditionalRole) {
            throw new \DomainException(
                'Doctor accounts with additional roles cannot be changed here.'
            );
        }

        return $account;
    }

    /**
     * Validate doctor registration input.
     */
    private function validateRegistrationData(
        string $name,
        string $email,
        string $password,
        string $registrationNumber,
        string $qualification,
        mixed $experienceYears,
        mixed $consultationFee,
        mixed $specializationIds
    ): void {
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException(
                'Valid doctor name is required.'
            );
        }

        if (
            ! filter_var($email, FILTER_VALIDATE_EMAIL)
            || mb_strlen($email) > 255
        ) {
            throw new InvalidArgumentException(
                'Valid email address is required.'
            );
        }

        if (mb_strlen($password) < 12 || mb_strlen($password) > 128) {
            throw new InvalidArgumentException(
                'Password must contain between 12 and 128 characters.'
            );
        }

        if ($phone !== '' && (mb_strlen($phone) > 20 || ! preg_match('/^[0-9+\-\s()]+$/', $phone))) {
            throw new InvalidArgumentException(
                'Invalid phone number.'
            );
        }

        if ($bio !== null && mb_strlen($bio) > 10000) {
            throw new InvalidArgumentException(
                'Doctor biography is too long.'
            );
        }

        if ($registrationNumber === '' || mb_strlen($registrationNumber) > 100) {
            throw new InvalidArgumentException(
                'Valid medical registration number is required.'
            );
        }

        if (
            $qualification === ''
            || mb_strlen($qualification) > 255
        ) {
            throw new InvalidArgumentException(
                'Valid qualification is required.'
            );
        }

        if (
            filter_var($experienceYears, FILTER_VALIDATE_INT) === false
            || (int) $experienceYears < 0
            || (int) $experienceYears > 100
        ) {
            throw new InvalidArgumentException(
                'Invalid experience years.'
            );
        }

        if (! is_numeric($consultationFee) || ! is_finite((float) $consultationFee) || (float) $consultationFee < 0 || (float) $consultationFee > 99999999.99 || ! preg_match( '/^\d{1,8}(\.\d{1,2})?$/',(string) $consultationFee)
        ) {
            throw new InvalidArgumentException(
                'Consultation fee must be a valid amount with up to two decimal places.'
            );
        }

        if (! is_array($specializationIds)) {
            throw new InvalidArgumentException(
                'Specialization IDs must be an array.'
            );
        }
    }

    /**
     * Normalize and validate specialization IDs.
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            if (
                filter_var($id, FILTER_VALIDATE_INT) === false
                || (int) $id <= 0
            ) {
                throw new InvalidArgumentException(
                    'Invalid specialization ID.'
                );
            }

            $normalized[] = (int) $id;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Ensure all requested specializations exist and are active.
     */
    private function validateActiveSpecializations(array $ids): void
    {
        $ids = $this->normalizeIds($ids);

        if ($ids === []) {
            return;
        }

        $count = $this->specializationModel
            ->whereIn('id', $ids)
            ->where('status', 'active')
            ->countAllResults();

        if ($count !== count($ids)) {
            throw new InvalidArgumentException(
                'One or more specializations are invalid or inactive.'
            );
        }
    }

    /**
     * Replace specialization assignments.
     */
    private function syncSpecializations(
        int $doctorProfileId,
        array $specializationIds
    ): void {
        $specializationIds = $this->normalizeIds($specializationIds);

        $this->doctorSpecializationModel
            ->where('doctor_profile_id', $doctorProfileId)
            ->delete();

        if ($specializationIds === []) {
            return;
        }

        $rows = [];

        foreach ($specializationIds as $specializationId) {
            $rows[] = [
                'doctor_profile_id' => $doctorProfileId,
                'specialization_id' => $specializationId,
                'created_at'        => date('Y-m-d H:i:s'),
            ];
        }

        if ($this->doctorSpecializationModel->insertBatch($rows) === false) {
            throw new RuntimeException(
                'Unable to assign doctor specializations.'
            );
        }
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


    /**
     * Retrieve publicly visible doctor information.
     */
    public function getPublicDoctorProfile(int $doctorProfileId): array
    {
        $doctor = $this->doctorProfileModel
            ->where('verification_status', 'verified')
            ->where('id', $doctorProfileId)
            ->first();

        if ($doctor === null) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        $user = $this->userModel->findPublicById(
            (int) $doctor['user_id']
        );

        if (
            $user === null
            || ($user['status'] ?? null) !== 'active'
        ) {
            throw new RuntimeException(
                'Doctor profile not found.'
            );
        }

        return [
            'doctor' => [
                'id' => (int) $doctor['id'],
                'qualification' => $doctor['qualification'],
                'experience_years' => (int) $doctor['experience_years'],
                'consultation_fee' => $doctor['consultation_fee'],
                'bio' => $doctor['bio'],
            ],
            'user' => [
                'id' => (int) $user['id'],
                'name' => $user['name'],
            ],
            'specializations' => $this->doctorSpecializationModel
                ->getDoctorSpecializations($doctorProfileId),
        ];
    }
}