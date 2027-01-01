<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeStorageOperationsTable extends Migration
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
            'document_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'document_version_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'operation_type' => [
                'type' => 'VARCHAR',
                'constraint' => 64,
            ],
            'quarantine_storage_key' => [
                'type' => 'VARCHAR',
                'constraint' => 1024,
            ],
            'final_storage_key' => [
                'type' => 'VARCHAR',
                'constraint' => 1024,
            ],
            'expected_sha256' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'pending_promotion',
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
            'fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'default' => 1,
            ],
            'last_error_code' => [
                'type' => 'VARCHAR',
                'constraint' => 100,
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(
            'operation_id',
            false,
            true,
            'uq_knowledge_storage_operations_operation'
        );
        $this->forge->addKey(
            ['document_version_id', 'operation_type'],
            false,
            true,
            'uq_knowledge_storage_operations_version_type'
        );
        $this->forge->addKey(
            ['status', 'updated_at'],
            false,
            false,
            'idx_knowledge_storage_operations_recovery'
        );
        $this->forge->addKey(
            ['document_id', 'document_version_id'],
            false,
            false,
            'idx_knowledge_storage_operations_document_version'
        );
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_storage_operations_document'
        );
        $this->forge->addForeignKey(
            'document_version_id',
            'knowledge_document_versions',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_storage_operations_version'
        );
        $this->forge->createTable(
            'knowledge_storage_operations',
            true,
            ['ENGINE' => 'InnoDB']
        );
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_storage_operations', true);
    }
}
