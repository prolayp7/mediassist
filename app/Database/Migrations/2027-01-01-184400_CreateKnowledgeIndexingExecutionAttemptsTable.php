<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class CreateKnowledgeIndexingExecutionAttemptsTable extends Migration
{
    public function up()
    {
        if (!$this->db->fieldExists(
            'legacy_execution_unresolved',
            'knowledge_ingestion_outbox'
        )) {
            $this->forge->addColumn('knowledge_ingestion_outbox', [
                'legacy_execution_unresolved' => [
                    'type' => 'TINYINT',
                    'unsigned' => true,
                    'default' => 0,
                    'after' => 'fencing_token',
                ],
            ]);
        }

        if (!$this->indexExists(
            'knowledge_ingestion_outbox',
            'idx_knowledge_outbox_legacy_execution'
        )) {
            $this->forge->addKey(
                ['job_id', 'legacy_execution_unresolved'],
                false,
                false,
                'idx_knowledge_outbox_legacy_execution'
            );
            $this->forge->processIndexes('knowledge_ingestion_outbox');
        }
        if (!$this->indexExists(
            'knowledge_ingestion_outbox',
            'uq_knowledge_outbox_id_job'
        )) {
            $this->forge->addKey(
                ['id', 'job_id'],
                false,
                true,
                'uq_knowledge_outbox_id_job'
            );
            $this->forge->processIndexes('knowledge_ingestion_outbox');
        }

        $this->db->query("
            UPDATE knowledge_ingestion_outbox o
            INNER JOIN knowledge_ingestion_jobs j ON j.id = o.job_id
            SET o.legacy_execution_unresolved = 1
            WHERE o.delivery_status <> 'PENDING'
               OR o.attempt_count > 0
               OR o.fencing_token > 0
               OR o.lease_owner IS NOT NULL
               OR o.lease_expires_at IS NOT NULL
               OR o.published_at IS NOT NULL
               OR j.status <> 'QUEUED'
               OR j.attempt_count > 0
        ");

        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'execution_attempt_uuid' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'outbox_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'job_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'active_job_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'correlation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'claim_owner' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'fencing_token' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'claim_attempt' => [
                'type' => 'INT',
                'unsigned' => true,
            ],
            'execution_state' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
            ],
            'failure_classification' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
                'null' => true,
            ],
            'credentials_issued_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'started_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'heartbeat_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'terminal_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(
            'execution_attempt_uuid',
            false,
            true,
            'uq_knowledge_execution_attempt_uuid'
        );
        $this->forge->addKey(
            ['outbox_id', 'claim_attempt'],
            false,
            true,
            'uq_knowledge_execution_attempt_claim'
        );
        $this->forge->addKey(
            'active_job_id',
            false,
            true,
            'uq_knowledge_execution_attempt_active_job'
        );
        $this->forge->addKey(
            ['job_id', 'execution_state', 'id'],
            false,
            false,
            'idx_knowledge_execution_attempt_job_state'
        );
        $this->forge->addForeignKey(
            ['outbox_id', 'job_id'],
            'knowledge_ingestion_outbox',
            ['id', 'job_id'],
            'RESTRICT',
            'RESTRICT',
            'fk_knowledge_execution_attempt_outbox_job'
        );
        if (!$this->db->tableExists(
            'knowledge_indexing_execution_attempts'
        )) {
            $this->forge->createTable(
                'knowledge_indexing_execution_attempts',
                true,
                ['ENGINE' => 'InnoDB']
            );
        } else {
            $this->db->query(
                'ALTER TABLE knowledge_indexing_execution_attempts
                 DROP FOREIGN KEY fk_knowledge_execution_attempt_outbox_job'
            );
            $this->db->query("
                ALTER TABLE knowledge_indexing_execution_attempts
                ADD CONSTRAINT fk_knowledge_execution_attempt_outbox_job
                FOREIGN KEY (outbox_id, job_id)
                REFERENCES knowledge_ingestion_outbox (id, job_id)
                ON DELETE RESTRICT
                ON UPDATE RESTRICT
            ");
        }

        if (!$this->constraintExists(
            'knowledge_indexing_execution_attempts',
            'chk_knowledge_execution_attempt_state'
        )) {
            $this->db->query("
                ALTER TABLE knowledge_indexing_execution_attempts
                ADD CONSTRAINT chk_knowledge_execution_attempt_state
                CHECK (execution_state IN (
                    'PREPARED',
                    'STARTED',
                    'RUNNING',
                    'COMPLETED',
                    'FAILURE_ACCEPTED',
                    'OUTCOME_UNKNOWN',
                    'RESOLVED_NOT_EXECUTED',
                    'RESOLVED_STOPPED'
                ))
            ");
        }
        if (!$this->constraintExists(
            'knowledge_indexing_execution_attempts',
            'chk_knowledge_execution_attempt_active_slot'
        )) {
            $this->db->query("
                ALTER TABLE knowledge_indexing_execution_attempts
                ADD CONSTRAINT chk_knowledge_execution_attempt_active_slot
                CHECK (
                    (
                        execution_state IN (
                            'PREPARED',
                            'STARTED',
                            'RUNNING',
                            'OUTCOME_UNKNOWN'
                        )
                        AND active_job_id = job_id
                        AND terminal_at IS NULL
                    )
                    OR (
                        execution_state IN (
                            'COMPLETED',
                            'FAILURE_ACCEPTED',
                            'RESOLVED_NOT_EXECUTED',
                            'RESOLVED_STOPPED'
                        )
                        AND active_job_id IS NULL
                        AND terminal_at IS NOT NULL
                    )
                )
            ");
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return $this->db->query(
            'SELECT 1
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND INDEX_NAME = ?
             LIMIT 1',
            [$table, $index]
        )->getNumRows() > 0;
    }

    private function constraintExists(string $table, string $constraint): bool
    {
        return $this->db->query(
            'SELECT 1
             FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND CONSTRAINT_NAME = ?
             LIMIT 1',
            [$table, $constraint]
        )->getNumRows() > 0;
    }

    public function down()
    {
        $attemptsExist = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )->countAllResults() > 0;
        $legacyClaimsExist = $this->db->table('knowledge_ingestion_outbox')
            ->where('legacy_execution_unresolved', 1)
            ->countAllResults() > 0;

        if ($attemptsExist || $legacyClaimsExist) {
            throw new RuntimeException(
                'Execution-attempt history or quarantined legacy claims '
                . 'exist; rollback would remove redispatch protection.'
            );
        }

        $this->forge->dropTable(
            'knowledge_indexing_execution_attempts',
            true
        );
        $this->forge->dropKey(
            'knowledge_ingestion_outbox',
            'idx_knowledge_outbox_legacy_execution'
        );
        $this->forge->dropKey(
            'knowledge_ingestion_outbox',
            'uq_knowledge_outbox_id_job'
        );
        $this->forge->dropColumn(
            'knowledge_ingestion_outbox',
            'legacy_execution_unresolved'
        );
    }
}
