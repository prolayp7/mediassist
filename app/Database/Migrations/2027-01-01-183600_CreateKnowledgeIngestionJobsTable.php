<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeIngestionJobsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'stable_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
            ],
            'document_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'document_version_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'target_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'operation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
            ],
            'job_type' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
            ],
            'status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'QUEUED',
            ],
            'attempt_count' => [
                'type' => 'INT',
                'unsigned' => true,
                'default' => 0,
            ],
            'max_attempts' => [
                'type' => 'INT',
                'unsigned' => true,
                'default' => 5,
            ],
            'available_at' => [
                'type' => 'DATETIME',
            ],
            'started_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'lease_owner' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
                'null' => true,
            ],
            'lease_until' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'fencing_token' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'default' => 0,
            ],
            'last_error_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'last_error_details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('stable_id', false, true, 'uq_knowledge_ingestion_jobs_stable');
        $this->forge->addKey('operation_id', false, true, 'uq_knowledge_ingestion_jobs_operation');
        $this->forge->addKey(
            ['status', 'available_at'],
            false,
            false,
            'idx_knowledge_ingestion_jobs_pending'
        );
        $this->forge->addKey(
            ['document_version_id', 'job_type'],
            false,
            false,
            'idx_knowledge_ingestion_jobs_document_type'
        );
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_ingestion_jobs_document'
        );
        $this->forge->addForeignKey(
            'document_version_id',
            'knowledge_document_versions',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_ingestion_jobs_version'
        );
        $this->forge->addForeignKey(
            'target_generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_ingestion_jobs_generation'
        );
        $this->forge->createTable('knowledge_ingestion_jobs', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_ingestion_jobs', true);
    }
}
