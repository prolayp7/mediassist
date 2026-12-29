<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateRevokedAccessTokensTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'jti' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'user_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'expires_at' => [
                'type' => 'DATETIME',
            ],
            'revoked_at' => [
                'type' => 'DATETIME',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('jti');
        $this->forge->addKey('user_id');
        $this->forge->addKey('expires_at');

        $this->forge->addForeignKey(
            'user_id',
            'users',
            'id',
            'CASCADE',
            'CASCADE'
        );

        $this->forge->createTable('revoked_access_tokens');
    }

    public function down()
    {
        $this->forge->dropTable('revoked_access_tokens');
    }
}