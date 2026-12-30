<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class WebAuthenticationFilter implements FilterInterface
{
    private AuthenticationFilter $authenticationFilter;

    public function __construct()
    {
        $this->authenticationFilter = new AuthenticationFilter();
    }

    public function before(
        RequestInterface $request,
        $arguments = null
    ) {
        $result = $this->authenticationFilter->before(
            $request,
            $arguments
        );

        if ($result instanceof ResponseInterface) {
            return redirect()->to('/login');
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
}