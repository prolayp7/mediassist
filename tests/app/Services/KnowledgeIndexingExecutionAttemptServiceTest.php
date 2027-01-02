<?php

namespace Tests\App\Services;

use App\Services\KnowledgeIndexingExecutionAttemptService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class KnowledgeIndexingExecutionAttemptServiceTest extends CIUnitTestCase
{
    public function testUnresolvedAttemptsBlockRedispatchRegardlessOfHeartbeat(): void
    {
        foreach ([
            KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
            KnowledgeIndexingExecutionAttemptService::STATE_STARTED,
            KnowledgeIndexingExecutionAttemptService::STATE_RUNNING,
            KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_REPORTED,
            KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
        ] as $state) {
            $this->assertTrue(
                KnowledgeIndexingExecutionAttemptService::blocksRedispatch([
                    'active_job_id' => 41,
                    'execution_state' => $state,
                    'heartbeat_at' => '2000-01-01 00:00:00',
                ]),
                $state
            );
        }
    }

    public function testOnlyAuthoritativelyResolvedAttemptsPermitRedispatch(): void
    {
        foreach ([
            KnowledgeIndexingExecutionAttemptService::STATE_RESOLVED_NOT_EXECUTED,
            KnowledgeIndexingExecutionAttemptService::STATE_RESOLVED_STOPPED,
        ] as $state) {
            $this->assertTrue(
                KnowledgeIndexingExecutionAttemptService::isRedispatchSafeState(
                    $state
                )
            );
            $this->assertFalse(
                KnowledgeIndexingExecutionAttemptService::blocksRedispatch([
                    'active_job_id' => null,
                    'execution_state' => $state,
                ])
            );
        }

        foreach ([
            KnowledgeIndexingExecutionAttemptService::STATE_COMPLETED,
            KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_ACCEPTED,
        ] as $state) {
            $this->assertFalse(
                KnowledgeIndexingExecutionAttemptService::isRedispatchSafeState(
                    $state
                )
            );
        }
    }

    public function testStateMachineRejectsReopeningTerminalOrUnknownAttempts(): void
    {
        $this->assertTrue(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_PREPARED,
                KnowledgeIndexingExecutionAttemptService::STATE_STARTED
            )
        );
        $this->assertTrue(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_RUNNING,
                KnowledgeIndexingExecutionAttemptService::STATE_RUNNING
            )
        );
        $this->assertTrue(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
                KnowledgeIndexingExecutionAttemptService::STATE_COMPLETED
            )
        );
        $this->assertTrue(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_REPORTED,
                KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_ACCEPTED
            )
        );
        $this->assertFalse(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_REPORTED,
                KnowledgeIndexingExecutionAttemptService::STATE_RESOLVED_STOPPED
            )
        );
        $this->assertFalse(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
                KnowledgeIndexingExecutionAttemptService::STATE_RESOLVED_STOPPED
            )
        );
        $this->assertFalse(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_COMPLETED,
                KnowledgeIndexingExecutionAttemptService::STATE_RUNNING
            )
        );
        $this->assertFalse(
            KnowledgeIndexingExecutionAttemptService::isLegalTransition(
                KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_ACCEPTED,
                KnowledgeIndexingExecutionAttemptService::STATE_PREPARED
            )
        );
    }

    public function testResultAcceptanceRequiresAnAuthenticatedStartedAttempt(): void
    {
        $this->assertFalse(
            KnowledgeIndexingExecutionAttemptService::canAcceptResultState(
                KnowledgeIndexingExecutionAttemptService::STATE_PREPARED
            )
        );
        foreach ([
            KnowledgeIndexingExecutionAttemptService::STATE_STARTED,
            KnowledgeIndexingExecutionAttemptService::STATE_RUNNING,
            KnowledgeIndexingExecutionAttemptService::STATE_FAILURE_REPORTED,
            KnowledgeIndexingExecutionAttemptService::STATE_OUTCOME_UNKNOWN,
        ] as $state) {
            $this->assertTrue(
                KnowledgeIndexingExecutionAttemptService::canAcceptResultState(
                    $state
                ),
                $state
            );
        }
    }
}
