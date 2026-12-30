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
        /*
         * Some endpoints, especially browser login, must always
         * enforce CSRF protection even if an Authorization header
         * happens to be present.
         */
        $csrfRequired = is_array($arguments)
            && in_array('required', $arguments, true);

        /*
         * External API clients using Bearer authentication do not
         * rely on automatically attached browser cookies.
         *
         * Their actual token validity is checked by AuthenticationFilter.
         *
         * Do not apply this exemption to endpoints marked "required".
         */
        if (! $csrfRequired && $this->usesBearerAuthentication($request)) {
            return null;
        }

        // Validate the request Origin.
        if (! $this->isAllowedOrigin($request)) {
            return $this->forbidden();
        }

        // Reject cross-site browser requests.
        $fetchSite = strtolower(
            $request->getHeaderLine('Sec-Fetch-Site')
        );

        if ($fetchSite === 'cross-site') {
            return $this->forbidden();
        }

        // Read the CSRF cookie.
        $cookieToken = $request->getCookie(
            'mediassist_csrf_token'
        );

        // Read the CSRF request header.
        $headerToken = $request->getHeaderLine(
            'X-CSRF-Token'
        );

        // Validate cookie/header equality and token signature.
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

    /**
     * Determine whether the request uses Bearer authentication.
     *
     * This only identifies the authentication transport.
     * AuthenticationFilter remains responsible for validating
     * the actual JWT.
     */
    private function usesBearerAuthentication(
        RequestInterface $request
    ): bool {
        $authorizationHeader = trim(
            $request->getHeaderLine('Authorization')
        );

        return preg_match(
            '/^Bearer\s+\S+$/i',
            $authorizationHeader
        ) === 1;
    }

    /**
     * Validate the request Origin against configured origins.
     */
    private function isAllowedOrigin(
        RequestInterface $request
    ): bool {
        $origin = rtrim(
            trim($request->getHeaderLine('Origin')),
            '/'
        );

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

    /**
     * Return a standardized CSRF validation error.
     */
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