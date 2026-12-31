<?php

namespace App\Services;

use Firebase\JWT\{JWT,Key};
use Throwable;
use InvalidArgumentException;
use RuntimeException;

class JwtService
{
    private const ALGORITHM = 'HS256';
    private const TOKEN_TYPE = 'access';

    private string $secret;
    private string $issuer;
    private string $audience;
    private int $accessTokenTtl;
    private int $leeway;

    private const MCP_TOKEN_TYPE = 'mcp';
    private const MCP_AUDIENCE = 'mediassist-mcp';
    private const MCP_TOKEN_TTL = 300;

    public function __construct(
        ?string $secret = null,
        ?string $issuer = null,
        ?string $audience = null,
        ?int $accessTokenTtl = null,
        ?int $leeway = null
    ) {
        $this->secret = $secret ?? (string) env('JWT_SECRET', '');
        $this->issuer = $issuer ?? (string) env(
            'JWT_ISSUER',
            'https://mediassist.local'
        );
        $this->audience = $audience ?? (string) env(
            'JWT_AUDIENCE',
            'mediassist-api'
        );
        $this->accessTokenTtl = $accessTokenTtl ?? (int) env(
            'JWT_ACCESS_TOKEN_TTL',
            900
        );
        $this->leeway = $leeway ?? (int) env('JWT_LEEWAY', 0);
    }

    /**
     * Generate an access token for an authenticated user.
     */
    public function generateAccessToken(int $userId,int $tokenVersion = 0): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }

        $this->validateConfiguration();

        $issuedAt = time();
        $expiresAt = $issuedAt + $this->accessTokenTtl;

        $payload = [
            'iss'       => $this->issuer,
            'aud'       => $this->audience,
            'sub'       => (string) $userId,
            'iat'       => $issuedAt,
            'nbf'       => $issuedAt,
            'exp'       => $expiresAt,
            'jti'       => bin2hex(random_bytes(16)),
            'token_use' => self::TOKEN_TYPE,
            'ver'       => $tokenVersion,
        ];

        $token = JWT::encode(
            $payload,
            $this->secret,
            self::ALGORITHM
        );

        return [
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'expires_in'   => $this->accessTokenTtl,
            'expires_at'   => $expiresAt,
        ];
    }


    /**
     * Generate a short-lived MCP access token for an authenticated user.
     */
    public function generateMcpAccessToken(
        int $userId,
        int $tokenVersion = 0
    ): array {

        if ($userId <= 0) {
            throw new InvalidArgumentException(
                'A valid user ID is required.'
            );
        }

        $this->validateConfiguration();

        $issuedAt = time();

        // MCP tokens have a shorter lifetime than normal API tokens.
        $expiresAt = $issuedAt + self::MCP_TOKEN_TTL;

        $payload = [
            'iss'       => $this->issuer,
            'aud'       => self::MCP_AUDIENCE,
            'sub'       => (string) $userId,
            'iat'       => $issuedAt,
            'nbf'       => $issuedAt,
            'exp'       => $expiresAt,
            'jti'       => bin2hex(random_bytes(16)),
            'token_use' => self::MCP_TOKEN_TYPE,
            'ver'       => $tokenVersion,
            'scope'     => 'mcp:tools',
        ];

        $token = JWT::encode(
            $payload,
            $this->secret,
            self::ALGORITHM
        );

        return [
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'expires_in'   => self::MCP_TOKEN_TTL,
            'expires_at'   => $expiresAt,
        ];
    }


    /**
     * Validate an MCP access token.
     *
     * Returns decoded claims when valid, otherwise null.
     */
    public function validateMcpAccessToken(string $token): ?array
    {
        if (trim($token) === '') {
            return null;
        }

        try {
            $this->validateConfiguration();

            // Temporarily apply configured JWT leeway.
            $previousLeeway = JWT::$leeway;
            JWT::$leeway = $this->leeway;

            try {
                $decoded = JWT::decode(
                    $token,
                    new Key($this->secret, self::ALGORITHM)
                );
            } finally {
                // Always restore the previous global leeway.
                JWT::$leeway = $previousLeeway;
            }

            $claims = (array) $decoded;

            // ----------------------------------------------------
            // 1. Validate issuer, audience and token type.
            // ----------------------------------------------------

            if (
                ($claims['iss'] ?? null) !== $this->issuer ||
                ($claims['aud'] ?? null) !== self::MCP_AUDIENCE ||
                ($claims['token_use'] ?? null) !== self::MCP_TOKEN_TYPE
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 2. Validate user identity.
            // ----------------------------------------------------

            if (
                !isset($claims['sub']) ||
                !is_string($claims['sub']) ||
                !ctype_digit($claims['sub']) ||
                (int) $claims['sub'] <= 0
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 3. Validate JWT ID.
            // ----------------------------------------------------

            if (
                !isset($claims['jti']) ||
                !is_string($claims['jti']) ||
                $claims['jti'] === ''
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 4. Validate timestamps.
            // ----------------------------------------------------

            if (
                !isset($claims['iat']) ||
                !is_int($claims['iat']) ||
                !isset($claims['nbf']) ||
                !is_int($claims['nbf']) ||
                !isset($claims['exp']) ||
                !is_int($claims['exp'])
            ) {
                return null;
            }

            if (
                $claims['exp'] <= $claims['iat'] ||
                $claims['iat'] > time() + $this->leeway
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 5. Validate MCP scope.
            // ----------------------------------------------------

            if (
                !isset($claims['scope']) ||
                !is_string($claims['scope'])
            ) {
                return null;
            }

            $scopes = preg_split(
                '/\s+/',
                trim($claims['scope']),
                -1,
                PREG_SPLIT_NO_EMPTY
            );

            if (
                !is_array($scopes) ||
                !in_array('mcp:tools', $scopes, true)
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 6. Validate token version.
            // ----------------------------------------------------

            if (
                !isset($claims['ver']) ||
                !is_int($claims['ver']) ||
                $claims['ver'] < 0
            ) {
                return null;
            }

            // ----------------------------------------------------
            // 7. Enforce maximum MCP token lifetime.
            // ----------------------------------------------------

            if (
                ($claims['exp'] - $claims['iat']) >
                self::MCP_TOKEN_TTL
            ) {
                return null;
            }

            return $claims;

        } catch (Throwable $exception) {

            // Never expose JWT validation details.
            return null;
        }
    }

    /**
     * Validate an access token.
     *
     * Returns decoded claims when valid, otherwise null.
     */
    public function validateAccessToken(string $token): ?array
    {
        if (trim($token) === '') {
            return null;
        }

        try {
            $this->validateConfiguration();

            $previousLeeway = JWT::$leeway;
            JWT::$leeway = $this->leeway;

            try {
                $decoded = JWT::decode(
                    $token,
                    new Key($this->secret, self::ALGORITHM)
                );
            } finally {
                JWT::$leeway = $previousLeeway;
            }

            $claims = (array) $decoded;

            if (!$this->validateClaims($claims)) {
                return null;
            }

            return $claims;
        } catch (Throwable $exception) {
            // Do not expose JWT validation details to API clients.
            return null;
        }
    }

    /**
     * Validate application-specific JWT claims.
     */
    private function validateClaims(array $claims): bool
    {
        if (($claims['iss'] ?? null) !== $this->issuer) {
            return false;
        }

        $tokenAudience = $claims['aud'] ?? null;

        $audienceMatches = is_string($tokenAudience)
            ? $tokenAudience === $this->audience
            : (
                is_array($tokenAudience)
                && in_array($this->audience, $tokenAudience, true)
            );

        if (!$audienceMatches) {
            return false;
        }

        if (($claims['token_use'] ?? null) !== self::TOKEN_TYPE) {
            return false;
        }

        if (
            !isset($claims['sub'])
            || !is_string($claims['sub'])
            || !ctype_digit($claims['sub'])
            || (int) $claims['sub'] <= 0
        ) {
            return false;
        }

        if (
            !isset($claims['jti'])
            || !is_string($claims['jti'])
            || $claims['jti'] === ''
        ) {
            return false;
        }

        if (
            !isset($claims['iat'])
            || !is_int($claims['iat'])
            || !isset($claims['nbf'])
            || !is_int($claims['nbf'])
            || !isset($claims['exp'])
            || !is_int($claims['exp'])
        ) {
            return false;
        }

        if ($claims['exp'] <= $claims['iat']) {
            return false;
        }

        return true;
    }

    /**
     * Validate JWT configuration.
     */
    private function validateConfiguration(): void
    {
        if (strlen($this->secret) < 32) {
            throw new RuntimeException(
                'JWT_SECRET must contain at least 32 characters.'
            );
        }

        if (
            $this->issuer === ''
            || $this->audience === ''
            || $this->accessTokenTtl <= 0
            || $this->leeway < 0
        ) {
            throw new RuntimeException(
                'JWT configuration is invalid.'
            );
        }
    }


    /**
     * Return validated claims from an access token.
     *
     * Returns null if the token is invalid or expired.
     */
    public function getValidatedClaims(string $token): ?array
    {
        return $this->validateAccessToken($token);
    }

    /**
     * Get the JWT ID (jti) from a validated access token.
     */
    public function getTokenId(string $token): ?string
    {
        $claims = $this->getValidatedClaims($token);

        if ($claims === null) {
            return null;
        }

        $jti = $claims['jti'] ?? null;

        return is_string($jti) && $jti !== '' ? $jti : null;
    }

    /**
     * Get the expiration timestamp from a validated access token.
     */
    public function getExpirationTimestamp(string $token): ?int
    {
        $claims = $this->getValidatedClaims($token);

        if ($claims === null) {
            return null;
        }

        $expiration = $claims['exp'] ?? null;

        return is_numeric($expiration) ? (int) $expiration : null;
    }

    /**
     * Get the user ID from a validated access token.
     */
    public function getUserId(string $token): ?int
    {
        $claims = $this->getValidatedClaims($token);

        if ($claims === null) {
            return null;
        }

        $userId = $claims['sub'] ?? null;

        if (
            ! is_numeric($userId)
            || (int) $userId <= 0
        ) {
            return null;
        }

        return (int) $userId;
    }
}