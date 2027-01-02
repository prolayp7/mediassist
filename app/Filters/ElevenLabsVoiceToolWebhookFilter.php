<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\{RequestInterface,ResponseInterface};
use Config\ElevenLabsProvider;

final class ElevenLabsVoiceToolWebhookFilter implements FilterInterface
{
    public function before(
        RequestInterface $request,
        $arguments = null
    ): ?ResponseInterface {
        $config = new ElevenLabsProvider();
        $configuredSecret = $config->voiceToolWebhookSecret;

        if (
            ENVIRONMENT === 'production'
            && strtolower(
                trim($request->getHeaderLine('X-Forwarded-Proto'))
            ) !== 'https'
            && strtolower(
                trim($request->getUri()->getScheme())
            ) !== 'https'
        ) {
            return $this->unauthorized();
        }

        $providedSecret = trim(
            $request->getHeaderLine(
                'X-MediAssist-Voice-Tool-Secret'
            )
        );

        if (
            $configuredSecret === ''
            || strlen($configuredSecret) < 32
            || $providedSecret === ''
            || strlen($providedSecret) > 512
        ) {
            return $this->unauthorized();
        }

        if (
            ! hash_equals(
                hash('sha256', $configuredSecret),
                hash('sha256', $providedSecret)
            )
        ) {
            return $this->unauthorized();
        }

        $rateLimitKey = 'mediassist_voice_tool_'
            . hash('sha256', $providedSecret);
        if (
            service('throttler')->check(
                $rateLimitKey,
                60,
                60
            ) === false
        ) {
            return service('response')->setStatusCode(429)->setJSON([
                'success' => false,
                'message' => 'Too many voice tool requests.',
                'data' => null,
                'errors' => ['code' => 'rate_limit'],
            ]);
        }

        $contentLength = trim(
            $request->getHeaderLine('Content-Length')
        );
        if (
            $contentLength !== ''
            && (
                ! ctype_digit($contentLength)
                || (int) $contentLength > 16384
            )
        ) {
            return service('response')->setStatusCode(413)->setJSON([
                'success' => false,
                'message' => 'The voice tool request is too large.',
                'data' => null,
                'errors' => ['code' => 'request_too_large'],
            ]);
        }

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ): void {
    }

    private function unauthorized(): ResponseInterface
    {
        return service('response')->setStatusCode(401)->setJSON([
            'success' => false,
            'message' => 'Voice tool authentication failed.',
            'data' => null,
            'errors' => ['code' => 'voice_tool_authentication_failed'],
        ]);
    }
}
