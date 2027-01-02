<?php

namespace App\Services;

use App\Models\KnowledgeIngestionOutboxModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class KnowledgeIndexingExecutionAttemptService
{
    public const STATE_PREPARED = 'PREPARED';
    public const STATE_STARTED = 'STARTED';
    public const STATE_RUNNING = 'RUNNING';
    public const STATE_FAILURE_REPORTED = 'FAILURE_REPORTED';
    public const STATE_COMPLETED = 'COMPLETED';
    public const STATE_FAILURE_ACCEPTED = 'FAILURE_ACCEPTED';
    public const STATE_OUTCOME_UNKNOWN = 'OUTCOME_UNKNOWN';
    public const STATE_RESOLVED_NOT_EXECUTED = 'RESOLVED_NOT_EXECUTED';
    public const STATE_RESOLVED_STOPPED = 'RESOLVED_STOPPED';

    private const UNRESOLVED_STATES = [
        self::STATE_PREPARED,
        self::STATE_STARTED,
        self::STATE_RUNNING,
        self::STATE_FAILURE_REPORTED,
        self::STATE_OUTCOME_UNKNOWN,
    ];

    private const REDISPATCH_SAFE_STATES = [
        self::STATE_RESOLVED_NOT_EXECUTED,
        self::STATE_RESOLVED_STOPPED,
    ];

    private const TRANSITIONS = [
        self::STATE_PREPARED => [
            self::STATE_STARTED,
            self::STATE_OUTCOME_UNKNOWN,
            self::STATE_RESOLVED_NOT_EXECUTED,
            self::STATE_COMPLETED,
            self::STATE_FAILURE_ACCEPTED,
        ],
        self::STATE_STARTED => [
            self::STATE_RUNNING,
            self::STATE_OUTCOME_UNKNOWN,
            self::STATE_FAILURE_REPORTED,
            self::STATE_COMPLETED,
            self::STATE_FAILURE_ACCEPTED,
            self::STATE_RESOLVED_STOPPED,
        ],
        self::STATE_RUNNING => [
            self::STATE_RUNNING,
            self::STATE_OUTCOME_UNKNOWN,
            self::STATE_FAILURE_REPORTED,
            self::STATE_COMPLETED,
            self::STATE_FAILURE_ACCEPTED,
            self::STATE_RESOLVED_STOPPED,
        ],
        self::STATE_OUTCOME_UNKNOWN => [
            self::STATE_COMPLETED,
            self::STATE_FAILURE_ACCEPTED,
        ],
        self::STATE_FAILURE_REPORTED => [
            self::STATE_COMPLETED,
            self::STATE_FAILURE_ACCEPTED,
        ],
        self::STATE_COMPLETED => [],
        self::STATE_FAILURE_ACCEPTED => [],
        self::STATE_RESOLVED_NOT_EXECUTED => [],
        self::STATE_RESOLVED_STOPPED => [],
    ];

    private const NOT_EXECUTED_EVIDENCE = [
        'LOCAL_PRE_REQUEST_FAILURE',
        'PYTHON_AUTHORIZATION_REJECTED',
        'PYTHON_REQUEST_REJECTED',
    ];

    private const FAILURE_REPORT_CLASSIFICATIONS = [
        'AUTHORIZATION_REJECTED',
        'EXECUTION_DEADLINE_EXCEEDED',
        'INDEXING_EXECUTION_FAILED',
        'INDEXING_PROVIDER_FAILED',
        'RESULT_SUBMISSION_REJECTED',
    ];

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public static function isUnresolvedState(string $state): bool
    {
        return in_array($state, self::UNRESOLVED_STATES, true);
    }

    public static function blocksRedispatch(array $attempt): bool
    {
        return ($attempt['active_job_id'] ?? null) !== null
            || self::isUnresolvedState(
                (string) ($attempt['execution_state'] ?? '')
            );
    }

    public static function isRedispatchSafeState(string $state): bool
    {
        return in_array($state, self::REDISPATCH_SAFE_STATES, true);
    }

    public static function canAcceptResultState(string $state): bool
    {
        return in_array(
            $state,
            [
                self::STATE_STARTED,
                self::STATE_RUNNING,
                self::STATE_FAILURE_REPORTED,
                self::STATE_OUTCOME_UNKNOWN,
            ],
            true
        );
    }

    public static function isLegalTransition(
        string $from,
        string $to
    ): bool {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public function createPreparedWithinTransaction(
        array $outbox,
        array $job,
        string $claimOwner,
        int $fencingToken,
        int $claimAttempt
    ): array {
        $jobId = (int) ($job['id'] ?? 0);
        $outboxId = (int) ($outbox['id'] ?? 0);
        $correlationId = (string) ($job['correlation_id'] ?? '');
        if (
            $jobId < 1
            || $outboxId < 1
            || (int) ($outbox['job_id'] ?? 0) !== $jobId
            || (int) ($outbox['document_id'] ?? 0)
                !== (int) ($job['document_id'] ?? 0)
            || (int) ($outbox['document_version_id'] ?? 0)
                !== (int) ($job['document_version_id'] ?? 0)
            || (string) ($outbox['event_id'] ?? '') === ''
            || (string) ($outbox['delivery_status'] ?? '')
                !== KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
            || (string) ($outbox['lease_owner'] ?? '') !== $claimOwner
            || (int) ($outbox['fencing_token'] ?? 0) !== $fencingToken
            || (int) ($outbox['attempt_count'] ?? 0) !== $claimAttempt
            || (int) ($outbox['legacy_execution_unresolved'] ?? 0) !== 0
            || (string) ($outbox['lease_expires_at'] ?? '')
                <= $this->databaseNow()
            || $correlationId === ''
            || $claimOwner === ''
            || $fencingToken < 1
            || $claimAttempt < 1
        ) {
            throw new InvalidArgumentException(
                'Execution-attempt claim identity is invalid.'
            );
        }

        $active = $this->db->query(
            'SELECT id FROM knowledge_indexing_execution_attempts
             WHERE active_job_id = ? LIMIT 1 FOR UPDATE',
            [$jobId]
        )->getRowArray();
        if ($active !== null) {
            throw new RuntimeException(
                'An unresolved execution attempt already exists for this job.'
            );
        }

        $latestAttempt = $this->db->query(
            'SELECT execution_state, outbox_id, fencing_token, claim_attempt
             FROM knowledge_indexing_execution_attempts
             WHERE job_id = ?
             ORDER BY id DESC
             LIMIT 1 FOR UPDATE',
            [$jobId]
        )->getRowArray();
        if ($latestAttempt !== null
            && (
                (int) $latestAttempt['outbox_id'] !== $outboxId
                || (int) $latestAttempt['claim_attempt']
                    !== $claimAttempt - 1
                || (int) $latestAttempt['fencing_token'] + 1
                    !== $fencingToken
                || ! self::isRedispatchSafeState(
                    (string) $latestAttempt['execution_state']
                )
            )
        ) {
            throw new RuntimeException(
                'The prior execution attempt does not authorize a new claim.'
            );
        }
        if ($latestAttempt === null
            && ($claimAttempt !== 1 || $fencingToken !== 1)
        ) {
            throw new RuntimeException(
                'A claim without execution history is not the first claim.'
            );
        }

        $now = $this->databaseNow();
        $attemptUuid = $this->uuid();
        $inserted = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )->insert([
            'execution_attempt_uuid' => $attemptUuid,
            'outbox_id' => $outboxId,
            'job_id' => $jobId,
            'active_job_id' => $jobId,
            'correlation_id' => $correlationId,
            'claim_owner' => $claimOwner,
            'fencing_token' => $fencingToken,
            'claim_attempt' => $claimAttempt,
            'execution_state' => self::STATE_PREPARED,
            'failure_classification' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'started_at' => null,
            'heartbeat_at' => null,
            'terminal_at' => null,
        ]);

        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to persist the indexing execution attempt.'
            );
        }

        $attempt = [
            'execution_attempt_uuid' => $attemptUuid,
            'outbox_id' => $outboxId,
            'job_id' => $jobId,
            'active_job_id' => $jobId,
            'correlation_id' => $correlationId,
            'claim_owner' => $claimOwner,
            'fencing_token' => $fencingToken,
            'claim_attempt' => $claimAttempt,
            'execution_state' => self::STATE_PREPARED,
        ];
        $this->appendTransitionAudit(
            $attempt,
            null,
            self::STATE_PREPARED,
            null,
            $job
        );

        return $attempt;
    }

    public function markStarted(
        string $executionAttemptUuid,
        array $claim
    ): array {
        return $this->transition(
            $executionAttemptUuid,
            $claim,
            self::STATE_STARTED
        );
    }

    public function markRunning(
        string $executionAttemptUuid,
        array $claim,
        ?int $progressSequence = null
    ): array {
        return $this->transition(
            $executionAttemptUuid,
            $claim,
            self::STATE_RUNNING,
            null,
            null,
            $progressSequence
        );
    }

    public function acceptStartCallback(array $identity): array
    {
        $executionAttemptUuid = (string) (
            $identity['execution_attempt_uuid'] ?? ''
        );

        return $this->transition(
            $executionAttemptUuid,
            $identity,
            self::STATE_STARTED,
            null,
            $identity
        );
    }

    public function acceptProgressCallback(
        array $identity,
        int $progressSequence
    ): array {
        $executionAttemptUuid = (string) (
            $identity['execution_attempt_uuid'] ?? ''
        );

        return $this->transition(
            $executionAttemptUuid,
            $identity,
            self::STATE_RUNNING,
            null,
            $identity,
            $progressSequence
        );
    }

    public function acceptFailureCallback(
        array $identity,
        string $failureClassification
    ): array {
        if (! in_array(
            $failureClassification,
            self::FAILURE_REPORT_CLASSIFICATIONS,
            true
        )) {
            throw new InvalidArgumentException(
                'Execution failure classification is invalid.'
            );
        }

        $executionAttemptUuid = (string) (
            $identity['execution_attempt_uuid'] ?? ''
        );

        return $this->transition(
            $executionAttemptUuid,
            $identity,
            self::STATE_FAILURE_REPORTED,
            $failureClassification,
            $identity
        );
    }

    public function markOutcomeUnknown(
        string $executionAttemptUuid,
        array $claim,
        string $failureClassification
    ): array {
        return $this->transition(
            $executionAttemptUuid,
            $claim,
            self::STATE_OUTCOME_UNKNOWN,
            $failureClassification
        );
    }

    public function markResolvedNotExecuted(
        string $executionAttemptUuid,
        array $claim,
        string $evidence
    ): array {
        if (! in_array($evidence, self::NOT_EXECUTED_EVIDENCE, true)) {
            throw new InvalidArgumentException(
                'Authoritative non-execution evidence is required.'
            );
        }

        return $this->transition(
            $executionAttemptUuid,
            $claim,
            self::STATE_RESOLVED_NOT_EXECUTED,
            $evidence
        );
    }

    public function lockForAcceptedResult(
        int $outboxId,
        int $jobId,
        string $correlationId,
        array $claim
    ): ?array {
        return $this->db->query(
            'SELECT a.*, o.event_id AS outbox_event_id
             FROM knowledge_indexing_execution_attempts a
             INNER JOIN knowledge_ingestion_outbox o ON o.id = a.outbox_id
             WHERE a.outbox_id = ?
               AND a.job_id = ?
               AND a.correlation_id = ?
               AND a.claim_owner = ?
               AND a.fencing_token = ?
               AND a.claim_attempt = ?
             LIMIT 1 FOR UPDATE',
            [
                $outboxId,
                $jobId,
                $correlationId,
                (string) ($claim['claim_owner'] ?? ''),
                (int) ($claim['fencing_token'] ?? 0),
                (int) ($claim['claim_attempt'] ?? 0),
            ]
        )->getRowArray();
    }

    public function acceptResultWithinTransaction(
        array $attempt,
        array $result,
        array $job,
        string $nextState
    ): array {
        if (! in_array(
            $nextState,
            [self::STATE_COMPLETED, self::STATE_FAILURE_ACCEPTED],
            true
        )) {
            throw new InvalidArgumentException(
                'Accepted result execution state is invalid.'
            );
        }

        $claim = [
            'outbox_event_id' => (string) $result['outbox_event_id'],
            'correlation_id' => (string) $result['correlation_id'],
            'claim_owner' => (string) $result['claim_owner'],
            'fencing_token' => (int) $result['fencing_token'],
            'claim_attempt' => (int) $result['claim_attempt'],
        ];
        $this->assertAttemptIdentity($attempt, $claim);

        return $this->transitionWithinTransaction(
            $attempt,
            $nextState,
            $nextState === self::STATE_FAILURE_ACCEPTED
                ? 'INDEXING_RESULT_FAILED'
                : null,
            $job
        );
    }

    private function transition(
        string $executionAttemptUuid,
        array $claim,
        string $nextState,
        ?string $failureClassification = null,
        ?array $callbackIdentity = null,
        ?int $progressSequence = null
    ): array {
        if ($executionAttemptUuid === '') {
            throw new InvalidArgumentException(
                'Execution-attempt identity is required.'
            );
        }

        $initial = $this->db->query(
            'SELECT job_id FROM knowledge_indexing_execution_attempts
             WHERE execution_attempt_uuid = ? LIMIT 1',
            [$executionAttemptUuid]
        )->getRowArray();
        if ($initial === null) {
            throw new InvalidArgumentException(
                'Execution attempt was not found.'
            );
        }

        if (! $this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin execution-attempt transition.'
            );
        }

        try {
            $job = $this->db->query(
                'SELECT * FROM knowledge_ingestion_jobs
                 WHERE id = ? LIMIT 1 FOR UPDATE',
                [(int) $initial['job_id']]
            )->getRowArray();
            if ($job === null) {
                throw new InvalidArgumentException(
                    'Execution-attempt job was not found.'
                );
            }

            $outbox = $this->db->query(
                'SELECT * FROM knowledge_ingestion_outbox
                 WHERE job_id = ? AND event_id = ? LIMIT 1 FOR UPDATE',
                [
                    (int) $job['id'],
                    (string) ($claim['outbox_event_id'] ?? ''),
                ]
            )->getRowArray();
            if ($outbox === null) {
                throw new InvalidArgumentException(
                    'Execution-attempt outbox event was not found.'
                );
            }

            $attempt = $this->db->query(
                'SELECT a.*, o.event_id AS outbox_event_id
                 FROM knowledge_indexing_execution_attempts a
                 INNER JOIN knowledge_ingestion_outbox o
                    ON o.id = a.outbox_id
                 WHERE a.execution_attempt_uuid = ?
                   AND a.outbox_id = ?
                   AND a.job_id = ?
                 LIMIT 1 FOR UPDATE',
                [
                    $executionAttemptUuid,
                    (int) $outbox['id'],
                    (int) $job['id'],
                ]
            )->getRowArray();
            if ($attempt === null) {
                throw new InvalidArgumentException(
                    'Execution-attempt claim identity does not match.'
                );
            }

            $this->assertAttemptIdentity($attempt, $claim);
            if (
                (string) $outbox['delivery_status']
                    !== KnowledgeIngestionOutboxModel::STATUS_DISPATCHING
                || (string) ($outbox['lease_owner'] ?? '')
                    !== (string) $attempt['claim_owner']
                || (int) $outbox['fencing_token']
                    !== (int) $attempt['fencing_token']
                || (int) $outbox['attempt_count']
                    !== (int) $attempt['claim_attempt']
                || (string) ($job['correlation_id'] ?? '')
                    !== (string) $attempt['correlation_id']
                || (int) ($attempt['active_job_id'] ?? 0)
                    !== (int) $job['id']
            ) {
                throw new InvalidArgumentException(
                    'Execution attempt is not bound to the current P2 claim.'
                );
            }
            if (in_array(
                $nextState,
                [
                    self::STATE_STARTED,
                    self::STATE_RUNNING,
                    self::STATE_FAILURE_REPORTED,
                ],
                true
            )) {
                $databaseNow = $this->databaseNow();
                if ((string) ($outbox['lease_expires_at'] ?? '')
                    <= $databaseNow
                ) {
                    throw new InvalidArgumentException(
                        'An expired P2 claim cannot be advanced.'
                    );
                }
            }
            if ($callbackIdentity !== null) {
                $this->assertCallbackIdentity(
                    $callbackIdentity,
                    $attempt,
                    $outbox,
                    $job
                );
            }

            $currentState = (string) $attempt['execution_state'];
            $isDuplicateStart = $nextState === self::STATE_STARTED
                && $currentState === self::STATE_STARTED;
            $isDuplicateFailure = $nextState === self::STATE_FAILURE_REPORTED
                && $currentState === self::STATE_FAILURE_REPORTED
                && (string) ($attempt['failure_classification'] ?? '')
                    === $failureClassification;
            $isDuplicateProgress = $nextState === self::STATE_RUNNING
                && $currentState === self::STATE_RUNNING
                && $progressSequence !== null
                && $progressSequence
                    === (int) ($attempt['last_progress_sequence'] ?? 0);

            if (
                $nextState === self::STATE_RUNNING
                && $progressSequence !== null
                && $progressSequence
                    < (int) ($attempt['last_progress_sequence'] ?? 0)
            ) {
                throw new InvalidArgumentException(
                    'Execution progress sequence is stale.'
                );
            }
            if (
                $nextState === self::STATE_RUNNING
                && $progressSequence !== null
                && $progressSequence
                    === (int) ($attempt['last_progress_sequence'] ?? 0)
                && ! $isDuplicateProgress
            ) {
                throw new InvalidArgumentException(
                    'Execution progress sequence is invalid.'
                );
            }
            if (
                $isDuplicateStart
                || $isDuplicateFailure
                || $isDuplicateProgress
            ) {
                if (
                    $this->db->transStatus() === false
                    || ! $this->db->transCommit()
                ) {
                    throw new RuntimeException(
                        'Unable to commit duplicate execution callback.'
                    );
                }

                return $attempt;
            }

            $updatedAttempt = $this->transitionWithinTransaction(
                $attempt,
                $nextState,
                $failureClassification,
                $job,
                $progressSequence
            );

            if ($this->db->transStatus() === false
                || ! $this->db->transCommit()
            ) {
                throw new RuntimeException(
                    'Unable to commit execution-attempt transition.'
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return $updatedAttempt;
    }

    private function transitionWithinTransaction(
        array $attempt,
        string $nextState,
        ?string $failureClassification,
        array $job,
        ?int $progressSequence = null
    ): array {
        $currentState = (string) $attempt['execution_state'];
        if (! self::isLegalTransition($currentState, $nextState)) {
            throw new InvalidArgumentException(
                'Execution-attempt state transition is not allowed.'
            );
        }

        if ($nextState === self::STATE_RESOLVED_STOPPED) {
            throw new InvalidArgumentException(
                'No authoritative execution-stop evidence provider exists.'
            );
        }
        if ($nextState === self::STATE_RESOLVED_NOT_EXECUTED
            && (
                $currentState !== self::STATE_PREPARED
                || ! in_array(
                    $failureClassification,
                    self::NOT_EXECUTED_EVIDENCE,
                    true
                )
            )
        ) {
            throw new InvalidArgumentException(
                'Authoritative non-execution evidence is required.'
            );
        }
        if (
            $nextState === self::STATE_FAILURE_REPORTED
            && (
                ! in_array(
                    $currentState,
                    [self::STATE_STARTED, self::STATE_RUNNING],
                    true
                )
                || ! in_array(
                    $failureClassification,
                    self::FAILURE_REPORT_CLASSIFICATIONS,
                    true
                )
            )
        ) {
            throw new InvalidArgumentException(
                'Execution failure cannot be reported from this state.'
            );
        }
        if (
            $nextState === self::STATE_RUNNING
            && $progressSequence !== null
            && (
                $progressSequence < 1
                || $progressSequence > 4294967295
                || $progressSequence
                    <= (int) ($attempt['last_progress_sequence'] ?? 0)
            )
        ) {
            throw new InvalidArgumentException(
                'Execution progress sequence is invalid.'
            );
        }
        if ($failureClassification !== null
            && preg_match(
                '/\A[A-Z0-9_]{1,64}\z/',
                $failureClassification
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Execution-attempt failure classification is invalid.'
            );
        }

        $now = $this->databaseNow();
        $terminal = in_array(
            $nextState,
            [
                self::STATE_COMPLETED,
                self::STATE_FAILURE_ACCEPTED,
                self::STATE_RESOLVED_NOT_EXECUTED,
                self::STATE_RESOLVED_STOPPED,
            ],
            true
        );
        $startedAt = $attempt['started_at'] ?? null;
        if ($startedAt === null
            && in_array(
                $nextState,
                [
                    self::STATE_STARTED,
                    self::STATE_RUNNING,
                    self::STATE_COMPLETED,
                    self::STATE_FAILURE_ACCEPTED,
                ],
                true
            )
        ) {
            $startedAt = $now;
        }
        $update = [
            'execution_state' => $nextState,
            'failure_classification' => $failureClassification,
            'active_job_id' => $terminal ? null : (int) $job['id'],
            'updated_at' => $now,
            'started_at' => $startedAt,
            'heartbeat_at' => $nextState === self::STATE_RUNNING
                ? $now
                : ($attempt['heartbeat_at'] ?? null),
            'last_progress_sequence' => $nextState === self::STATE_RUNNING
                && $progressSequence !== null
                    ? $progressSequence
                    : (int) ($attempt['last_progress_sequence'] ?? 0),
            'terminal_at' => $terminal ? $now : null,
        ];

        $changed = $this->db->table(
            'knowledge_indexing_execution_attempts'
        )
            ->where('id', (int) $attempt['id'])
            ->where('execution_state', $currentState)
            ->update($update);
        if ($changed === false || $this->db->affectedRows() !== 1) {
            throw new RuntimeException(
                'Execution attempt changed during state transition.'
            );
        }

        $updatedAttempt = array_merge($attempt, $update);
        $this->appendTransitionAudit(
            $updatedAttempt,
            $currentState,
            $nextState,
            $failureClassification,
            $job
        );

        return $updatedAttempt;
    }

    private function assertAttemptIdentity(
        array $attempt,
        array $claim
    ): void {
        if (
            ! is_string($claim['outbox_event_id'] ?? null)
            || ! is_string($claim['correlation_id'] ?? null)
            || ! is_string($claim['claim_owner'] ?? null)
            || $claim['outbox_event_id'] === ''
            || $claim['correlation_id'] === ''
            || $claim['claim_owner'] === ''
            || (string) ($attempt['outbox_event_id'] ?? '')
                !== $claim['outbox_event_id']
            || (string) $attempt['correlation_id']
                !== $claim['correlation_id']
            || (string) $attempt['claim_owner']
                !== $claim['claim_owner']
            || (int) $attempt['fencing_token']
                !== (int) ($claim['fencing_token'] ?? 0)
            || (int) $attempt['claim_attempt']
                !== (int) ($claim['claim_attempt'] ?? 0)
        ) {
            throw new InvalidArgumentException(
                'Execution-attempt P2 claim identity does not match.'
            );
        }
    }

    private function assertCallbackIdentity(
        array $identity,
        array $attempt,
        array $outbox,
        array $job
    ): void {
        $expected = [
            'execution_attempt_uuid' => (
                (string) $attempt['execution_attempt_uuid']
            ),
            'operation_id' => (string) ($job['operation_id'] ?? ''),
            'correlation_id' => (string) $job['correlation_id'],
            'organization_id' => (string) $job['organization_id'],
            'outbox_event_id' => (string) $outbox['event_id'],
            'claim_owner' => (string) $attempt['claim_owner'],
            'fencing_token' => (int) $attempt['fencing_token'],
            'claim_attempt' => (int) $attempt['claim_attempt'],
        ];

        foreach ($expected as $field => $value) {
            if (
                ! array_key_exists($field, $identity)
                || $identity[$field] !== $value
            ) {
                throw new InvalidArgumentException(
                    'Execution lifecycle identity does not match the active attempt.'
                );
            }
        }
    }

    private function appendTransitionAudit(
        array $attempt,
        ?string $previousState,
        string $nextState,
        ?string $failureClassification,
        array $job
    ): void {
        $eventId = $this->uuid();
        $inserted = $this->db->table('knowledge_audit_events')->insert([
            'event_id' => $eventId,
            'event_type' => 'KNOWLEDGE_INDEXING_EXECUTION_ATTEMPT_STATE',
            'actor_type' => 'SYSTEM',
            'actor_user_id' => null,
            'document_id' => (int) $job['document_id'],
            'document_version_id' => (int) $job['document_version_id'],
            'job_id' => (int) $job['id'],
            'generation_id' => $job['target_generation_id'] === null
                ? null
                : (int) $job['target_generation_id'],
            'operation_id' => $job['operation_id'] ?? null,
            'correlation_id' => (string) $attempt['correlation_id'],
            'previous_state' => $previousState,
            'new_state' => $nextState,
            'sequence_number' => (int) $attempt['claim_attempt'],
            'fencing_version' => (int) $attempt['fencing_token'],
            'metadata' => json_encode([
                'execution_attempt_uuid' => (
                    $attempt['execution_attempt_uuid']
                ),
                'outbox_event_id' => $this->eventIdForOutbox(
                    (int) $attempt['outbox_id']
                ),
                'claim_owner' => $attempt['claim_owner'],
                'failure_classification' => $failureClassification,
            ], JSON_UNESCAPED_SLASHES),
            'outcome' => in_array(
                $nextState,
                [
                    self::STATE_COMPLETED,
                    self::STATE_RESOLVED_NOT_EXECUTED,
                    self::STATE_RESOLVED_STOPPED,
                ],
                true
            )
                ? 'SUCCESS'
                : (
                    $nextState === self::STATE_FAILURE_ACCEPTED
                        ? 'FAILURE'
                        : 'PENDING'
                ),
            'failure_code' => $failureClassification,
            'created_at' => $this->databaseNow(),
        ]);
        if ($inserted === false) {
            throw new RuntimeException(
                'Unable to append execution-attempt audit.'
            );
        }
    }

    private function eventIdForOutbox(int $outboxId): ?string
    {
        $row = $this->db->table('knowledge_ingestion_outbox')
            ->select('event_id')
            ->where('id', $outboxId)
            ->get()
            ->getRowArray();

        return $row === null ? null : (string) $row['event_id'];
    }

    private function databaseNow(): string
    {
        $row = $this->db->query(
            'SELECT CURRENT_TIMESTAMP AS now'
        )->getRowArray();

        return (string) ($row['now'] ?? date('Y-m-d H:i:s'));
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8)
            . '-'
            . substr($hex, 8, 4)
            . '-'
            . substr($hex, 12, 4)
            . '-'
            . substr($hex, 16, 4)
            . '-'
            . substr($hex, 20, 12);
    }
}
