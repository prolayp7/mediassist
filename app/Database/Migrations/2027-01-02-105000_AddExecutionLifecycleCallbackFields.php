<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class AddExecutionLifecycleCallbackFields extends Migration
{
    public function up()
    {
        $this->forge->addColumn(
            'knowledge_indexing_execution_attempts',
            [
                'last_progress_sequence' => [
                    'type' => 'INT',
                    'unsigned' => true,
                    'default' => 0,
                    'after' => 'heartbeat_at',
                ],
            ]
        );

        $this->db->query(
            'ALTER TABLE knowledge_indexing_execution_attempts
             DROP CHECK chk_knowledge_execution_attempt_state'
        );
        $this->db->query(
            'ALTER TABLE knowledge_indexing_execution_attempts
             DROP CHECK chk_knowledge_execution_attempt_active_slot'
        );
        $this->db->query("
            ALTER TABLE knowledge_indexing_execution_attempts
            ADD CONSTRAINT chk_knowledge_execution_attempt_state
            CHECK (execution_state IN (
                'PREPARED',
                'STARTED',
                'RUNNING',
                'FAILURE_REPORTED',
                'COMPLETED',
                'FAILURE_ACCEPTED',
                'OUTCOME_UNKNOWN',
                'RESOLVED_NOT_EXECUTED',
                'RESOLVED_STOPPED'
            ))
        ");
        $this->db->query("
            ALTER TABLE knowledge_indexing_execution_attempts
            ADD CONSTRAINT chk_knowledge_execution_attempt_active_slot
            CHECK (
                (
                    execution_state IN (
                        'PREPARED',
                        'STARTED',
                        'RUNNING',
                        'FAILURE_REPORTED',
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

    public function down()
    {
        $failureReportsExist = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )
            ->where('execution_state', 'FAILURE_REPORTED')
            ->countAllResults() > 0;
        $progressExists = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )
            ->where('last_progress_sequence >', 0)
            ->countAllResults() > 0;

        if ($failureReportsExist || $progressExists) {
            throw new RuntimeException(
                'Execution callback history exists; rollback would discard it.'
            );
        }

        $this->db->query(
            'ALTER TABLE knowledge_indexing_execution_attempts
             DROP CHECK chk_knowledge_execution_attempt_state'
        );
        $this->db->query(
            'ALTER TABLE knowledge_indexing_execution_attempts
             DROP CHECK chk_knowledge_execution_attempt_active_slot'
        );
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
        $this->forge->dropColumn(
            'knowledge_indexing_execution_attempts',
            'last_progress_sequence'
        );
    }
}
