<?php

namespace App\Services\Agent;

use CodeIgniter\HTTP\CURLRequest;
use Config\GeminiProvider as GeminiProviderConfig;
use Closure;

final class AgentProviderFactory
{
    private readonly ?Closure $sleeper;

    public function __construct(
        private readonly ?GeminiProviderConfig $config = null,
        private readonly ?CURLRequest $httpClient = null,
        private readonly ?AgentSecurityLogger $logger = null,
        private readonly ?OutputGuardrails $outputGuardrails = null,
        private readonly ?AgentProviderResponseValidator $responseValidator = null,
        ?callable $sleeper = null
    ) {
        $this->sleeper = $sleeper === null
            ? null
            : Closure::fromCallable($sleeper);
    }

    public function create(): AgentProviderInterface
    {
        return new GeminiProvider(
            $this->config ?? new GeminiProviderConfig(),
            $this->httpClient,
            $this->logger,
            $this->outputGuardrails,
            $this->responseValidator,
            $this->sleeper
        );
    }
}
