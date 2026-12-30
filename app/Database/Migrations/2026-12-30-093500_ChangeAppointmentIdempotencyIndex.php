<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class ChangeAppointmentIdempotencyIndex extends Migration
{
    private const TABLE = 'appointments';

    private const GLOBAL_INDEX = 'idempotency_key';

    private const COMPOSITE_INDEX =
        'uq_appointments_created_by_idempotency';

    public function up()
    {
        // Find existing single-column unique indexes on idempotency_key.
        $indexes = $this->db->query("
            SELECT
                INDEX_NAME,
                GROUP_CONCAT(
                    COLUMN_NAME
                    ORDER BY SEQ_IN_INDEX
                ) AS columns_list
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'appointments'
            GROUP BY INDEX_NAME
            HAVING columns_list = 'idempotency_key'
        ")->getResultArray();

        foreach ($indexes as $index) {
            $indexName = str_replace(
                '`',
                '``',
                $index['INDEX_NAME']
            );

            $this->db->query(
                "ALTER TABLE `appointments` DROP INDEX `{$indexName}`"
            );
        }

        // Check whether the composite index already exists.
        $existing = $this->db->query("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'appointments'
              AND INDEX_NAME = ?
            LIMIT 1
        ", [self::COMPOSITE_INDEX])->getRowArray();

        if ($existing === null) {
            $this->db->query("
                ALTER TABLE `appointments`
                ADD UNIQUE KEY `uq_appointments_created_by_idempotency`
                (`created_by_user_id`, `idempotency_key`)
            ");
        }
    }

    public function down()
    {
        $this->db->query("
            ALTER TABLE `appointments`
            DROP INDEX `uq_appointments_created_by_idempotency`
        ");

        $this->db->query("
            ALTER TABLE `appointments`
            ADD UNIQUE KEY `idempotency_key` (`idempotency_key`)
        ");
    }
}