<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
class RolePermissionSeeder extends Seeder
{
    public function run()
    {
        if (! $this->db->transBegin()) {
            throw new \RuntimeException(
                'Unable to begin role-permission seeding transaction.'
            );
        }

        try {
        $rolePermissions = [
            'super-admin' => [
                '*',
            ],

            'admin' => [
                'users.view',
                'users.create',
                'users.update',
                'users.deactivate',

                'roles.view',
                'roles.manage',
                'permissions.view',

                'doctors.view',
                'doctors.manage',
                'doctor.availability.manage',

                'patients.view',
                'patients.manage',

                'appointments.view',
                'appointments.create',
                'appointments.update',
                'appointments.cancel',

                'consultations.view',
                'consultations.manage',

                'reports.view',
                'settings.manage',
                'audit.view',
                'knowledge.query',
                'knowledge.query.staff',
                'agent.text.use',
                'agent.voice.use',
            ],

            'doctor' => [
                'doctors.view',
                'patients.view',
                'appointments.view',
                'consultations.view',
                'consultations.manage',
                'knowledge.query',
                'knowledge.query.staff',
                'agent.text.use',
                'agent.voice.use',
            ],

            'patient' => [
                'doctors.view',
                'appointments.view',
                'appointments.create',
                'appointments.cancel',
                'knowledge.query',
                'agent.text.use',
                'agent.voice.use',
            ],
        ];

        $roles = $this->db->table('roles')
            ->get()
            ->getResultArray();

        $permissions = $this->db->table('permissions')
            ->get()
            ->getResultArray();

        $roleMap = [];
        $permissionMap = [];

        foreach ($roles as $role) {
            $roleMap[$role['slug']] = $role['id'];
        }

        foreach ($permissions as $permission) {
            $permissionMap[$permission['slug']] = $permission['id'];
        }

        $builder = $this->db->table('role_permissions');

        foreach ($rolePermissions as $roleSlug => $permissionSlugs) {

            if (!isset($roleMap[$roleSlug])) {
                continue;
            }

            $roleId = $roleMap[$roleSlug];

            // Super Admin receives every permission.
            if (in_array('*', $permissionSlugs, true)) {
                $permissionSlugs = array_keys($permissionMap);
            }

            foreach ($permissionSlugs as $permissionSlug) {

                if (!isset($permissionMap[$permissionSlug])) {
                    continue;
                }

                $permissionId = $permissionMap[$permissionSlug];

                $existing = $builder
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permissionId)
                    ->get()
                    ->getRowArray();

                if (!$existing) {
                    $inserted = $builder->insert([
                        'role_id'       => $roleId,
                        'permission_id' => $permissionId,
                        'created_at'    => date('Y-m-d H:i:s'),
                    ]);
                    if ($inserted === false) {
                        throw new \RuntimeException(
                            'Unable to seed role-permission assignment.'
                        );
                    }
                    if (str_starts_with($permissionSlug, 'knowledge.')) {
                        $this->invalidateUsersForRole($roleId);
                    }
                }
            }
        }

        // Remove management access from every non-Superadmin role.
        $managePermission = $this->db->table('permissions')
            ->where('slug', 'knowledge.manage')
            ->get()
            ->getRowArray();

        $patientRole = $this->db->table('roles')
            ->where('slug', 'patient')
            ->get()
            ->getRowArray();

        $staffQueryPermission = $this->db->table('permissions')
            ->where('slug', 'knowledge.query.staff')
            ->get()
            ->getRowArray();

        if ($managePermission !== null) {
            $managePermissionId = (int) $managePermission['id'];

            $nonSuperAdminRoles = $this->db->table('roles')
                ->where('slug !=', 'super-admin')
                ->get()
                ->getResultArray();

            foreach ($nonSuperAdminRoles as $role) {
                $existing = $this->db->table('role_permissions')
                    ->where('role_id', (int) $role['id'])
                    ->where('permission_id', $managePermissionId)
                    ->get()
                    ->getRowArray();

                if ($existing !== null) {
                    $deleted = $this->db->table('role_permissions')
                        ->where('role_id', (int) $role['id'])
                        ->where('permission_id', $managePermissionId)
                        ->delete();
                    if ($deleted === false) {
                        throw new \RuntimeException(
                            'Unable to remove RAG management permission.'
                        );
                    }
                    $this->invalidateUsersForRole((int) $role['id']);
                }
            }
        }

        // Patient users must never receive staff knowledge scope.
        if (
            $patientRole !== null
            && $staffQueryPermission !== null
        ) {
            $existing = $this->db->table('role_permissions')
                ->where('role_id', (int) $patientRole['id'])
                ->where('permission_id', (int) $staffQueryPermission['id'])
                ->get()
                ->getRowArray();

            if ($existing !== null) {
                $deleted = $this->db->table('role_permissions')
                    ->where('role_id', (int) $patientRole['id'])
                    ->where('permission_id', (int) $staffQueryPermission['id'])
                    ->delete();
                if ($deleted === false) {
                    throw new \RuntimeException(
                        'Unable to remove patient staff knowledge permission.'
                    );
                }
                $this->invalidateUsersForRole((int) $patientRole['id']);
            }
        }

        if (! $this->db->transCommit()) {
            throw new \RuntimeException(
                'Unable to commit role-permission seeding.'
            );
        }
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function invalidateUsersForRole(int $roleId): void
    {
        $assignments = $this->db->table('user_roles')
            ->select('user_id')
            ->where('role_id', $roleId)
            ->get()
            ->getResultArray();

        $userIds = array_values(array_unique(
            array_map(
                static fn (array $row): int => (int) $row['user_id'],
                $assignments
            )
        ));

        if ($userIds === []) {
            return;
        }

        $updated = $this->db->table('users')
            ->whereIn('id', $userIds)
            ->set(
                'token_version',
                'COALESCE(token_version, 0) + 1',
                false
            )
            ->update();

        if ($updated === false) {
            throw new \RuntimeException(
                'Unable to invalidate users after role-permission seeding.'
            );
        }
    }
}