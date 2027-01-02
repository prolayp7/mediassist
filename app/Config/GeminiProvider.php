<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class GeminiProvider extends BaseConfig
{
    public string $apiKey = '';
    public string $model = '';
    public string $apiBaseUrl = 'https://generativelanguage.googleapis.com';
    public string $apiVersion = 'v1beta';
    public int $timeoutSeconds = 12;
    public int $maxOutputTokens = 1024;
    public int $maxRetries = 1;

    public function __construct()
    {
        parent::__construct();

        $this->apiKey = trim((string) env('GEMINI_API_KEY', ''));
        $this->model = trim((string) env('GEMINI_MODEL', ''));
        $this->apiBaseUrl = trim((string) env(
            'GEMINI_API_BASE_URL',
            $this->apiBaseUrl
        ));
        $this->apiVersion = trim((string) env(
            'GEMINI_API_VERSION',
            $this->apiVersion
        ));
        $this->timeoutSeconds = self::integerSetting(
            env('GEMINI_TIMEOUT_SECONDS', $this->timeoutSeconds)
        );
        $this->maxOutputTokens = self::integerSetting(
            env('GEMINI_MAX_OUTPUT_TOKENS', $this->maxOutputTokens)
        );
        $this->maxRetries = self::integerSetting(
            env('GEMINI_MAX_RETRIES', $this->maxRetries)
        );
    }

    private static function integerSetting(mixed $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return $integer === false ? -1 : $integer;
    }
}
