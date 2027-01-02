<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\KnowledgeIndexingExecutionAttemptService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use Throwable;

class InternalIndexingExecutionLifecycleController extends BaseController
{
    private const IDENTITY_FIELDS = [
        'execution_attempt_uuid',
        'operation_id',
        'correlation_id',
        'organization_id',
        'outbox_event_id',
        'claim_owner',
        'fencing_token',
        'claim_attempt',
    ];

    public function start(): ResponseInterface
    {
        return $this->handle('start');
    }

    public function progress(): ResponseInterface
    {
        return $this->handle('progress');
    }

    public function failure(): ResponseInterface
    {
        return $this->handle('failure');
    }

    private function handle(string $callbackType): ResponseInterface
    {
        $body = $this->request->getJSON(true);
        $identity = $this->authenticatedIdentity($body, $callbackType);
        if ($identity === null) {
            return $this->error(
                403,
                'Execution lifecycle authorization is invalid.'
            );
        }

        try {
            $service = new KnowledgeIndexingExecutionAttemptService();
            if ($callbackType === 'start') {
                $attempt = $service->acceptStartCallback($identity);
            } elseif ($callbackType === 'progress') {
                $sequence = $body['progress_sequence'] ?? null;
                if (
                    ! is_int($sequence)
                    || $sequence < 1
                    || $sequence > 4294967295
                ) {
                    return $this->error(
                        400,
                        'Execution progress sequence is invalid.'
                    );
                }
                $attempt = $service->acceptProgressCallback(
                    $identity,
                    $sequence
                );
            } else {
                $classification = $body['failure_classification'] ?? null;
                if (! is_string($classification)) {
                    return $this->error(
                        400,
                        'Execution failure classification is invalid.'
                    );
                }
                $attempt = $service->acceptFailureCallback(
                    $identity,
                    $classification
                );
            }

            return $this->response
                ->setStatusCode(200)
                ->setJSON([
                    'success' => true,
                    'data' => [
                        'status' => $callbackType === 'failure'
                            ? 'reported'
                            : 'accepted',
                        'execution_attempt_uuid' => (
                            $attempt['execution_attempt_uuid']
                        ),
                        'operation_id' => $identity['operation_id'],
                        'correlation_id' => $identity['correlation_id'],
                        'organization_id' => $identity['organization_id'],
                        'outbox_event_id' => $identity['outbox_event_id'],
                        'claim_owner' => $identity['claim_owner'],
                        'fencing_token' => $identity['fencing_token'],
                        'claim_attempt' => $identity['claim_attempt'],
                        'execution_state' => $attempt['execution_state'],
                        'progress_sequence' => $callbackType === 'progress'
                            ? $attempt['last_progress_sequence']
                            : null,
                    ],
                ]);
        } catch (InvalidArgumentException) {
            return $this->error(
                409,
                'Execution lifecycle callback is stale or invalid.'
            );
        } catch (Throwable) {
            return $this->error(
                503,
                'Execution lifecycle callback could not be recorded.'
            );
        }
    }

    private function authenticatedIdentity(mixed $body, string $type): ?array
    {
        if (! is_array($body)) {
            return null;
        }

        $context = $this->request->getServer(
            'DELEGATED_INTERNAL_CONTEXT'
        );
        $scope = $this->request->getServer('DELEGATED_INTERNAL_SCOPE');
        $operationId = $this->request->getServer(
            'DELEGATED_INTERNAL_OPERATION_ID'
        );
        if (
            ! is_array($context)
            || $scope !== 'knowledge:indexing:lifecycle'
            || ! is_string($operationId)
        ) {
            return null;
        }

        $expectedBodyFields = self::IDENTITY_FIELDS;
        if ($type === 'progress') {
            $expectedBodyFields[] = 'progress_sequence';
        } elseif ($type === 'failure') {
            $expectedBodyFields[] = 'failure_classification';
        }

        if (
            array_diff($expectedBodyFields, array_keys($body)) !== []
            || array_diff(array_keys($body), $expectedBodyFields) !== []
            || array_diff(self::IDENTITY_FIELDS, array_keys($context)) !== []
            || array_diff(array_keys($context), self::IDENTITY_FIELDS) !== []
            || $context['operation_id'] !== $operationId
            || $this->request->getHeaderLine('X-Correlation-ID')
                !== ($context['correlation_id'] ?? null)
        ) {
            return null;
        }

        foreach (self::IDENTITY_FIELDS as $field) {
            if (
                ! array_key_exists($field, $body)
                || ! array_key_exists($field, $context)
                || $body[$field] !== $context[$field]
            ) {
                return null;
            }
        }

        foreach ([
            'execution_attempt_uuid',
            'operation_id',
            'correlation_id',
            'organization_id',
            'outbox_event_id',
            'claim_owner',
        ] as $field) {
            if (
                ! is_string($body[$field])
                || trim($body[$field]) === ''
            ) {
                return null;
            }
        }
        foreach (['fencing_token', 'claim_attempt'] as $field) {
            if (! is_int($body[$field]) || $body[$field] < 1) {
                return null;
            }
        }

        return array_intersect_key(
            $context,
            array_flip(self::IDENTITY_FIELDS)
        );
    }

    private function error(
        int $statusCode,
        string $message
    ): ResponseInterface {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
            ]);
    }
}
