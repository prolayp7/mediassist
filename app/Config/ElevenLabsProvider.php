<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;
use LogicException;

class ElevenLabsProvider extends BaseConfig
{
    public string $apiKey = '';
    public string $agentId = '';
    public string $apiBaseUrl = 'https://api.elevenlabs.io';
    public int $timeoutSeconds = 10;
    public bool $voiceProcessingApproved = false;
    public bool $voiceToolsApproved = false;
    public string $voiceToolWebhookSecret = '';

    public function __construct()
    {
        parent::__construct();

        $this->apiKey = trim((string) env('ELEVENLABS_API_KEY', ''));
        $this->agentId = trim((string) env('ELEVENLABS_AGENT_ID', ''));
        $this->apiBaseUrl = rtrim(trim((string) env(
            'ELEVENLABS_API_BASE_URL',
            $this->apiBaseUrl
        )), '/');
        $this->timeoutSeconds = self::integerSetting(
            env('ELEVENLABS_REQUEST_TIMEOUT', $this->timeoutSeconds)
        );
        $approval = filter_var(
            env('ELEVENLABS_VOICE_PROCESSING_APPROVED', false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
        $this->voiceProcessingApproved = $approval === true;
        $toolsApproval = filter_var(
            env('ELEVENLABS_VOICE_TOOLS_APPROVED', false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
        $this->voiceToolsApproved = $toolsApproval === true;
        $this->voiceToolWebhookSecret = trim((string) env(
            'ELEVENLABS_VOICE_TOOL_WEBHOOK_SECRET',
            ''
        ));
    }

    public function validate(): void
    {
        if (
            $this->apiKey === ''
            || $this->agentId === ''
            || $this->timeoutSeconds < 1
            || $this->timeoutSeconds > 30
            || filter_var($this->apiBaseUrl, FILTER_VALIDATE_URL) === false
        ) {
            throw new LogicException(
                'ElevenLabs voice provider configuration is invalid.'
            );
        }

        $scheme = parse_url($this->apiBaseUrl, PHP_URL_SCHEME);
        if (
            ENVIRONMENT === 'production'
            && strtolower((string) $scheme) !== 'https'
        ) {
            throw new LogicException(
                'ElevenLabs voice provider configuration is invalid.'
            );
        }
    }

    private static function integerSetting(mixed $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return $integer === false ? -1 : $integer;
    }
}
