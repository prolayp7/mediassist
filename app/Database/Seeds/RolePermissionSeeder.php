<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run()
    {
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
                'knowledge.manage',
                'audit.view',
            ],

            'doctor' => [
                'doctors.view',
                'patients.view',
                'appointments.view',
                'consultations.view',
                'consultations.manage',
            ],

            'patient' => [
                'doctors.view',
                'appointments.view',
                'appointments.create',
                'appointments.cancel',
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
                    $builder->insert([
                        'role_id'       => $roleId,
                        'permission_id' => $permissionId,
                        'created_at'    => date('Y-m-d H:i:s'),
                    ]);
                }
            }
        }
    }
}