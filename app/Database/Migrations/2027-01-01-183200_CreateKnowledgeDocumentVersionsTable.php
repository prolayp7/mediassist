<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeDocumentVersionsTable extends Migration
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
            'version_number' => [
                'type' => 'INT',
                'unsigned' => true,
            ],
            'sha256' => [
                'type' => 'CHAR',
                'constraint' => 64,
            ],
            'storage_key' => [
                'type' => 'VARCHAR',
                'constraint' => 1024,
            ],
            'original_filename' => [
                'type' => 'VARCHAR',
                'constraint' => 255,
            ],
            'mime_type' => [
                'type' => 'VARCHAR',
                'constraint' => 255,
            ],
            'file_extension' => [
                'type' => 'VARCHAR',
                'constraint' => 20,
            ],
            'file_size' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'default' => 'UPLOADED',
            ],
            'extraction_status' => [
                'type' => 'VARCHAR',
                'constraint' => 32,
                'null' => true,
            ],
            'ocr_used' => [
                'type' => 'TINYINT',
                'unsigned' => true,
                'default' => 0,
            ],
            'page_count' => [
                'type' => 'INT',
                'unsigned' => true,
                'null' => true,
            ],
            'extraction_metadata' => [
                'type' => 'JSON',
                'null' => true,
            ],
            'is_candidate' => [
                'type' => 'TINYINT',
                'unsigned' => true,
                'default' => 1,
            ],
            'is_active' => [
                'type' => 'TINYINT',
                'unsigned' => true,
                'default' => 0,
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
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('stable_id', false, true, 'uq_knowledge_document_versions_stable');
        $this->forge->addKey(
            ['document_id', 'version_number'],
            false,
            true,
            'uq_knowledge_document_versions_number'
        );
        $this->forge->addKey(
            ['document_id', 'sha256'],
            false,
            false,
            'idx_knowledge_document_versions_document_hash'
        );
        $this->forge->addForeignKey(
            'document_id',
            'knowledge_documents',
            'id',
            'CASCADE',
            'RESTRICT',
            'fk_knowledge_document_versions_document'
        );
        $this->forge->addForeignKey(
            'created_by',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_document_versions_created_by'
        );
        $this->forge->createTable('knowledge_document_versions', true, ['ENGINE' => 'InnoDB']);

        if (! $this->columnExists('knowledge_documents', 'current_version_id')) {
            $this->forge->addColumn('knowledge_documents', [
                'current_version_id' => [
                    'type' => 'BIGINT',
                    'unsigned' => true,
                    'null' => true,
                    'after' => 'status',
                ],
            ]);
        }

        $foreignKeys = $this->db->query(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = 'current_version_id'
               AND REFERENCED_TABLE_NAME = 'knowledge_document_versions'",
            ['knowledge_documents']
        )->getResultArray();

        if ($foreignKeys === []) {
            $this->db->query("
                ALTER TABLE knowledge_documents
                ADD CONSTRAINT fk_knowledge_documents_current_version
                FOREIGN KEY (current_version_id)
                REFERENCES knowledge_document_versions (id)
                ON UPDATE SET NULL
                ON DELETE RESTRICT
            ");
        }
    }

    public function down()
    {
        $foreignKeys = $this->db->query(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE()
               AND TABLE_NAME = 'knowledge_documents'
               AND COLUMN_NAME = 'current_version_id'
               AND REFERENCED_TABLE_NAME = 'knowledge_document_versions'",
        )->getResultArray();

        if ($foreignKeys !== []) {
            $this->forge->dropForeignKey(
                'knowledge_documents',
                'fk_knowledge_documents_current_version'
            );
        }

        if ($this->columnExists('knowledge_documents', 'current_version_id')) {
            $this->forge->dropColumn(
                'knowledge_documents',
                'current_version_id'
            );
        }
        $this->forge->dropTable('knowledge_document_versions', true);
    }

    private function columnExists(string $table, string $column): bool
    {
        return $this->db->query(
            'SELECT 1
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
             LIMIT 1',
            [$table, $column]
        )->getNumRows() > 0;
    }
}
