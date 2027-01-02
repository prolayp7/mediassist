<?php

namespace App\Filters;

use Firebase\JWT\{JWT,Key};
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\{RequestInterface,ResponseInterface};

class DelegatedInternalAuthenticationFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $authorization = trim(
            $request->getHeaderLine('Authorization')
        );
        if (! preg_match('/\ABearer\s+(.+)\z/i', $authorization, $matches)) {
            return $this->unauthorized();
        }

        $token = trim($matches[1]);
        $publicKeys = $this->publicKeys();
        if ($publicKeys === []) {
            return $this->unavailable();
        }

        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return $this->unauthorized();
            }

            $header = json_decode(
                JWT::urlsafeB64Decode($parts[0]),
                true
            );
            $kid = is_array($header)
                ? ($header['kid'] ?? null)
                : null;

            if (
                ! is_string($kid)
                || ! isset($publicKeys[$kid])
                || ! is_array($header)
                || ($header['alg'] ?? null) !== 'EdDSA'
                || ($header['typ'] ?? null) !== 'JWT'
                || array_diff(
                    ['alg', 'kid', 'typ'],
                    array_keys($header)
                ) !== []
                || count($header) !== 3
            ) {
                return $this->unauthorized();
            }

            $previousLeeway = JWT::$leeway;
            JWT::$leeway = (int) env(
                'RAG_DELEGATED_CLOCK_SKEW',
                60
            );
            try {
                $claims = JWT::decode(
                    $token,
                    new Key($publicKeys[$kid], 'EdDSA')
                );
            } finally {
                JWT::$leeway = $previousLeeway;
            }
            $claims = (array) $claims;
        } catch (\Throwable) {
            return $this->unauthorized();
        }

        $required = [
            'iss',
            'sub',
            'aud',
            'iat',
            'nbf',
            'exp',
            'jti',
            'scope',
            'token_type',
            'operation_id',
            'context',
        ];
        foreach ($required as $claim) {
            if (! array_key_exists($claim, $claims)) {
                return $this->unauthorized();
            }
        }

        $issuer = (string) env(
            'RAG_DELEGATED_ISSUER',
            'mediassist-codeigniter'
        );
        $subject = (string) env(
            'RAG_DELEGATED_SUBJECT',
            'mediassist-codeigniter-service'
        );
        $scope = $claims['scope'] ?? null;
        $context = $claims['context'] ?? null;
        if ($context instanceof \stdClass) {
            $context = get_object_vars($context);
        }
        $audience = (string) ($claims['aud'] ?? '');

        if (
            ($claims['iss'] ?? null) !== $issuer
            || ($claims['sub'] ?? null) !== $subject
            || ($claims['token_type'] ?? null) !== 'knowledge'
            || ! is_array($scope)
            || ! is_array($context)
        ) {
            return $this->unauthorized();
        }

        if ($scope === ['knowledge:file:read']) {
            if ($audience !== 'mediassist-ai-rag-file') {
                return $this->unauthorized();
            }
            $routeType = 'file';
        } elseif ($scope === ['knowledge:generation:verify']) {
            if ($audience !== 'mediassist-ai-rag-generation') {
                return $this->unauthorized();
            }
            $routeType = 'generation';
        } elseif ($scope === ['knowledge:indexing:result']) {
            if ($audience !== 'mediassist-ai-rag-indexing-result') {
                return $this->unauthorized();
            }
            $routeType = 'indexing_result';
        } elseif ($scope === ['knowledge:index:execute']) {
            if ($audience !== 'mediassist-ai-rag-index-execute') {
                return $this->unauthorized();
            }
            $routeType = 'index_execute';
        } elseif ($scope === ['knowledge:ingest:status']) {
            if ($audience !== 'mediassist-ai-rag-status') {
                return $this->unauthorized();
            }
            $routeType = 'status';
        } elseif ($scope === ['knowledge:indexing:lifecycle']) {
            if ($audience !== 'mediassist-ai-rag-indexing-lifecycle') {
                return $this->unauthorized();
            }
            $routeType = 'indexing_lifecycle';
        } else {
            return $this->unauthorized();
        }

        $segments = $request->getUri()->getSegments();
        $documentId = $segments[5] ?? null;
        $versionId = $segments[7] ?? null;
        $organizationId = (string) env(
            'RAG_INTERNAL_ORGANIZATION_ID',
            'mediassist'
        );

        if (
            (string) ($context['organization_id'] ?? '')
            !== $organizationId
            || ! is_string($claims['operation_id'] ?? null)
            || trim((string) $claims['operation_id']) === ''
        ) {
            return $this->forbidden();
        }

        if ($routeType === 'file') {
            if (
                (string) ($context['document_id'] ?? '')
                !== (string) $documentId
                || (string) ($context['document_version_id'] ?? '')
                !== (string) $versionId
                || ! is_string($context['expected_sha256'] ?? null)
                || preg_match(
                    '/\A[a-f0-9]{64}\z/i',
                    $context['expected_sha256']
                ) !== 1
                || ! is_int($context['expected_length'] ?? null)
                || $context['expected_length'] <= 0
            ) {
                return $this->forbidden();
            }
        }

        $server = $request->getServer();
        $server['DELEGATED_INTERNAL_CONTEXT'] = $context;
        $server['DELEGATED_INTERNAL_OPERATION_ID'] =
            (string) $claims['operation_id'];
        $server['DELEGATED_INTERNAL_SCOPE'] = $scope[0];
        $request->setGlobal('server', $server);

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ) {
    }

    private function publicKeys(): array
    {
        $configured = env(
            'RAG_DELEGATED_PUBLIC_KEYS_JSON',
            '[]'
        );
        $decoded = json_decode((string) $configured, true);

        if (! is_array($decoded)) {
            return [];
        }

        $keys = [];
        foreach ($decoded as $key) {
            if (! is_array($key)) {
                continue;
            }
            $kid = trim((string) ($key['kid'] ?? ''));
            $publicKey = trim((string) ($key['public_key'] ?? ''));
            if ($kid !== '' && $publicKey !== '') {
                $keys[$kid] = $publicKey;
            }
        }

        return $keys;
    }

    private function unauthorized(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(401)
            ->setJSON([
                'success' => false,
                'message' => 'Unauthorized internal request.',
            ]);
    }

    private function forbidden(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => 'The delegated internal authorization is invalid.',
            ]);
    }

    private function unavailable(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(503)
            ->setJSON([
                'success' => false,
                'message' => 'Internal file authorization is unavailable.',
            ]);
    }
}
