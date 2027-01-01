<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateKnowledgeActiveGenerationsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'auto_increment' => true,
            ],
            'scope_key' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'generation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'collection_id' => [
                'type' => 'VARCHAR',
                'constraint' => 191,
            ],
            'fencing_version' => [
                'type' => 'BIGINT',
                'unsigned' => true,
            ],
            'promotion_operation_id' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'updated_by' => [
                'type' => 'BIGINT',
                'unsigned' => true,
                'null' => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey('scope_key', false, true, 'uq_knowledge_active_generations_scope');
        $this->forge->addKey(
            ['scope_key', 'fencing_version'],
            false,
            false,
            'idx_knowledge_active_generations_fencing'
        );
        $this->forge->addForeignKey(
            'generation_id',
            'knowledge_index_generations',
            'id',
            'RESTRICT',
            'RESTRICT',
            'fk_knowledge_active_generations_generation'
        );
        $this->forge->addForeignKey(
            'updated_by',
            'users',
            'id',
            'SET NULL',
            'CASCADE',
            'fk_knowledge_active_generations_updated_by'
        );
        $this->forge->createTable('knowledge_active_generations', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('knowledge_active_generations', true);
    }
}
