<?php

namespace Tests\App\Services\Agent;

use App\Services\Agent\AgentPendingActionService;
use CodeIgniter\Test\CIUnitTestCase;
use DomainException;
use ReflectionClass;
use ReflectionMethod;

final class AgentPendingActionReliabilityTest extends CIUnitTestCase
{
    public function testPayloadHashMismatchFailsClosed(): void
    {
        $row = $this->bookingRow();
        $row['payload_json'] = '{"availability_slot_id":22,"consultation_mode":"video"}';

        $this->expectException(DomainException::class);
        $this->validatePayload($row);
    }

    public function testBookingPayloadCannotChangeTargetSlot(): void
    {
        $row = $this->bookingRow();
        $row['target_entity_id'] = 99;

        $this->expectException(DomainException::class);
        $this->validatePayload($row);
    }

    public function testActionTypeTamperingFailsClosed(): void
    {
        $row = $this->bookingRow();
        $row['action_type'] = 'cancel_consultation';

        $this->expectException(DomainException::class);
        $this->validatePayload($row);
    }

    public function testCancellationProposalRequiresItsOriginalSnapshot(): void
    {
        $payload = [
            'appointment_id' => 37,
            'reason' => null,
            'expected_status' => 'confirmed',
            'expected_scheduled_start_at' => '2027-01-10 10:00:00',
            'expected_scheduled_end_at' => '2027-01-10 10:30:00',
            'expected_availability_slot_id' => 12,
            'expected_consultation_mode' => 'video',
        ];
        unset($payload['expected_status']);
        $row = $this->row(
            'cancel_consultation',
            'appointment',
            37,
            $payload
        );

        $this->expectException(DomainException::class);
        $this->validatePayload($row);
    }

    public function testLeaseExpiryIsDetectedWithoutMakingItExecutable(): void
    {
        $service = (new ReflectionClass(
            AgentPendingActionService::class
        ))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(
            AgentPendingActionService::class,
            'isLeaseExpired'
        );

        $this->assertTrue($method->invoke($service, '2000-01-01 00:00:00'));
        $this->assertFalse(
            $method->invoke($service, '2999-01-01 00:00:00')
        );
        $this->assertTrue($method->invoke($service, null));
    }

    private function bookingRow(): array
    {
        return $this->row(
            'create_booking_request',
            'availability_slot',
            21,
            [
                'availability_slot_id' => 21,
                'consultation_mode' => 'video',
            ]
        );
    }

    private function row(
        string $actionType,
        string $targetType,
        int $targetId,
        array $payload
    ): array {
        $serialized = json_encode($payload, JSON_UNESCAPED_SLASHES);

        return [
            'action_type' => $actionType,
            'target_entity_type' => $targetType,
            'target_entity_id' => $targetId,
            'payload_json' => $serialized,
            'payload_hash' => hash('sha256', $serialized),
        ];
    }

    private function validatePayload(array $row): array
    {
        $service = (new ReflectionClass(
            AgentPendingActionService::class
        ))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(
            AgentPendingActionService::class,
            'validatedPayload'
        );

        return $method->invoke($service, $row);
    }
}
