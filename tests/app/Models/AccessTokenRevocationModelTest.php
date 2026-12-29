<?php

namespace Tests\App\Models;

use App\Models\AccessTokenRevocationModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

class AccessTokenRevocationModelTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace = 'App';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = db_connect();

        $this->userId = (int) $this->db->table('users')->insert([
            'name' => 'Revocation Test User',
            'email' => 'revocation-test@example.com',
            'password_hash' => password_hash('TestPassword123!', PASSWORD_DEFAULT),
            'status' => 'active',
        ], true);
    }

    public function testCanRevokeAccessToken(): void
    {
        $model = new AccessTokenRevocationModel();

        $result = $model->revoke(
            'test-jti-123',
            $this->userId,
            date('Y-m-d H:i:s', strtotime('+15 minutes'))
        );

        $this->assertTrue($result);
        $this->assertTrue($model->isRevoked('test-jti-123'));
    }

    public function testUnknownTokenIsNotRevoked(): void
    {
        $model = new AccessTokenRevocationModel();

        $this->assertFalse(
            $model->isRevoked('unknown-jti')
        );
    }
}