<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class ChangeAppointmentIdempotencyIndex extends Migration
{
    private const TABLE = 'appointments';

    private const GLOBAL_INDEX = 'idempotency_key';

    private const COMPOSITE_INDEX =
        'uq_appointments_created_by_idempotency';

    private const ROLLBACK_SUPPORT_INDEX =
        'idx_appointments_created_by_user_id_rollback';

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
              AND TABLE_NAME = ?
            GROUP BY INDEX_NAME
            HAVING columns_list = 'idempotency_key'
        ", [self::TABLE])->getResultArray();

        foreach ($indexes as $index) {
            $this->dropIndex($index['INDEX_NAME']);
        }

        // Check whether the composite index already exists.
        if (! $this->indexExists(self::COMPOSITE_INDEX)) {
            $this->db->query("
                ALTER TABLE `appointments`
                ADD UNIQUE KEY `uq_appointments_created_by_idempotency`
                (`created_by_user_id`, `idempotency_key`)
            ");
        }

        // The composite key now supports the foreign key, so remove the
        // temporary index created by down() if it is present.
        if (
            $this->indexExists(self::COMPOSITE_INDEX)
            && $this->hasRollbackSupportIndex()
        ) {
            $this->dropIndex(self::ROLLBACK_SUPPORT_INDEX);
        }
    }

    public function down()
    {
        if ($this->indexExists(self::COMPOSITE_INDEX)) {
            if (! $this->hasSupportingCreatedByIndex()) {
                if ($this->indexExists(self::ROLLBACK_SUPPORT_INDEX)) {
                    throw new RuntimeException(
                        'Rollback support index name is already in use.'
                    );
                }

                $this->db->query("
                    ALTER TABLE `appointments`
                    ADD INDEX `idx_appointments_created_by_user_id_rollback`
                    (`created_by_user_id`)
                ");
            }

            $this->dropIndex(self::COMPOSITE_INDEX);
        }

        if (! $this->hasUniqueSingleColumnIndex(self::GLOBAL_INDEX)) {
            $this->db->query("
                ALTER TABLE `appointments`
                ADD UNIQUE KEY `idempotency_key` (`idempotency_key`)
            ");
        }
    }

    private function indexExists(string $indexName): bool
    {
        return $this->db->query("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND INDEX_NAME = ?
            LIMIT 1
        ", [self::TABLE, $indexName])->getRowArray() !== null;
    }

    private function hasSupportingCreatedByIndex(): bool
    {
        return $this->db->query("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = 'created_by_user_id'
              AND SEQ_IN_INDEX = 1
              AND INDEX_NAME <> ?
              AND INDEX_TYPE = 'BTREE'
            LIMIT 1
        ", [self::TABLE, self::COMPOSITE_INDEX])->getRowArray() !== null;
    }

    private function hasRollbackSupportIndex(): bool
    {
        return $this->db->query("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND INDEX_NAME = ?
            GROUP BY INDEX_NAME
            HAVING GROUP_CONCAT(
                COLUMN_NAME
                ORDER BY SEQ_IN_INDEX
            ) = 'created_by_user_id'
               AND MAX(NON_UNIQUE) = 1
            LIMIT 1
        ", [self::TABLE, self::ROLLBACK_SUPPORT_INDEX])
            ->getRowArray() !== null;
    }

    private function hasUniqueSingleColumnIndex(string $column): bool
    {
        return $this->db->query("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
            GROUP BY INDEX_NAME
            HAVING GROUP_CONCAT(
                COLUMN_NAME
                ORDER BY SEQ_IN_INDEX
            ) = ?
               AND MAX(NON_UNIQUE) = 0
               AND MAX(SUB_PART) IS NULL
            LIMIT 1
        ", [self::TABLE, $column])->getRowArray() !== null;
    }

    private function dropIndex(string $indexName): void
    {
        $escapedIndexName = str_replace('`', '``', $indexName);

        $this->db->query(
            "ALTER TABLE `appointments` DROP INDEX `{$escapedIndexName}`"
        );
    }
}