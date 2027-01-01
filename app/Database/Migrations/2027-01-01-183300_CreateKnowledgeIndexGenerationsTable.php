<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeIndexGenerationsTable extends Migration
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
            'scope_key' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'collection_id' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'sequence_number' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'default' => 1,
            ],
            'embedding_provider' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
            ],
            'embedding_model' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'embedding_model_version' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
            ],
            'embedding_dimension' => [
                'type' => 'INT',
                'unsigned' => true,
            ],
            'chunk_config_fingerprint' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'index_config_fingerprint' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'lifecycle_status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'CANDIDATE',
            ],
            'validation_status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'PENDING',
            ],
            'previous_generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'promotion_operation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'created_by' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'activated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'deactivated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'failure_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'failure_details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('stable_id', false, true, 'uq_knowledge_index_generations_stable');
        $this->forge->addKey(
            ['scope_key', 'sequence_number'],
            false,
            true,
            'uq_knowledge_index_generations_scope_sequence'
        );
        $this->forge->addKey(
            ['scope_key', 'collection_id'],
            false,
            true,
            'uq_knowledge_index_generations_scope_collection'
        );
        $this->forge->addKey(
            ['scope_key', 'lifecycle_status'],
            false,
            false,
            'idx_knowledge_index_generations_scope_status'
        );
        $this->forge->addForeignKey(
            'previous_generation_id',
            'knowledge_index_generations',
            'id',
            'SET NULL',
            'RESTRICT',
            'fk_knowledge_index_generations_previous'
        );
        $this->forge->addForeignKey(
            'created_by',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_index_generations_created_by'
        );
        $this->forge->createTable('knowledge_index_generations', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_index_generations', true);
    }
}
