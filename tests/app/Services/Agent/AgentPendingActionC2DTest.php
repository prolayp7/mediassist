<?php

namespace Tests\App\Services\Agent;

use App\Models\AgentPendingActionModel;
use CodeIgniter\Test\CIUnitTestCase;

final class AgentPendingActionC2DTest extends CIUnitTestCase
{
    public function testPendingActionStatesAndRoutesAreDeclared(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $migration = file_get_contents(
            APPPATH
            . 'Database/Migrations/2027-01-03-001500_CreateAgentPendingActionsTable.php'
        );
        $this->assertIsString($routes);
        $this->assertStringContainsString(
            'pending-actions',
            $routes
        );
        $this->assertIsString($migration);
        $this->assertStringContainsString(
            'agent_pending_actions',
            $migration
        );
        $this->assertStringContainsString(
            'agent_action_operations',
            $migration
        );
    }

    public function testPendingToolsDoNotExecuteMutationsDirectly(): void
    {
        $booking = file_get_contents(
            APPPATH
            . 'Services/Agent/Tools/CreateBookingRequestTool.php'
        );
        $cancellation = file_get_contents(
            APPPATH
            . 'Services/Agent/Tools/CancelConsultationRequestTool.php'
        );

        $this->assertIsString($booking);
        $this->assertStringContainsString(
            'createBookingRequest',
            $booking
        );
        $this->assertStringNotContainsString(
            'createHoldAndPayment',
            $booking
        );
        $this->assertIsString($cancellation);
        $this->assertStringContainsString(
            'createCancellationRequest',
            $cancellation
        );
        $this->assertStringNotContainsString(
            '$this->cancellationService',
            $cancellation
        );
    }

    public function testApprovalApiContainsNoParameterPayload(): void
    {
        $controller = file_get_contents(
            APPPATH
            . 'Controllers/Api/AgentPendingActionController.php'
        );
        $this->assertIsString($controller);
        $this->assertStringContainsString(
            'approve($userId, $actionId)',
            $controller
        );
        $this->assertStringContainsString(
            'reject($userId, $actionId)',
            $controller
        );
        $this->assertStringNotContainsString(
            'getPost(',
            $controller
        );
    }

    public function testStateConstantsAndConversationBindingExist(): void
    {
        $this->assertSame(
            'PENDING_APPROVAL',
            AgentPendingActionModel::PENDING_APPROVAL
        );
        $this->assertSame(
            'RECONCILIATION_REQUIRED',
            AgentPendingActionModel::REQUIRES_RECONCILIATION
        );
        $service = file_get_contents(
            APPPATH
            . 'Services/Agent/AgentPendingActionService.php'
        );
        $this->assertIsString($service);
        $this->assertStringContainsString(
            'conversationService->owns',
            $service
        );
        $this->assertStringContainsString(
            'FOR UPDATE',
            $service
        );
    }

    public function testFrontendApprovalUsesExplicitButtonsAndSafeText(): void
    {
        $floating = file_get_contents(
            FCPATH . 'assets/js/core/floating-assistant.js'
        );
        $page = file_get_contents(
            FCPATH . 'assets/js/pages/agent/assistant.js'
        );
        $this->assertIsString($floating);
        $this->assertStringContainsString(
            'Approve',
            $floating
        );
        $this->assertStringContainsString(
            'textContent',
            $floating
        );
        $this->assertStringNotContainsString(
            'innerHTML',
            $floating
        );
        $this->assertIsString($page);
        $this->assertStringContainsString(
            'pending-actions',
            $page
        );
    }
}
