<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddTokenVersionToUsers extends Migration
{
    public function up()
    {
        $this->forge->addColumn('users', [
            'token_version' => [
                'type'       => 'INT',
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
                'after'      => 'password_hash',
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('users', 'token_version');
    }
}