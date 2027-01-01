<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddDoctorAvailabilityManagePermission extends Migration
{
    public function up()
    {
        $now = date('Y-m-d H:i:s');

        // Find or create the permission.
        $permission = $this->db
            ->table('permissions')
            ->where('slug', 'doctor.availability.manage')
            ->get()
            ->getRowArray();

        if ($permission === null) {
            $inserted = $this->db
                ->table('permissions')
                ->insert([
                    'name' => 'Manage Doctor Availability',
                    'slug' => 'doctor.availability.manage',
                    'module' => 'doctor',
                    'description' => 'Create, update, and manage doctor availability schedules and exceptions.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            if (!$inserted) {
                throw new RuntimeException(
                    'Unable to create doctor availability permission.'
                );
            }

            $permissionId = (int) $this->db->insertID();
        } else {
            $permissionId = (int) $permission['id'];
        }

        // Find the administrator role.
        $adminRole = $this->db
            ->table('roles')
            ->where('slug', 'admin')
            ->get()
            ->getRowArray();

        if ($adminRole !== null) {
            $roleId = (int) $adminRole['id'];

            // Avoid duplicate role-permission assignments.
            $assignment = $this->db
                ->table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->get()
                ->getRowArray();

            if ($assignment === null) {
                $inserted = $this->db
                    ->table('role_permissions')
                    ->insert([
                        'role_id' => $roleId,
                        'permission_id' => $permissionId,
                        'created_at' => $now,
                    ]);

                if (! $inserted) {
                    throw new RuntimeException(
                        'Unable to assign doctor availability permission.'
                    );
                }

                $userIds = $this->db->table('user_roles')
                    ->select('user_id')
                    ->where('role_id', $roleId)
                    ->get()
                    ->getResultArray();

                $ids = array_values(array_unique(
                    array_map(
                        static fn (array $row): int => (int) $row['user_id'],
                        $userIds
                    )
                ));

                if ($ids !== []) {
                    $updated = $this->db->table('users')
                        ->whereIn('id', $ids)
                        ->set(
                            'token_version',
                            'COALESCE(token_version, 0) + 1',
                            false
                        )
                        ->update();

                    if ($updated === false) {
                        throw new RuntimeException(
                            'Unable to invalidate users after doctor availability permission assignment.'
                        );
                    }
                }
            }
        }
    }

    public function down()
    {
        $permission = $this->db
            ->table('permissions')
            ->where('slug', 'doctor.availability.manage')
            ->get()
            ->getRowArray();

        if ($permission === null) {
            return;
        }

        $permissionId = (int) $permission['id'];
        $assignments = $this->db->table('role_permissions')
            ->where('permission_id', $permissionId)
            ->get()
            ->getResultArray();

        $roleIds = array_values(array_unique(
            array_map(
                static fn (array $row): int => (int) $row['role_id'],
                $assignments
            )
        ));

        $deletedAssignments = $this->db
            ->table('role_permissions')
            ->where('permission_id', $permissionId)
            ->delete();

        if ($deletedAssignments === false) {
            throw new RuntimeException(
                'Unable to remove doctor availability role assignments.'
            );
        }

        foreach ($roleIds as $roleId) {
            $userIds = $this->db->table('user_roles')
                ->select('user_id')
                ->where('role_id', $roleId)
                ->get()
                ->getResultArray();

            $ids = array_values(array_unique(
                array_map(
                    static fn (array $row): int => (int) $row['user_id'],
                    $userIds
                )
            ));

            if ($ids !== []) {
                $updated = $this->db->table('users')
                    ->whereIn('id', $ids)
                    ->set(
                        'token_version',
                        'COALESCE(token_version, 0) + 1',
                        false
                    )
                    ->update();

                if ($updated === false) {
                    throw new RuntimeException(
                        'Unable to invalidate users after doctor availability permission rollback.'
                    );
                }
            }
        }

        $deletedPermission = $this->db
            ->table('permissions')
            ->where('id', (int) $permission['id'])
            ->delete();

        if ($deletedPermission === false) {
            throw new RuntimeException(
                'Unable to remove doctor availability permission.'
            );
        }
    }
}