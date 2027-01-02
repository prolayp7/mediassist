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
                        || $retryCount >= (
                            $canonicalRequest['max_retries']
                            ?? $this->config->maxRetries
                        )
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
     *     timeout_seconds?: int,
     *     tool_declarations?: list<array{name: string, description: string, parameters: array}>,
     *     tool_responses?: list<array{id: string, name: string, response: array}>,
     *     continuation?: AgentContinuationState,
     *     max_retries?: int
     * }
     */
    private function canonicalRequest(array $request): array
    {
        $allowedKeys = [
            'messages',
            'system_instruction',
            'timeout_seconds',
            'tool_declarations',
            'tool_responses',
            'continuation',
            'max_retries',
        ];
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

        if (array_key_exists('max_retries', $request)) {
            $maxRetries = $request['max_retries'];
            if (
                ! is_int($maxRetries)
                || $maxRetries < 0
                || $maxRetries > $this->config->maxRetries
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }
            $canonical['max_retries'] = $maxRetries;
        }

        if (array_key_exists('tool_declarations', $request)) {
            $declarations = $request['tool_declarations'];
            if (
                ! is_array($declarations)
                || ! array_is_list($declarations)
                || $declarations === []
                || count($declarations) > 32
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }

            $canonical['tool_declarations'] = [];
            $seenNames = [];
            foreach ($declarations as $declaration) {
                if (
                    ! is_array($declaration)
                    || array_is_list($declaration)
                    || array_diff(
                        array_keys($declaration),
                        ['name', 'description', 'parameters']
                    ) !== []
                    || count($declaration) !== 3
                    || ! is_string($declaration['name'] ?? null)
                    || preg_match(
                        '/^[a-z][a-z0-9_]{0,63}$/D',
                        $declaration['name']
                    ) !== 1
                    || isset($seenNames[$declaration['name']])
                    || ! is_string($declaration['description'] ?? null)
                    || trim($declaration['description']) === ''
                    || strlen($declaration['description']) > 1024
                    || ! $this->isJsonObject(
                        $declaration['parameters'] ?? null
                    )
                ) {
                    throw new AgentProviderException(
                        AgentProviderException::INVALID_REQUEST
                    );
                }

                $seenNames[$declaration['name']] = true;
                $canonical['tool_declarations'][] = [
                    'name' => $declaration['name'],
                    'description' => $declaration['description'],
                    'parameters' => $declaration['parameters'],
                ];
            }
        }

        $hasContinuation = array_key_exists('continuation', $request);
        $hasToolResponses = array_key_exists('tool_responses', $request);
        if ($hasContinuation !== $hasToolResponses) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }
        if ($hasContinuation) {
            if (
                ! $request['continuation'] instanceof AgentContinuationState
                || ! isset($canonical['tool_declarations'])
                || ! is_array($request['tool_responses'])
                || ! array_is_list($request['tool_responses'])
                || $request['tool_responses'] === []
                || count($request['tool_responses']) > 3
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }

            $canonical['continuation'] = $request['continuation'];
            $canonical['tool_responses'] = [];
            foreach ($request['tool_responses'] as $toolResponse) {
                if (
                    ! is_array($toolResponse)
                    || array_is_list($toolResponse)
                    || array_diff(
                        array_keys($toolResponse),
                        ['id', 'name', 'response']
                    ) !== []
                    || count($toolResponse) !== 3
                    || ! is_string($toolResponse['id'] ?? null)
                    || trim($toolResponse['id']) === ''
                    || strlen($toolResponse['id']) > 128
                    || ! mb_check_encoding($toolResponse['id'], 'UTF-8')
                    || preg_match(
                        '/[\x00-\x1F\x7F]/',
                        $toolResponse['id']
                    ) === 1
                    || ! is_string($toolResponse['name'] ?? null)
                    || preg_match(
                        '/^[a-z][a-z0-9_]{0,63}$/D',
                        $toolResponse['name']
                    ) !== 1
                    || ! $this->isJsonObject(
                        $toolResponse['response'] ?? null
                    )
                ) {
                    throw new AgentProviderException(
                        AgentProviderException::INVALID_REQUEST
                    );
                }

                $canonical['tool_responses'][] = [
                    'id' => $toolResponse['id'],
                    'name' => $toolResponse['name'],
                    'response' => $toolResponse['response'],
                ];
            }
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

        return $this->normalizeProviderResponse(
            $response->getBody(),
            $request
        );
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
            ],
        ];
        if (isset($request['system_instruction'])) {
            $body['systemInstruction'] = [
                'parts' => [['text' => $request['system_instruction']]],
            ];
        }

        if (isset($request['tool_declarations'])) {
            $body['tools'] = [[
                'functionDeclarations' => $request['tool_declarations'],
            ]];
            $body['toolConfig'] = [
                'functionCallingConfig' => ['mode' => 'AUTO'],
            ];
        } else {
            $body['generationConfig']['responseMimeType'] = 'application/json';
            $body['generationConfig']['responseJsonSchema'] = [
                'type' => 'object',
                'properties' => [
                    'message' => ['type' => 'string'],
                ],
                'required' => ['message'],
            ];
        }

        if (isset($request['continuation'])) {
            $payload = $this->continuationPayload(
                $request['continuation']
            );
            $responseContent = $this->functionResponseContent(
                $payload['pending_calls'],
                $request['tool_responses']
            );
            array_push($body['contents'], ...$payload['contents']);
            $body['contents'][] = $responseContent;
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

    private function normalizeProviderResponse(
        string $body,
        array $request
    ): array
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
        $toolCalls = [];
        $pendingCalls = [];
        foreach ($parts as $part) {
            if (! is_object($part)) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_PROVIDER_RESPONSE
                );
            }

            $partFields = get_object_vars($part);
            if (array_key_exists('functionCall', $partFields)) {
                if (
                    ! isset($request['tool_declarations'])
                    ||
                    array_diff(
                        array_keys($partFields),
                        ['functionCall', 'thoughtSignature', 'thought']
                    ) !== []
                    || ! is_object($part->functionCall)
                    || (
                        property_exists($part, 'thoughtSignature')
                        && (
                            ! is_string($part->thoughtSignature)
                            || strlen($part->thoughtSignature) > 16384
                        )
                    )
                    || (
                        property_exists($part, 'thought')
                        && ! is_bool($part->thought)
                    )
                ) {
                    throw new AgentProviderException(
                        AgentProviderException::INVALID_PROVIDER_RESPONSE
                    );
                }

                $call = get_object_vars($part->functionCall);
                if (
                    array_diff(
                        array_keys($call),
                        ['id', 'name', 'args']
                    ) !== []
                    || (
                        array_key_exists('id', $call)
                        && (
                            ! is_string($call['id'])
                            || trim($call['id']) === ''
                            || strlen($call['id']) > 128
                            || ! mb_check_encoding($call['id'], 'UTF-8')
                            || preg_match(
                                '/[\x00-\x1F\x7F]/',
                                $call['id']
                            ) === 1
                        )
                    )
                    || ! is_string($call['name'] ?? null)
                    || preg_match(
                        '/^[a-z][a-z0-9_]{0,63}$/D',
                        $call['name']
                    ) !== 1
                    || (
                        array_key_exists('args', $call)
                        && ! ($call['args'] instanceof \stdClass)
                    )
                ) {
                    throw new AgentProviderException(
                        AgentProviderException::INVALID_PROVIDER_RESPONSE
                    );
                }

                $callId = $call['id'] ?? 'gemini-call-' . (count($toolCalls) + 1);
                $arguments = isset($call['args'])
                    ? $this->jsonObjectToArray($call['args'])
                    : [];
                $toolCalls[] = [
                    'id' => $callId,
                    'name' => $call['name'],
                    'arguments' => $arguments,
                ];
                $pendingCalls[] = [
                    'name' => $call['name'],
                    'provider_id' => $call['id'] ?? null,
                ];
                continue;
            }

            if (
                array_keys($partFields) !== ['text']
                || ! is_string($part->text)
            ) {
                if (
                    array_diff(
                        array_keys($partFields),
                        ['text', 'thought', 'thoughtSignature']
                    ) !== []
                    || ! is_string($part->text ?? null)
                    || (
                        property_exists($part, 'thought')
                        && ! is_bool($part->thought)
                    )
                    || (
                        property_exists($part, 'thoughtSignature')
                        && (
                            ! is_string($part->thoughtSignature)
                            || strlen($part->thoughtSignature) > 16384
                        )
                    )
                ) {
                    throw new AgentProviderException(
                        AgentProviderException::INVALID_PROVIDER_RESPONSE
                    );
                }
            }
            $text .= $part->text;
        }

        if ($toolCalls !== []) {
            $continuationContents = [];
            if (isset($request['continuation'])) {
                $oldPayload = $this->continuationPayload(
                    $request['continuation']
                );
                $continuationContents = $oldPayload['contents'];
                $continuationContents[] = $this->functionResponseContent(
                    $oldPayload['pending_calls'],
                    $request['tool_responses']
                );
            }
            $continuationContents[] = $candidate->content;

            $normalized = [
                'message' => null,
                'tool_calls' => $toolCalls,
                'usage' => $this->normalizeUsage(
                    $providerResponse->usageMetadata ?? null
                ),
                'finish_reason' => 'tool_calls',
                'continuation' => new AgentContinuationState([
                    'contents' => $continuationContents,
                    'pending_calls' => $pendingCalls,
                ]),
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

        if (trim($text) === '') {
            throw new AgentProviderException(
                AgentProviderException::INVALID_PROVIDER_RESPONSE
            );
        }

        if (isset($request['tool_declarations'])) {
            $normalized = [
                'message' => $this->outputGuardrails->protect(
                    $text,
                    [$this->config->apiKey]
                ),
                'tool_calls' => [],
                'usage' => $this->normalizeUsage(
                    $providerResponse->usageMetadata ?? null
                ),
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

    private function continuationPayload(
        AgentContinuationState $continuation
    ): array {
        $payload = $continuation->opaquePayload();
        if (
            ! is_array($payload)
            || array_is_list($payload)
            || array_diff(array_keys($payload), ['contents', 'pending_calls']) !== []
            || count($payload) !== 2
            || ! is_array($payload['contents'] ?? null)
            || ! array_is_list($payload['contents'])
            || ! is_array($payload['pending_calls'] ?? null)
            || ! array_is_list($payload['pending_calls'])
            || $payload['pending_calls'] === []
            || count($payload['pending_calls']) > 3
        ) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }

        foreach ($payload['contents'] as $content) {
            if (! $content instanceof \stdClass) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }
        }

        foreach ($payload['pending_calls'] as $call) {
            if (
                ! is_array($call)
                || array_is_list($call)
                || array_diff(array_keys($call), ['name', 'provider_id']) !== []
                || count($call) !== 2
                || ! is_string($call['name'] ?? null)
                || preg_match(
                    '/^[a-z][a-z0-9_]{0,63}$/D',
                    $call['name']
                ) !== 1
                || (
                    $call['provider_id'] !== null
                    && (
                        ! is_string($call['provider_id'])
                        || trim($call['provider_id']) === ''
                        || strlen($call['provider_id']) > 128
                        || ! mb_check_encoding($call['provider_id'], 'UTF-8')
                        || preg_match(
                            '/[\x00-\x1F\x7F]/',
                            $call['provider_id']
                        ) === 1
                    )
                )
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }
        }

        return $payload;
    }

    private function functionResponseContent(
        array $pendingCalls,
        array $toolResponses
    ): \stdClass {
        if (count($pendingCalls) !== count($toolResponses)) {
            throw new AgentProviderException(
                AgentProviderException::INVALID_REQUEST
            );
        }

        $parts = [];
        foreach ($pendingCalls as $index => $pendingCall) {
            $toolResponse = $toolResponses[$index] ?? null;
            if (
                ! is_array($toolResponse)
                || $toolResponse['name'] !== $pendingCall['name']
                || (
                    $pendingCall['provider_id'] !== null
                    && $toolResponse['id'] !== $pendingCall['provider_id']
                )
            ) {
                throw new AgentProviderException(
                    AgentProviderException::INVALID_REQUEST
                );
            }

            $response = [
                'name' => $toolResponse['name'],
                'response' => $toolResponse['response'],
            ];
            if ($pendingCall['provider_id'] !== null) {
                $response['id'] = $pendingCall['provider_id'];
            }
            $parts[] = ['functionResponse' => $response];
        }

        return json_decode(
            json_encode(
                ['role' => 'user', 'parts' => $parts],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            ),
            false,
            32,
            JSON_THROW_ON_ERROR
        );
    }

    private function isJsonObject(mixed $value): bool
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (! is_string($key) || ! $this->isJsonValue($item)) {
                return false;
            }
        }

        return true;
    }

    private function isJsonValue(mixed $value, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }
        if (
            $value === null
            || is_string($value)
            || is_bool($value)
            || is_int($value)
        ) {
            return true;
        }
        if (is_float($value)) {
            return is_finite($value);
        }
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (
                (! is_int($key) && ! is_string($key))
                || ! $this->isJsonValue($item, $depth + 1)
            ) {
                return false;
            }
        }

        return true;
    }

    private function jsonObjectToArray(\stdClass $value): array
    {
        $result = [];
        foreach (get_object_vars($value) as $key => $item) {
            $result[$key] = $this->jsonValueToArray($item);
        }

        return $result;
    }

    private function jsonValueToArray(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            return $this->jsonObjectToArray($value);
        }
        if (is_array($value)) {
            return array_map(
                fn (mixed $item): mixed => $this->jsonValueToArray($item),
                $value
            );
        }

        return $value;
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
