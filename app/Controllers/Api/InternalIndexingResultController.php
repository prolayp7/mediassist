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

        $delegatedContext = $this->request->getServer(
            'DELEGATED_INTERNAL_CONTEXT'
        );
        $delegatedOperationId = $this->request->getServer(
            'DELEGATED_INTERNAL_OPERATION_ID'
        );
        if (
            ! is_array($delegatedContext)
            || ! is_string($delegatedOperationId)
        ) {
            return $this->error(
                403,
                'The delegated indexing result authorization is invalid.'
            );
        }

        try {
            $service = new KnowledgeIndexingResultService();
            $response = $service->process(
                $result,
                $delegatedContext,
                $delegatedOperationId
            );

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'data' => $response,
                ]);
        } catch (InvalidArgumentException) {
            try {
                (new KnowledgeIndexingResultService())
                    ->recordRejectedResult(
                        $result,
                        'INVALID_INDEXING_RESULT'
                    );
            } catch (Throwable) {
                // Rejection remains auditable only if persistence succeeds.
            }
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
