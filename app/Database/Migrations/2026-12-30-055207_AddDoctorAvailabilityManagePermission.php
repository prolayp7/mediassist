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

        if ($adminRole === null) {
            throw new RuntimeException(
                'Admin role does not exist.'
            );
        }

        $roleId = (int) $adminRole['id'];

        // Avoid duplicate role-permission assignments.
        $assignment = $this->db
            ->table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->get()
            ->getRowArray();

        if ($assignment === null) {
            $this->db
                ->table('role_permissions')
                ->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                ]);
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

        $adminRole = $this->db
            ->table('roles')
            ->where('slug', 'admin')
            ->get()
            ->getRowArray();

        if ($adminRole !== null) {
            $this->db
                ->table('role_permissions')
                ->where('role_id', (int) $adminRole['id'])
                ->where('permission_id', (int) $permission['id'])
                ->delete();
        }

        $this->db
            ->table('permissions')
            ->where('id', (int) $permission['id'])
            ->delete();
    }
}