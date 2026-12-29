<?php

namespace Tests\App\Services;

use App\Services\JwtService;
use CodeIgniter\Test\CIUnitTestCase;
use Firebase\JWT\JWT;

/**
 * @internal
 */
final class JwtServiceTest extends CIUnitTestCase
{
    private const SECRET =
        'mediassist-test-secret-key-at-least-32-characters';

    private JwtService $jwtService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jwtService = new JwtService(
            self::SECRET,
            'https://mediassist.local',
            'mediassist-api',
            900,
            0
        );
    }

    public function testGenerateAccessTokenReturnsValidStructure(): void
    {
        $result = $this->jwtService->generateAccessToken(10);

        $this->assertArrayHasKey('access_token', $result);
        $this->assertArrayHasKey('token_type', $result);
        $this->assertArrayHasKey('expires_in', $result);
        $this->assertArrayHasKey('expires_at', $result);

        $this->assertSame('Bearer', $result['token_type']);
        $this->assertSame(900, $result['expires_in']);
    }

    public function testGeneratedTokenCanBeValidated(): void
    {
        $result = $this->jwtService->generateAccessToken(10);

        $claims = $this->jwtService->validateAccessToken(
            $result['access_token']
        );

        $this->assertIsArray($claims);
        $this->assertSame('10', $claims['sub']);
        $this->assertSame(
            'https://mediassist.local',
            $claims['iss']
        );
        $this->assertSame('mediassist-api', $claims['aud']);
    }

    public function testInvalidTokenReturnsNull(): void
    {
        $claims = $this->jwtService->validateAccessToken(
            'invalid.jwt.token'
        );

        $this->assertNull($claims);
    }

    public function testEmptyTokenReturnsNull(): void
    {
        $claims = $this->jwtService->validateAccessToken('');

        $this->assertNull($claims);
    }

    public function testTokenSignedWithDifferentSecretIsRejected(): void
    {
        $anotherService = new JwtService(
            'another-test-secret-key-at-least-32-characters',
            'https://mediassist.local',
            'mediassist-api',
            900,
            0
        );

        $token = $anotherService->generateAccessToken(10);

        $claims = $this->jwtService->validateAccessToken(
            $token['access_token']
        );

        $this->assertNull($claims);
    }

    public function testExpiredTokenIsRejected(): void
    {
        $now = time();

        $token = JWT::encode([
            'iss'       => 'https://mediassist.local',
            'aud'       => 'mediassist-api',
            'sub'       => '10',
            'iat'       => $now - 120,
            'nbf'       => $now - 120,
            'exp'       => $now - 60,
            'jti'       => bin2hex(random_bytes(16)),
            'token_use' => 'access',
        ], self::SECRET, 'HS256');

        $claims = $this->jwtService->validateAccessToken($token);

        $this->assertNull($claims);
    }

    public function testWrongAudienceIsRejected(): void
    {
        $anotherService = new JwtService(
            self::SECRET,
            'https://mediassist.local',
            'another-api',
            900,
            0
        );

        $token = $anotherService->generateAccessToken(10);

        $claims = $this->jwtService->validateAccessToken(
            $token['access_token']
        );

        $this->assertNull($claims);
    }

    public function testInvalidUserIdCannotGenerateToken(): void
    {
        $this->expectException(
            \InvalidArgumentException::class
        );

        $this->jwtService->generateAccessToken(0);
    }

    public function testCanGetValidatedClaims(): void
    {
        $generated = $this->jwtService->generateAccessToken(15);

        $claims = $this->jwtService->getValidatedClaims(
            $generated['access_token']
        );

        $this->assertNotNull($claims);
        $this->assertSame('15', (string) $claims['sub']);
        $this->assertSame('access', $claims['token_use']);
    }

    public function testCanGetTokenId(): void
    {
        $generated = $this->jwtService->generateAccessToken(15);

        $jti = $this->jwtService->getTokenId(
            $generated['access_token']
        );

        $this->assertNotNull($jti);
        $this->assertNotEmpty($jti);
    }

    public function testCanGetExpirationTimestamp(): void
    {
        $generated = $this->jwtService->generateAccessToken(15);

        $expiration = $this->jwtService->getExpirationTimestamp(
            $generated['access_token']
        );

        $this->assertNotNull($expiration);
        $this->assertGreaterThan(time(), $expiration);
    }

    public function testCanGetUserId(): void
    {
        $generated = $this->jwtService->generateAccessToken(15);

        $userId = $this->jwtService->getUserId(
            $generated['access_token']
        );

        $this->assertSame(15, $userId);
    }

    public function testInvalidTokenReturnsNullClaims(): void
    {
        $this->assertNull(
            $this->jwtService->getValidatedClaims('invalid-token')
        );

        $this->assertNull(
            $this->jwtService->getTokenId('invalid-token')
        );

        $this->assertNull(
            $this->jwtService->getExpirationTimestamp('invalid-token')
        );

        $this->assertNull(
            $this->jwtService->getUserId('invalid-token')
        );
    }
}