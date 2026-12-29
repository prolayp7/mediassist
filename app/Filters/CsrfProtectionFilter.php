<?php

namespace App\Filters;

use App\Services\CsrfService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class CsrfProtectionFilter implements FilterInterface
{
    private CsrfService $csrfService;

    public function __construct()
    {
        $this->csrfService = new CsrfService();
    }

    public function before(
        RequestInterface $request,
        $arguments = null
    ) {
        if (! $this->isAllowedOrigin($request)) {
            return $this->forbidden();
        }

        $fetchSite = strtolower(
            $request->getHeaderLine('Sec-Fetch-Site')
        );

        if ($fetchSite === 'cross-site') {
            return $this->forbidden();
        }

        $cookieToken = $request->getCookie(
            'mediassist_csrf_token'
        );

        $headerToken = $request->getHeaderLine(
            'X-CSRF-Token'
        );

        if (
            ! is_string($cookieToken) ||
            $cookieToken === '' ||
            $headerToken === '' ||
            ! hash_equals($cookieToken, $headerToken) ||
            ! $this->csrfService->validateToken($headerToken)
        ) {
            return $this->forbidden();
        }

        return null;
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        $arguments = null
    ) {
        // No post-processing required.
    }

    private function isAllowedOrigin(
        RequestInterface $request
    ): bool {
        $origin = rtrim(
            trim($request->getHeaderLine('Origin')),
            '/'
        );

        // Browser requests to these endpoints must provide Origin.
        if ($origin === '') {
            return false;
        }

        $configuredOrigins = explode(
            ',',
            (string) env('MEDIASSIST_ALLOWED_ORIGINS', '')
        );

        $allowedOrigins = array_filter(
            array_map(
                static fn ($value) => rtrim(trim($value), '/'),
                $configuredOrigins
            )
        );

        return in_array($origin, $allowedOrigins, true);
    }

    private function forbidden(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => 'CSRF validation failed.',
            ]);
    }
}