<?php

namespace App\Filters;

use App\Services\CsrfService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\{RequestInterface,ResponseInterface};

class CsrfProtectionFilter implements FilterInterface
{
    private CsrfService $csrfService;

    public function __construct()
    {
        $this->csrfService = new CsrfService();
    }

    public function before(RequestInterface $request, $arguments = null)
    {
        // Explicitly require CSRF validation for selected routes,
        // including login and password recovery.
        $csrfRequired = is_array($arguments)
            && in_array('required', $arguments, true);

        // External Bearer-token API clients do not use cookie authentication.
        if (!$csrfRequired && $this->usesBearerAuthentication($request)) {
            return null;
        }

        // Validate request origin.
        $origin = $request->getHeaderLine('Origin');

        if (!$this->isAllowedOrigin($origin)) {
            return $this->forbidden('Invalid request origin.');
        }

        // Reject cross-site requests.
        $fetchSite = strtolower($request->getHeaderLine('Sec-Fetch-Site'));

        if ($fetchSite === 'cross-site') {
            return $this->forbidden('Cross-site requests are not allowed.');
        }

        // Read CSRF cookie and request header.
        $cookieToken = $request->getCookie('mediassist_csrf_token');
        $headerToken = $request->getHeaderLine('X-CSRF-Token');

        if (
            !is_string($cookieToken)
            || $cookieToken === ''
            || $headerToken === ''
            || !hash_equals($cookieToken, $headerToken)
        ) {
            return $this->forbidden('Invalid or missing CSRF token.');
        }

        // Validate token signature and expiry.
        if (!$this->csrfService->validateToken($headerToken)) {
            return $this->forbidden('CSRF token validation failed.');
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

    /**
     * Determine whether the request uses Bearer authentication.
     *
     * This only identifies the authentication transport.
     * AuthenticationFilter remains responsible for validating
     * the actual JWT.
     */
    private function usesBearerAuthentication(RequestInterface $request): bool
    {
        $authorizationHeader = trim(
            $request->getHeaderLine('Authorization')
        );

        return preg_match('/^Bearer\s+\S+$/i', $authorizationHeader) === 1;
    }

    /**
     * Validate the request Origin against configured origins.
     */
    private function isAllowedOrigin(string $origin): bool
    {
        $allowedOrigins = array_filter(
            array_map(
                'trim',
                explode(',', env('MEDIASSIST_ALLOWED_ORIGINS', ''))
            )
        );

        return $origin !== ''
            && in_array($origin, $allowedOrigins, true);
    }

    /**
     * Return a standardized CSRF validation error.
     */
    private function forbidden(string $message): ResponseInterface
    {
        return service('response')
            ->setStatusCode(403)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}