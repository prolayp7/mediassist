<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddIndexingOperationIdentityToJobs extends Migration
{
    public function up()
    {
        $this->forge->addColumn('knowledge_ingestion_jobs', [
            'correlation_id' => [
                'type' => 'CHAR',
                'constraint' => 36,
                'null' => true,
                'after' => 'operation_id',
            ],
            'organization_id' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
                'null' => true,
                'after' => 'correlation_id',
            ],
            'contract_version' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'null' => true,
                'after' => 'organization_id',
            ],
            'expected_content_hash' => [
                'type' => 'CHAR',
                'constraint' => 64,
                'null' => true,
                'after' => 'contract_version',
            ],
            'expected_byte_length' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
                'after' => 'expected_content_hash',
            ],
            'expected_chunk_count' => [
                'type' => 'INT',
                'unsigned' => true,
                'null' => true,
                'after' => 'expected_byte_length',
            ],
            'embedding_model' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
                'null' => true,
                'after' => 'expected_chunk_count',
            ],
            'embedding_config_fingerprint' => [
                'type' => 'CHAR',
                'constraint' => 64,
                'null' => true,
                'after' => 'embedding_model',
            ],
            'chunker_config_fingerprint' => [
                'type' => 'CHAR',
                'constraint' => 64,
                'null' => true,
                'after' => 'embedding_config_fingerprint',
            ],
            'vector_config_fingerprint' => [
                'type' => 'CHAR',
                'constraint' => 64,
                'null' => true,
                'after' => 'chunker_config_fingerprint',
            ],
        ]);

        $this->forge->addKey(
            ['target_generation_id', 'status', 'operation_id'],
            false,
            false,
            'idx_knowledge_ingestion_jobs_generation_operation'
        );
        $this->forge->addKey(
            ['organization_id', 'operation_id'],
            false,
            false,
            'idx_knowledge_ingestion_jobs_organization_operation'
        );
        $this->forge->processIndexes('knowledge_ingestion_jobs');
    }

    public function down()
    {
        $this->db->query(
            'ALTER TABLE knowledge_ingestion_jobs
             DROP FOREIGN KEY fk_knowledge_ingestion_jobs_generation'
        );
        $this->forge->dropKey(
            'knowledge_ingestion_jobs',
            'idx_knowledge_ingestion_jobs_generation_operation'
        );
        $this->forge->dropKey(
            'knowledge_ingestion_jobs',
            'idx_knowledge_ingestion_jobs_organization_operation'
        );
        $this->db->query("
            ALTER TABLE knowledge_ingestion_jobs
            ADD CONSTRAINT fk_knowledge_ingestion_jobs_generation
            FOREIGN KEY (target_generation_id)
            REFERENCES knowledge_index_generations (id)
            ON UPDATE SET NULL
            ON DELETE RESTRICT
        ");
        $this->forge->dropColumn(
            'knowledge_ingestion_jobs',
            [
                'correlation_id',
                'organization_id',
                'contract_version',
                'expected_content_hash',
                'expected_byte_length',
                'expected_chunk_count',
                'embedding_model',
                'embedding_config_fingerprint',
                'chunker_config_fingerprint',
                'vector_config_fingerprint',
            ]
        );
    }
}
