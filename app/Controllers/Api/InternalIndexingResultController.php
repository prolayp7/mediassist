<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\KnowledgeIndexingResultService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use Throwable;

class InternalIndexingResultController extends BaseController
{
    public function receive(): ResponseInterface
    {
        $result = $this->request->getJSON(true);
        if (! is_array($result)) {
            return $this->error(
                400,
                'A valid indexing result is required.'
            );
        }

        try {
            $response = (new KnowledgeIndexingResultService())
                ->process($result);

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'data' => $response,
                ]);
        } catch (InvalidArgumentException) {
            return $this->error(
                422,
                'Indexing result validation failed.'
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'Indexing result could not be recorded.'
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
