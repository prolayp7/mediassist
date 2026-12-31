<?php

namespace App\Services;

use App\Models\AppointmentModel;
use App\Models\PaymentModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeObject;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

class StripeWebhookService
{
    private BaseConnection $db;
    private ?string $webhookSecret;

    public function __construct(
        ?BaseConnection $db = null,
        ?string $webhookSecret = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->webhookSecret = $webhookSecret;
    }

    /**
     * Verify and process one Stripe webhook delivery.
     *
     * @return array{duplicate: bool, status: string}
     */
    public function handle(string $payload, string $signature): array
    {
        if (trim($payload) === '' || trim($signature) === '') {
            throw new \InvalidArgumentException(
                'A Stripe event payload and signature are required.'
            );
        }

        $secret = $this->webhookSecret ?? env('STRIPE_WEBHOOK_SECRET');
        if (
            !is_string($secret)
            || !str_starts_with($secret, 'whsec_')
        ) {
            throw new RuntimeException(
                'Stripe webhook signing secret is not configured.'
            );
        }

        try {
            $event = Webhook::constructEvent($payload, $signature, $secret);
        } catch (SignatureVerificationException | UnexpectedValueException $e) {
            throw new \InvalidArgumentException(
                'Stripe webhook signature or payload is invalid.',
                0,
                $e
            );
        }

        if (
            !is_string($event->id)
            || $event->id === ''
            || !is_string($event->type)
            || $event->type === ''
        ) {
            throw new \InvalidArgumentException(
                'Stripe webhook event is missing its identifier or type.'
            );
        }

        $object = $event->data->object ?? null;
        if (!$object instanceof StripeObject) {
            throw new \InvalidArgumentException(
                'Stripe webhook event has an invalid object.'
            );
        }

        $objectData = $object->toArray();
        if (!is_numeric($event->created)) {
            throw new \InvalidArgumentException(
                'Stripe webhook event has an invalid creation timestamp.'
            );
        }
        $eventCreatedAt = gmdate('Y-m-d H:i:s', (int) $event->created);

        $result = $this->persistAndProcess(
            $event->id,
            $event->type,
            $eventCreatedAt,
            $objectData
        );

        if ($result['retry']) {
            throw new RuntimeException(
                'Stripe event could not be matched to a saved payment yet.'
            );
        }

        return [
            'duplicate' => $result['duplicate'],
            'status' => $result['status'],
        ];
    }

    /**
     * Persist the event and its local state changes in one transaction.
     *
     * @return array{duplicate: bool, retry: bool, status: string}
     */
    private function persistAndProcess(
        string $eventId,
        string $eventType,
        string $eventCreatedAt,
        array $object
    ): array {
        $safePayload = json_encode(
            $this->safePayload($eventId, $eventType, $eventCreatedAt, $object),
            JSON_THROW_ON_ERROR
        );

        if (!$this->db->transBegin()) {
            throw new RuntimeException(
                'Unable to begin Stripe webhook transaction.'
            );
        }

        try {
            $this->queryOrFail(
                'INSERT INTO payment_events (
                    stripe_event_id,
                    event_type,
                    stripe_object_id,
                    event_created_at,
                    processing_status,
                    payload,
                    received_at,
                    created_at,
                    updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                [
                    $eventId,
                    $eventType,
                    $this->stringValue($object['id'] ?? null),
                    $eventCreatedAt,
                    'received',
                    $safePayload,
                ]
            );

            $eventRow = $this->queryOrFail(
                'SELECT id, payment_id, processing_status
                FROM payment_events
                WHERE stripe_event_id = ?
                FOR UPDATE',
                [$eventId]
            )->getRowArray();

            if ($eventRow === null) {
                throw new RuntimeException(
                    'Unable to persist Stripe webhook event.'
                );
            }

            if (in_array(
                $eventRow['processing_status'],
                ['processed', 'ignored', 'needs_review'],
                true
            )) {
                $this->commitOrFail();

                return [
                    'duplicate' => true,
                    'retry' => false,
                    'status' => $eventRow['processing_status'],
                ];
            }

            $result = $this->processPaymentIntentEvent(
                (int) $eventRow['id'],
                $eventType,
                $eventCreatedAt,
                $object
            );

            $this->commitOrFail();

            return [
                'duplicate' => $eventRow['processing_status'] !== 'received',
                'retry' => $result['retry'],
                'status' => $result['status'],
            ];
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->persistFailure($eventId, $e->getMessage());
            throw $e;
        }
    }

    /**
     * @return array{retry: bool, status: string}
     */
    private function processPaymentIntentEvent(
        int $eventRowId,
        string $eventType,
        string $eventCreatedAt,
        array $intent
    ): array {
        $supportedTypes = [
            'payment_intent.succeeded',
            'payment_intent.payment_failed',
            'payment_intent.processing',
            'payment_intent.canceled',
            'charge.refunded',
            'refund.updated',
        ];

        if (!in_array($eventType, $supportedTypes, true)) {
            $this->updateEvent(
                $eventRowId,
                null,
                'ignored',
                'Event type is not used by the consultation payment flow.'
            );

            return ['retry' => false, 'status' => 'ignored'];
        }

        $isRefundEvent = in_array(
            $eventType,
            ['charge.refunded', 'refund.updated'],
            true
        );
        $intentId = $isRefundEvent
            ? $this->stringValue($intent['payment_intent'] ?? null)
            : $this->stringValue($intent['id'] ?? null);
        if ($intentId === null) {
            $this->updateEvent(
                $eventRowId,
                null,
                'needs_review',
                'Stripe payment or refund event has no associated PaymentIntent.'
            );

            return ['retry' => false, 'status' => 'needs_review'];
        }

        $payment = $this->queryOrFail(
            'SELECT
                p.*,
                a.status AS appointment_status,
                a.availability_slot_id,
                a.confirmed_at,
                s.status AS slot_status,
                s.hold_expires_at
            FROM payments p
            INNER JOIN appointments a ON a.id = p.appointment_id
            INNER JOIN availability_slots s
                ON s.id = a.availability_slot_id
            WHERE p.stripe_payment_intent_id = ?
            LIMIT 1
            FOR UPDATE',
            [$intentId]
        )->getRowArray();

        if ($payment === null) {
            $this->updateEvent(
                $eventRowId,
                null,
                'failed',
                'No local payment is associated with this PaymentIntent.'
            );

            return ['retry' => true, 'status' => 'failed'];
        }

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'received',
            null
        );

        if ($isRefundEvent) {
            return $this->processRefundEvent(
                $eventRowId,
                $payment,
                $eventType,
                $intent
            );
        }

        if ($this->isStaleEvent(
            (int) $payment['id'],
            $eventType,
            $eventCreatedAt
        )) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'ignored',
                'Out-of-order Stripe event ignored because a newer payment state was already processed.'
            );

            return ['retry' => false, 'status' => 'ignored'];
        }

        $integrityError = $this->validatePaymentIntent(
            $payment,
            $intent,
            $eventType
        );
        if ($integrityError !== null) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'needs_review',
                $integrityError
            );

            return ['retry' => false, 'status' => 'needs_review'];
        }

        return match ($eventType) {
            'payment_intent.succeeded' =>
                $this->processSucceeded($eventRowId, $payment),
            'payment_intent.payment_failed' =>
                $this->processFailed($eventRowId, $payment, $intent),
            'payment_intent.processing' =>
                $this->processProcessing($eventRowId, $payment),
            'payment_intent.canceled' =>
                $this->processCanceled($eventRowId, $payment),
        };
    }

    /**
     * @return array{retry: false, status: string}
     */
    private function processRefundEvent(
        int $eventRowId,
        array $payment,
        string $eventType,
        array $refundObject
    ): array {
        if ($eventType === 'charge.refunded') {
            $refundedAmount = (int) ($refundObject['amount_refunded'] ?? 0);
            $refundId = null;
            $stripeStatus = !empty($refundObject['refunded'])
                ? 'succeeded'
                : 'pending';
        } else {
            $refundedAmount = (int) ($refundObject['amount'] ?? 0);
            $refundId = $this->stringValue($refundObject['id'] ?? null);
            $stripeStatus = $this->stringValue(
                $refundObject['status'] ?? null
            ) ?? 'unknown';
        }

        if (
            strtolower((string) ($refundObject['currency'] ?? ''))
                !== strtolower((string) $payment['currency'])
            || $refundedAmount !== (int) $payment['amount_minor']
        ) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'needs_review',
                'Stripe refund amount or currency does not match the full local payment.'
            );

            return ['retry' => false, 'status' => 'needs_review'];
        }

        if ($stripeStatus !== 'succeeded') {
            if (in_array($stripeStatus, ['failed', 'canceled'], true)) {
                $this->queryOrFail(
                    'UPDATE payments
                    SET status = ?,
                        stripe_refund_id = COALESCE(?, stripe_refund_id),
                        refund_amount_minor = ?,
                        failure_message = ?,
                        updated_at = UTC_TIMESTAMP()
                    WHERE id = ? AND status <> ?',
                    [
                        PaymentModel::STATUS_REFUND_FAILED,
                        $refundId,
                        $refundedAmount,
                        'Stripe could not complete the refund.',
                        (int) $payment['id'],
                        PaymentModel::STATUS_REFUNDED,
                    ]
                );
            }

            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'processed',
                $stripeStatus === 'failed' || $stripeStatus === 'canceled'
                    ? 'Stripe failed or canceled the refund.'
                    : 'Refund is not yet successful; local refund remains pending.'
            );

            return ['retry' => false, 'status' => 'processed'];
        }

        $this->queryOrFail(
            'UPDATE payments
            SET status = ?,
                stripe_refund_id = COALESCE(?, stripe_refund_id),
                refund_amount_minor = ?,
                refunded_at = COALESCE(refunded_at, UTC_TIMESTAMP()),
                updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [
                PaymentModel::STATUS_REFUNDED,
                $refundId,
                $refundedAmount,
                (int) $payment['id'],
            ]
        );
        if ($payment['appointment_status'] === AppointmentModel::STATUS_CANCELLED) {
            $this->queryOrFail(
                'UPDATE appointments
                SET status = ?, updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND status = ?',
                [
                    AppointmentModel::STATUS_REFUNDED,
                    (int) $payment['appointment_id'],
                    AppointmentModel::STATUS_CANCELLED,
                ]
            );
        }

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'processed',
            null
        );

        return ['retry' => false, 'status' => 'processed'];
    }

    /**
     * @return array{retry: false, status: string}
     */
    private function processSucceeded(int $eventRowId, array $payment): array
    {
        if ($payment['status'] === PaymentModel::STATUS_REFUNDED) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'needs_review',
                'A success event arrived for a payment already marked refunded.'
            );

            return ['retry' => false, 'status' => 'needs_review'];
        }

        $this->queryOrFail(
            'UPDATE payments
            SET status = ?,
                paid_at = COALESCE(paid_at, UTC_TIMESTAMP()),
                failure_code = NULL,
                failure_message = NULL,
                updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [PaymentModel::STATUS_SUCCEEDED, (int) $payment['id']]
        );

        $canConfirm = $payment['appointment_status']
                === AppointmentModel::STATUS_PENDING_PAYMENT
            && $payment['slot_status'] === 'held';

        $alreadyConfirmed = $payment['appointment_status']
                === AppointmentModel::STATUS_CONFIRMED
            && $payment['slot_status'] === 'booked';

        if ($canConfirm) {
            $this->queryOrFail(
                'UPDATE availability_slots
                SET status = ?, hold_expires_at = NULL,
                    updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND status = ?',
                [
                    'booked',
                    (int) $payment['availability_slot_id'],
                    'held',
                ]
            );

            if ($this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'The held availability slot changed during payment confirmation.'
                );
            }

            $this->queryOrFail(
                'UPDATE appointments
                SET status = ?, confirmed_at = UTC_TIMESTAMP(),
                    updated_at = UTC_TIMESTAMP()
                WHERE id = ? AND status = ?',
                [
                    AppointmentModel::STATUS_CONFIRMED,
                    (int) $payment['appointment_id'],
                    AppointmentModel::STATUS_PENDING_PAYMENT,
                ]
            );

            if ($this->db->affectedRows() !== 1) {
                throw new RuntimeException(
                    'The pending appointment changed during payment confirmation.'
                );
            }

            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'processed',
                null
            );

            return ['retry' => false, 'status' => 'processed'];
        }

        if (!$alreadyConfirmed) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'needs_review',
                'Payment succeeded but its appointment hold is no longer confirmable.'
            );

            return ['retry' => false, 'status' => 'needs_review'];
        }

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'processed',
            null
        );

        return ['retry' => false, 'status' => 'processed'];
    }

    /**
     * @return array{retry: false, status: string}
     */
    private function processFailed(
        int $eventRowId,
        array $payment,
        array $intent
    ): array {
        if (in_array(
            $payment['status'],
            [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUNDED,
                PaymentModel::STATUS_CANCELLED,
            ],
            true
        )) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'processed',
                'Stale failure event ignored; a later payment state already exists.'
            );

            return ['retry' => false, 'status' => 'processed'];
        }

        $lastError = $intent['last_payment_error'] ?? [];
        $failureCode = $this->stringValue($lastError['code'] ?? null);
        $failureMessage = $this->stringValue($lastError['message'] ?? null);

        $this->queryOrFail(
            'UPDATE payments
            SET status = ?,
                failure_code = ?,
                failure_message = ?,
                updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [
                PaymentModel::STATUS_REQUIRES_PAYMENT_METHOD,
                $failureCode,
                $failureMessage === null ? null : mb_substr($failureMessage, 0, 2000),
                (int) $payment['id'],
            ]
        );

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'processed',
            null
        );

        return ['retry' => false, 'status' => 'processed'];
    }

    /**
     * @return array{retry: false, status: string}
     */
    private function processProcessing(
        int $eventRowId,
        array $payment
    ): array {
        if (in_array(
            $payment['status'],
            [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUNDED,
                PaymentModel::STATUS_CANCELLED,
            ],
            true
        )) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'processed',
                'Stale processing event ignored; a later payment state already exists.'
            );

            return ['retry' => false, 'status' => 'processed'];
        }

        $this->queryOrFail(
            'UPDATE payments
            SET status = ?, updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [PaymentModel::STATUS_PROCESSING, (int) $payment['id']]
        );

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'processed',
            null
        );

        return ['retry' => false, 'status' => 'processed'];
    }

    /**
     * @return array{retry: false, status: string}
     */
    private function processCanceled(
        int $eventRowId,
        array $payment
    ): array {
        if (in_array(
            $payment['status'],
            [
                PaymentModel::STATUS_SUCCEEDED,
                PaymentModel::STATUS_REFUNDED,
            ],
            true
        )) {
            $this->updateEvent(
                $eventRowId,
                (int) $payment['id'],
                'processed',
                'Stale cancellation event ignored; a successful payment already exists.'
            );

            return ['retry' => false, 'status' => 'processed'];
        }

        $this->queryOrFail(
            'UPDATE payments
            SET status = ?, updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [PaymentModel::STATUS_CANCELLED, (int) $payment['id']]
        );

        $this->updateEvent(
            $eventRowId,
            (int) $payment['id'],
            'processed',
            null
        );

        return ['retry' => false, 'status' => 'processed'];
    }

    private function validatePaymentIntent(
        array $payment,
        array $intent,
        string $eventType
    ): ?string {
        if (
            ($intent['object'] ?? null) !== 'payment_intent'
            || $payment['provider'] !== 'stripe'
        ) {
            return 'Stripe event does not identify the expected payment provider and object.';
        }

        $metadata = $intent['metadata'] ?? [];
        if ($metadata instanceof StripeObject) {
            $metadata = $metadata->toArray();
        }
        if (!is_array($metadata)) {
            return 'PaymentIntent metadata is invalid.';
        }

        if (
            (string) ($metadata['payment_id'] ?? '')
                !== (string) $payment['id']
            || (string) ($metadata['appointment_id'] ?? '')
                !== (string) $payment['appointment_id']
        ) {
            return 'PaymentIntent metadata does not match the local payment.';
        }

        if (
            !is_numeric($intent['amount'] ?? null)
            || (int) $intent['amount'] !== (int) $payment['amount_minor']
            || strtolower((string) ($intent['currency'] ?? ''))
                !== strtolower((string) $payment['currency'])
        ) {
            return 'PaymentIntent amount or currency does not match the local payment.';
        }

        if (
            $eventType === 'payment_intent.succeeded'
            && (
                !is_numeric($intent['amount_received'] ?? null)
                || (int) $intent['amount_received']
                    !== (int) $payment['amount_minor']
            )
        ) {
            return 'Successful PaymentIntent amount received does not match the local payment.';
        }

        return null;
    }

    private function isStaleEvent(
        int $paymentId,
        string $eventType,
        string $eventCreatedAt
    ): bool {
        $latest = $this->queryOrFail(
            "SELECT event_type, event_created_at
            FROM payment_events
            WHERE payment_id = ?
                AND processing_status = 'processed'
                AND event_type IN (
                    'payment_intent.succeeded',
                    'payment_intent.payment_failed',
                    'payment_intent.processing',
                    'payment_intent.canceled'
                )
            ORDER BY event_created_at DESC, id DESC
            LIMIT 1
            FOR UPDATE",
            [$paymentId]
        )->getRowArray();

        if ($latest === null || $latest['event_created_at'] === null) {
            return false;
        }

        if ($latest['event_created_at'] > $eventCreatedAt) {
            return true;
        }

        return $latest['event_created_at'] === $eventCreatedAt
            && $this->eventPriority($eventType)
                < $this->eventPriority($latest['event_type']);
    }

    private function eventPriority(string $eventType): int
    {
        return match ($eventType) {
            'payment_intent.payment_failed' => 1,
            'payment_intent.processing' => 2,
            'payment_intent.canceled' => 3,
            'payment_intent.succeeded' => 4,
            default => 0,
        };
    }

    private function safePayload(
        string $eventId,
        string $eventType,
        string $eventCreatedAt,
        array $object
    ): array {
        $metadata = $object['metadata'] ?? [];
        if ($metadata instanceof StripeObject) {
            $metadata = $metadata->toArray();
        }
        if (!is_array($metadata)) {
            $metadata = [];
        }

        $safeMetadata = [];
        foreach (['payment_id', 'appointment_id', 'appointment_number'] as $key) {
            if (isset($metadata[$key]) && is_scalar($metadata[$key])) {
                $safeMetadata[$key] = (string) $metadata[$key];
            }
        }

        $lastError = $object['last_payment_error'] ?? [];
        if ($lastError instanceof StripeObject) {
            $lastError = $lastError->toArray();
        }
        if (!is_array($lastError)) {
            $lastError = [];
        }

        $safeObject = [
            'id' => $this->stringValue($object['id'] ?? null),
            'object' => $this->stringValue($object['object'] ?? null),
            'status' => $this->stringValue($object['status'] ?? null),
            'amount' => is_numeric($object['amount'] ?? null)
                ? (int) $object['amount']
                : null,
            'amount_received' => is_numeric($object['amount_received'] ?? null)
                ? (int) $object['amount_received']
                : null,
            'amount_refunded' => is_numeric($object['amount_refunded'] ?? null)
                ? (int) $object['amount_refunded']
                : null,
            'refunded' => is_bool($object['refunded'] ?? null)
                ? $object['refunded']
                : null,
            'currency' => $this->stringValue($object['currency'] ?? null),
            'payment_intent' => $this->stringValue(
                $object['payment_intent'] ?? null
            ),
            'metadata' => $safeMetadata,
            'last_payment_error' => [
                'code' => $this->stringValue($lastError['code'] ?? null),
                'decline_code' => $this->stringValue(
                    $lastError['decline_code'] ?? null
                ),
                'message' => $this->stringValue($lastError['message'] ?? null),
            ],
            'cancellation_reason' => $this->stringValue(
                $object['cancellation_reason'] ?? null
            ),
        ];

        return [
            'id' => $eventId,
            'type' => $eventType,
            'created_at' => $eventCreatedAt,
            'data_object' => $safeObject,
        ];
    }

    private function updateEvent(
        int $eventRowId,
        ?int $paymentId,
        string $status,
        ?string $error
    ): void {
        $this->queryOrFail(
            'UPDATE payment_events
            SET payment_id = ?,
                processing_status = ?,
                processing_error = ?,
                processed_at = UTC_TIMESTAMP(),
                updated_at = UTC_TIMESTAMP()
            WHERE id = ?',
            [
                $paymentId,
                $status,
                $error === null ? null : mb_substr($error, 0, 4000),
                $eventRowId,
            ]
        );
    }

    private function persistFailure(string $eventId, string $error): void
    {
        try {
            $this->queryOrFail(
                "UPDATE payment_events
                SET processing_status = 'failed',
                    processing_error = ?,
                    updated_at = UTC_TIMESTAMP()
                WHERE stripe_event_id = ?
                    AND processing_status NOT IN (
                        'processed', 'ignored', 'needs_review'
                    )",
                [mb_substr($error, 0, 4000), $eventId]
            );
        } catch (Throwable $persistError) {
            log_message(
                'error',
                'Unable to persist Stripe webhook processing failure for event {eventId}: {message}',
                [
                    'eventId' => $eventId,
                    'message' => $persistError->getMessage(),
                ]
            );
        }
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function queryOrFail(string $sql, array $binds = []): mixed
    {
        $result = $this->db->query($sql, $binds);
        if ($result === false) {
            throw new RuntimeException(
                'Database operation failed while processing Stripe webhook.'
            );
        }

        return $result;
    }

    private function commitOrFail(): void
    {
        if (!$this->db->transCommit()) {
            throw new RuntimeException(
                'Unable to commit Stripe webhook event.'
            );
        }
    }
}
