<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddAccessControlForeignKeys extends Migration
{
    private const FOREIGN_KEYS = [
        [
            'table' => 'role_permissions',
            'column' => 'role_id',
            'referenced_table' => 'roles',
            'referenced_column' => 'id',
            'name' => 'fk_access_role_permissions_role',
        ],
        [
            'table' => 'role_permissions',
            'column' => 'permission_id',
            'referenced_table' => 'permissions',
            'referenced_column' => 'id',
            'name' => 'fk_access_role_permissions_permission',
        ],
        [
            'table' => 'user_roles',
            'column' => 'user_id',
            'referenced_table' => 'users',
            'referenced_column' => 'id',
            'name' => 'fk_access_user_roles_user',
        ],
        [
            'table' => 'user_roles',
            'column' => 'role_id',
            'referenced_table' => 'roles',
            'referenced_column' => 'id',
            'name' => 'fk_access_user_roles_role',
        ],
    ];

    public function up()
    {
        foreach (self::FOREIGN_KEYS as $foreignKey) {
            if ($this->findForeignKeyName($foreignKey) !== null) {
                continue;
            }

            $this->forge->addForeignKey(
                $foreignKey['column'],
                $foreignKey['referenced_table'],
                $foreignKey['referenced_column'],
                'CASCADE',
                'CASCADE',
                $foreignKey['name']
            );

            if (! $this->forge->processIndexes($foreignKey['table'])) {
                throw new RuntimeException(
                    'Unable to add an access-control foreign key.'
                );
            }
        }
    }

    public function down()
    {
        foreach (array_reverse(self::FOREIGN_KEYS) as $foreignKey) {
            $constraintName = $this->findForeignKeyName($foreignKey);

            // Preserve constraints created by the original migrations.
            if ($constraintName !== $foreignKey['name']) {
                continue;
            }

            if (! $this->forge->dropForeignKey(
                $foreignKey['table'],
                $constraintName
            )) {
                throw new RuntimeException(
                    'Unable to remove an access-control foreign key.'
                );
            }
        }
    }

    private function findForeignKeyName(array $foreignKey): ?string
    {
        $row = $this->db->query("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
              AND REFERENCED_TABLE_NAME = ?
              AND REFERENCED_COLUMN_NAME = ?
            LIMIT 1
        ", [
            $this->db->DBPrefix . $foreignKey['table'],
            $foreignKey['column'],
            $this->db->DBPrefix . $foreignKey['referenced_table'],
            $foreignKey['referenced_column'],
        ])->getRowArray();

        return $row === null ? null : $row['CONSTRAINT_NAME'];
    }
}
