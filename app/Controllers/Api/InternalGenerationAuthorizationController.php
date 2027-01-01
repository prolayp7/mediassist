<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\KnowledgeGenerationAuthorizationService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use Throwable;

class InternalGenerationAuthorizationController extends BaseController
{
    public function verify(): ResponseInterface
    {
        $context = $this->request->getServer(
            'DELEGATED_INTERNAL_CONTEXT'
        );
        $context = is_array($context) ? $context : [];

        try {
            $response = (new KnowledgeGenerationAuthorizationService())
                ->authorize($context);

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'data' => $response,
                ]);
        } catch (InvalidArgumentException) {
            return $this->error(
                403,
                'Generation authorization failed.'
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'Generation authorization is unavailable.'
            );
        }
    }

    private function error(int $statusCode, string $message): ResponseInterface
    {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}
