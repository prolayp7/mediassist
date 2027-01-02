<?php

namespace App\Services\Agent;

use CodeIgniter\HTTP\{CURLRequest,ResponseInterface};
use CodeIgniter\HTTP\Exceptions\HTTPException;
use Config\GeminiProvider as GeminiProviderConfig;
use JsonException;
use Throwable;

final class GeminiProvider implements AgentProviderInterface
{
    private const MAX_MESSAGES = 32;
    private const MAX_MESSAGE_BYTES = 16384;
    private const MAX_SYSTEM_INSTRUCTION_BYTES = 16384;

    private CURLRequest $httpClient;
    private AgentSecurityLogger $logger;
    private OutputGuardrails $outputGuardrails;
    private AgentProviderResponseValidator $responseValidator;
    private \Closure $sleeper;

    public function __construct(
        private readonly GeminiProviderConfig $config,
        ?CURLRequest $httpClient = null,
        ?AgentSecurityLogger $logger = null,
        ?OutputGuardrails $outputGuardrails = null,
        ?AgentProviderResponseValidator $responseValidator = null,
        ?callable $sleeper = null
    ) {
        $this->logger = $logger ?? new AgentSecurityLogger();
        $this->outputGuardrails = $outputGuardrails
            ?? new OutputGuardrails(null, $this->logger);
        $this->responseValidator = $responseValidator
            ?? new AgentProviderResponseValidator();
        $this->sleeper = $sleeper === null
            ? static function (int $microseconds): void {
                usleep($microseconds);
            }
        : \Closure::fromCallable($sleeper);

        if ($httpClient !== null) {
            $this->httpClient = $httpClient;
        } else {
            $client = service('curlrequest', [], null, null, false);
            if (! $client instanceof CURLRequest) {
                throw new AgentProviderException(
                    AgentProviderException::TRANSPORT_FAILURE
                );
            }
            $this->httpClient = $client;
        }
    }

    public function complete(array $request): array
    {
        $startedAt = hrtime(true);
        $retryCount = 0;

        try {
            $this->validateConfiguration();
            $canonicalRequest = $this->canonicalRequest($request);
            $deadline = microtime(true) + (
                $canonicalRequest['timeout_seconds']
                ?? $this->config->timeoutSeconds
            );

            while (true) {
                try {
                    $response = $this->sendCompletion(
                        $canonicalRequest,
                        $deadline
                    );
                    $this->recordCompletion($startedAt, $retryCount);

                    return $response;
                } catch (AgentProviderException $exception) {
                    if (
                        ! $exception->isRetryable()
                        || $retryCount >= $this->config->maxRetries
                        || ! $this->waitBeforeRetry($deadline)
                    ) {
                        throw $exception;
                    }

                    $retryCount++;
                }
            }
        } catch (AgentProviderException $exception) {
            $this->recordFailure($exception, $startedAt, $retryCount);

            throw $exception;
        }
    }

    private function validateConfiguration(): void
    {
        $baseUrl = parse_url($this->config->apiBaseUrl);
        $validBaseUrl = is_array($baseUrl)
            && ($baseUrl['scheme'] ?? null) === 'https'
            && isset($baseUrl['host'])
            && ! isset($baseUrl['user'])
            && ! isset($baseUrl['pass'])
            && ! isset($baseUrl['query'])
            && ! isset($baseUrl['fragment']);

        if (
            strlen(trim($this->config->apiKey)) < 8
            || $this->config->model === ''
            || preg_match(
                '/^[A-Za-z0-9._-]+$/D',
                $this->config->model
            ) !== 1
            || ! $validBaseUrl
            || preg_match(
                '/^v[0-9]+(?:beta|alpha)?$/D',
                $this->config->apiVersion
            ) !== 1
            || $this->config->timeoutSeconds < 1
            || $this->config->timeoutSeconds > 12
            || $this->config->maxOutputTokens < 1
            || $this->config->maxOutputTokens > 8192
            || $this->config->maxRetries < 0
            || $this->config->maxRetries > 1
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_CONFIGURATION
            );
        }
    }

    /**
     * @return array{
     *     system_instruction?: string,
     *     messages: list<array{role: 'user'|'assistant', content: string}>,
     *     timeout_seconds?: int
     * }
     */
    private function canonicalRequest(array $request): array
    {
        $allowedKeys = ['messages', 'system_instruction', 'timeout_seconds'];
        if (array_diff(array_keys($request), $allowedKeys) !== []) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }

        $messages = $request['messages'] ?? null;
        if (
            ! is_array($messages)
            || ! array_is_list($messages)
            || $messages === []
            || count($messages) > self::MAX_MESSAGES
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }

        $canonicalMessages = [];
        foreach ($messages as $message) {
            if (
                ! is_array($message)
                || array_is_list($message)
                || array_diff(array_keys($message), ['role', 'content']) !== []
                || count($message) !== 2
                || ! is_string($message['role'] ?? null)
                || ! in_array(
                    $message['role'],
                    ['user', 'assistant'],
                    true
                )
                || ! is_string($message['content'] ?? null)
                || trim($message['content']) === ''
                || strlen($message['content']) > self::MAX_MESSAGE_BYTES
                || ! mb_check_encoding($message['content'], 'UTF-8')
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }

            $canonicalMessages[] = [
                'role' => $message['role'],
                'content' => $message['content'],
            ];
        }

        $canonical = ['messages' => $canonicalMessages];
        if (array_key_exists('system_instruction', $request)) {
            $instruction = $request['system_instruction'];
            if (
                ! is_string($instruction)
                || trim($instruction) === ''
                || strlen($instruction) > self::MAX_SYSTEM_INSTRUCTION_BYTES
                || ! mb_check_encoding($instruction, 'UTF-8')
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }
            $canonical['system_instruction'] = $instruction;
        }

        if (array_key_exists('timeout_seconds', $request)) {
            $timeout = $request['timeout_seconds'];
            if (
                ! is_int($timeout)
                || $timeout < 1
                || $timeout > $this->config->timeoutSeconds
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }
            $canonical['timeout_seconds'] = $timeout;
        }

        return $canonical;
    }

    private function sendCompletion(
        array $request,
        float $deadline
    ): array {
        $remainingSeconds = $deadline - microtime(true);
        if ($remainingSeconds <= 0) {
            throw new AgentProviderException(
                AgentProviderException::PROVIDER_TIMEOUT
            );
        }

        $body = $this->requestBody($request);
        $url = rtrim($this->config->apiBaseUrl, '/')
            . '/'
            . $this->config->apiVersion
            . '/models/'
            . rawurlencode($this->config->model)
            . ':generateContent';

        try {
            $response = $this->httpClient->request(
                'POST',
                $url,
                [
                    'headers' => [
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'x-goog-api-key' => $this->config->apiKey,
                    ],
                    'body' => $body,
                    'connect_timeout' => min(3, $remainingSeconds),
                    'timeout' => min($this->config->timeoutSeconds, $remainingSeconds),
                    'verify' => true,
                    'allow_redirects' => false,
                    'http_errors' => false,
                ]
            );
        } catch (HTTPException $exception) {
            $category = $exception->getCode() === CURLE_OPERATION_TIMEDOUT
                ? AgentProviderException::PROVIDER_TIMEOUT
                : AgentProviderException::TRANSPORT_FAILURE;
            throw new AgentProviderException($category);
        } catch (Throwable) {
            throw new AgentProviderException(
                AgentProviderException::TRANSPORT_FAILURE
            );
        } finally {
            $this->httpClient->removeHeader('x-goog-api-key');
            $this->httpClient->setBody('');
        }

        if (! $response instanceof ResponseInterface) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403) {
            throw new AgentProviderException(
                AgentProviderException::AUTHENTICATION_FAILURE,
                $status
            );
        }
        if ($status === 429) {
            throw new AgentProviderException(
                AgentProviderException::RATE_LIMIT,
                $status
            );
        }
        if ($status >= 500 && $status <= 599) {
            throw new AgentProviderException(
                AgentProviderException::PROVIDER_UNAVAILABLE,
                $status
            );
        }
        if ($status < 200 || $status >= 300) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST,
                $status
            );
        }

        return $this->normalizeProviderResponse($response->getBody());
    }

    private function requestBody(array $request): string
    {
        $contents = [];
        foreach ($request['messages'] as $message) {
            $contents[] = [
                'role' => $message['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $message['content']]],
            ];
        }

        $body = [
            'contents' => $contents,
            'generationConfig' => [
                'candidateCount' => 1,
                'maxOutputTokens' => $this->config->maxOutputTokens,
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'message' => ['type' => 'string'],
                    ],
                    'required' => ['message'],
                ],
            ],
        ];
        if (isset($request['system_instruction'])) {
            $body['systemInstruction'] = [
                'parts' => [['text' => $request['system_instruction']]],
            ];
        }

        try {
            return json_encode(
                $body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }
    }

    private function normalizeProviderResponse(string $body): array
    {
        try {
            $providerResponse = json_decode(
                $body,
                false,
                64,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        if (
            ! is_object($providerResponse)
            || ! is_array($providerResponse->candidates ?? null)
            || ! array_is_list($providerResponse->candidates)
            || count($providerResponse->candidates) !== 1
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        if (
            ! is_object($providerResponse->candidates[0])
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $candidate = $providerResponse->candidates[0];
        $parts = is_object($candidate->content ?? null)
            ? ($candidate->content->parts ?? null)
            : null;
        if (
            ($candidate->finishReason ?? null) !== 'STOP'
            || ! is_array($parts)
            || ! array_is_list($parts)
            || $parts === []
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $text = '';
        foreach ($parts as $part) {
            if (
                ! is_object($part)
                || ! is_string($part->text ?? null)
                || count(get_object_vars($part)) !== 1
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_PROVIDER_RESPONSE
                );
            }
            $text .= $part->text;
        }

        if (trim($text) === '') {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        try {
            $structured = json_decode(
                $text,
                false,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        if (
            ! is_object($structured)
            || array_keys(get_object_vars($structured)) !== ['message']
            || ! is_string($structured->message ?? null)
            || trim($structured->message) === ''
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $usage = $this->normalizeUsage(
            $providerResponse->usageMetadata ?? null
        );
        $normalized = [
            'message' => $this->outputGuardrails->protect(
                $structured->message,
                [$this->config->apiKey]
            ),
            'tool_calls' => [],
            'usage' => $usage,
            'finish_reason' => 'stop',
        ];

        try {
            return $this->responseValidator->validate($normalized);
        } catch (AgentProviderException $exception) {
            if (
                $exception->category()
                === AgentProviderException::LOCAL_VALIDATION_FAILURE
            ) {
                throw $exception;
            }

            throw new AgentProviderException(
                AgentProviderException::LOCAL_VALIDATION_FAILURE
            );
        }
    }

    private function normalizeUsage(mixed $usage): array
    {
        if ($usage === null) {
            return ['prompt_tokens' => null, 'completion_tokens' => null];
        }
        if (! is_object($usage)) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        $promptTokens = property_exists($usage, 'promptTokenCount')
            ? $usage->promptTokenCount
            : null;
        $completionTokens = property_exists($usage, 'candidatesTokenCount')
            ? $usage->candidatesTokenCount
            : null;
        if (
            (property_exists($usage, 'promptTokenCount')
                && (! is_int($promptTokens) || $promptTokens < 0))
            || (property_exists($usage, 'candidatesTokenCount')
                && (! is_int($completionTokens) || $completionTokens < 0))
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
        ];
    }

    private function waitBeforeRetry(float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.3) {
            return false;
        }

        $delay = min(
            random_int(50000, 250000),
            (int) (($remaining - 0.05) * 1_000_000)
        );
        if ($delay <= 0) {
            return false;
        }

        ($this->sleeper)($delay);

        return microtime(true) < $deadline;
    }

    private function recordCompletion(int $startedAt, int $retryCount): void
    {
        $this->logger->record(
            'agent.provider.completed',
            [
                'outcome' => 'completed',
                'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
                'retry_count' => $retryCount,
            ]
        );
    }

    private function recordFailure(
        AgentProviderException $exception,
        int $startedAt,
        int $retryCount
    ): void {
        $this->logger->record(
            'agent.provider.failed',
            [
                'outcome' => 'provider_failed',
                'error_category' => $exception->category(),
                'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
                'retry_count' => $retryCount,
                'http_status' => $exception->httpStatus(),
            ]
        );
    }
}
