<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeJobReplayOperationsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'operation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'operation_type' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
            ],
            'job_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'payload_hash' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'REQUESTED',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('operation_id', false, true, 'uq_knowledge_job_replay_operations_operation');
        $this->forge->addKey(
            ['operation_type', 'payload_hash'],
            false,
            true,
            'uq_knowledge_job_replay_operations_identity'
        );
        $this->forge->addKey(
            ['job_id', 'status'],
            false,
            false,
            'idx_knowledge_job_replay_operations_job_status'
        );
        $this->forge->addForeignKey(
            'job_id',
            'knowledge_ingestion_jobs',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_job_replay_operations_job'
        );
        $this->forge->createTable('knowledge_job_replay_operations', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_job_replay_operations', true);
    }
}
