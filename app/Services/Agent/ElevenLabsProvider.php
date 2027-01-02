<?php

namespace App\Services\Agent;

use CodeIgniter\HTTP\{CURLRequest,ResponseInterface};
use CodeIgniter\HTTP\Exceptions\HTTPException;
use Config\ElevenLabsProvider as ElevenLabsProviderConfig;
use JsonException;
use Throwable;

final class ElevenLabsProvider
{
    public function __construct(
        private readonly ElevenLabsProviderConfig $config,
        private readonly ?CURLRequest $httpClient = null
    ) {
    }

    /**
     * @return array{token: string, conversation_id: string}
     */
    public function conversationSession(): array
    {
        try {
            $this->config->validate();
        } catch (Throwable) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_CONFIGURATION
            );
        }

        $client = $this->httpClient;
        if ($client === null) {
            $resolved = service('curlrequest', [], null, null, false);
            if (! $resolved instanceof CURLRequest) {
                throw new ElevenLabsProviderException(
                    ElevenLabsProviderException::TRANSPORT_FAILURE
                );
            }
            $client = $resolved;
        }

        $url = $this->config->apiBaseUrl
            . '/v1/convai/conversation/token?agent_id='
            . rawurlencode($this->config->agentId);

        try {
            $response = $client->request(
                'GET',
                $url,
                [
                    'headers' => [
                        'Accept' => 'application/json',
                        'xi-api-key' => $this->config->apiKey,
                    ],
                    'connect_timeout' => min(3, $this->config->timeoutSeconds),
                    'timeout' => $this->config->timeoutSeconds,
                    'verify' => true,
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]
            );
        } catch (HTTPException $exception) {
            $category = $exception->getCode() === CURLE_OPERATION_TIMEDOUT
                ? ElevenLabsProviderException::PROVIDER_TIMEOUT
                : ElevenLabsProviderException::TRANSPORT_FAILURE;
            throw new ElevenLabsProviderException($category);
        } catch (Throwable) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::TRANSPORT_FAILURE
            );
        } finally {
            $client->removeHeader('xi-api-key');
        }

        if (! $response instanceof ResponseInterface) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::AUTHENTICATION_FAILURE,
                $status
            );
        }
        if ($status >= 500 && $status <= 599) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::PROVIDER_UNAVAILABLE,
                $status
            );
        }
        if ($status < 200 || $status >= 300) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::TRANSPORT_FAILURE,
                $status
            );
        }

        try {
            $payload = json_decode(
                (string) $response->getBody(),
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $token = $payload['conversation_token'] ?? $payload['token'] ?? null;
        $providerConversationId =
            $payload['conversation_id'] ?? null;
        if (
            ! is_string($token)
            || trim($token) === ''
            || strlen($token) > 4096
            || ! is_string($providerConversationId)
            || preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $providerConversationId
            ) !== 1
        ) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        return [
            'token' => $token,
            'conversation_id' => $providerConversationId,
        ];
    }

    public function conversationToken(): string
    {
        return $this->conversationSession()['token'];
    }

    public function verifyConversation(
        string $providerConversationId
    ): bool {
        try {
            $this->config->validate();
        } catch (Throwable) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_CONFIGURATION
            );
        }

        if (
            preg_match(
                '/^[A-Za-z0-9_-]{1,128}$/D',
                $providerConversationId
            ) !== 1
        ) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $client = $this->httpClient;
        if ($client === null) {
            $resolved = service('curlrequest', [], null, null, false);
            if (! $resolved instanceof CURLRequest) {
                throw new ElevenLabsProviderException(
                    ElevenLabsProviderException::TRANSPORT_FAILURE
                );
            }
            $client = $resolved;
        }

        $url = $this->config->apiBaseUrl
            . '/v1/convai/conversations/'
            . rawurlencode($providerConversationId)
            . '?format=json';

        try {
            $response = $client->request(
                'GET',
                $url,
                [
                    'headers' => [
                        'Accept' => 'application/json',
                        'xi-api-key' => $this->config->apiKey,
                    ],
                    'connect_timeout' => min(3, $this->config->timeoutSeconds),
                    'timeout' => $this->config->timeoutSeconds,
                    'verify' => true,
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]
            );
        } catch (HTTPException $exception) {
            $category = $exception->getCode() === CURLE_OPERATION_TIMEDOUT
                ? ElevenLabsProviderException::PROVIDER_TIMEOUT
                : ElevenLabsProviderException::TRANSPORT_FAILURE;
            throw new ElevenLabsProviderException($category);
        } catch (Throwable) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::TRANSPORT_FAILURE
            );
        } finally {
            $client->removeHeader('xi-api-key');
        }

        if (! $response instanceof ResponseInterface) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $status = $response->getStatusCode();
        if ($status === 404) {
            return false;
        }
        if ($status === 401 || $status === 403) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::AUTHENTICATION_FAILURE,
                $status
            );
        }
        if ($status >= 500) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::PROVIDER_UNAVAILABLE,
                $status
            );
        }
        if ($status < 200 || $status >= 300) {
            return false;
        }

        try {
            $payload = json_decode(
                (string) $response->getBody(),
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new ElevenLabsProviderException(
                ElevenLabsProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $metadata = $payload['metadata'] ?? null;
        $authorizationMethod = is_array($metadata)
            ? ($metadata['authorization_method'] ?? null)
            : null;

        return (
            ($payload['conversation_id'] ?? null)
                === $providerConversationId
            && ($payload['agent_id'] ?? null)
                === $this->config->agentId
            && in_array(
                $payload['status'] ?? null,
                ['initiated', 'in-progress', 'done'],
                true
            )
            && $authorizationMethod === 'livekit_token'
        );
    }
}
