<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Models\{AppointmentModel,PaymentModel,PatientProfileModel};
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class SlotHoldService
{
    private BaseConnection $db;
    private AppointmentModel $appointmentModel;
    private PaymentModel $paymentModel;
    private PatientProfileModel $patientProfileModel;
    private AuthorizationService $authorizationService;
    private AuditLogService $auditLogService;
    private StripePaymentService $stripePaymentService;

    public function __construct(
        ?BaseConnection $db = null,
        ?AppointmentModel $appointmentModel = null,
        ?PaymentModel $paymentModel = null,
        ?PatientProfileModel $patientProfileModel = null,
        ?AuthorizationService $authorizationService = null,
        ?AuditLogService $auditLogService = null,
        ?StripePaymentService $stripePaymentService = null
    ) {
        $this->db = $db ?? Database::connect();
        $this->appointmentModel =
            $appointmentModel ?? new AppointmentModel($this->db);
        $this->paymentModel = $paymentModel ?? new PaymentModel($this->db);
        $this->patientProfileModel =
            $patientProfileModel ?? new PatientProfileModel($this->db);
        $this->authorizationService =
            $authorizationService ?? new AuthorizationService();
        $this->auditLogService =
            $auditLogService ?? new AuditLogService(null, $this->db);
        $this->stripePaymentService =
            $stripePaymentService ?? new StripePaymentService($this->db, $this->paymentModel);
    }

    /**
     * Atomically hold a published slot and initialize its payment intent.
     */
    public function createHoldAndPayment(
        int $actorUserId,
        array $data,
        array $context = []
    ): array {
        if ($actorUserId <= 0) {
            throw new InvalidArgumentException(
                'A valid authenticated patient is required.'
            );
        }

        $this->assertAllowedFields(
            $data,
            [
                'availability_slot_id',
                'consultation_mode',
                'reason_for_visit',
                'idempotency_key',
            ]
        );

        if (!$this->authorizationService->hasRole($actorUserId, 'patient')) {
            throw new DomainException('Only patients can book consultations.');
        }

        $slotId = $this->positiveInteger(
            $data['availability_slot_id'] ?? null,
            'A valid availability slot is required.'
        );
        $mode = $data['consultation_mode'] ?? 'in_person';
        if (!is_string($mode) || !in_array($mode, ['in_person', 'video'], true)) {
            throw new InvalidArgumentException('Invalid consultation mode.');
        }

        $reason = $data['reason_for_visit'] ?? null;
        if ($reason !== null) {
            if (!is_string($reason)) {
                throw new InvalidArgumentException(
                    'Reason for visit must be a string or null.'
                );
            }
            $reason = trim($reason);
            if (mb_strlen($reason) > 2000) {
                throw new InvalidArgumentException(
                    'Reason for visit cannot exceed 2000 characters.'
                );
            }
            $reason = $reason === '' ? null : $reason;
        }

        $idempotencyKey = $data['idempotency_key'] ?? null;
        if (
            !is_string($idempotencyKey)
            || !preg_match('/^[a-zA-Z0-9._:-]{16,100}$/', $idempotencyKey)
        ) {
            throw new InvalidArgumentException(
                'A valid idempotency key is required.'
            );
        }

        $patient = $this->patientProfileModel->findByUserId($actorUserId);
        if ($patient === null) {
            throw new DomainException('Patient profile not found.');
        }

        $this->db->transBegin();

        try {
            $lockedPatient = $this->db->query(
                'SELECT pp.id, u.status
                FROM patient_profiles pp
                INNER JOIN users u ON u.id = pp.user_id
                WHERE pp.id = ? AND pp.user_id = ?
                    AND u.deleted_at IS NULL
                FOR UPDATE',
                [(int) $patient['id'], $actorUserId]
            )->getRowArray();

            if ($lockedPatient === null || $lockedPatient['status'] !== 'active') {
                throw new DomainException('Patient account is not active.');
            }

            $existing = $this->db->query(
                'SELECT id, availability_slot_id, consultation_mode,
                    reason_for_visit, status
                FROM appointments
                WHERE created_by_user_id = ? AND idempotency_key = ?
                LIMIT 1
                FOR UPDATE',
                [$actorUserId, $idempotencyKey]
            )->getRowArray();

            if ($existing !== null) {
                if (
                    (int) $existing['availability_slot_id'] !== $slotId
                    || $existing['consultation_mode'] !== $mode
                    || $existing['reason_for_visit'] !== $reason
                ) {
                    throw new IdempotencyConflictException(
                        'This idempotency key was already used for another booking request.'
                    );
                }

                if ($existing['status'] !== AppointmentModel::STATUS_PENDING_PAYMENT) {
                    throw new DomainException(
                        'This booking request is no longer payable.'
                    );
                }

                $payment = $this->db->query(
                    'SELECT id FROM payments
                    WHERE appointment_id = ?
                    ORDER BY id DESC LIMIT 1',
                    [(int) $existing['id']]
                )->getRowArray();

                if ($payment === null) {
                    throw new RuntimeException(
                        'The pending booking has no payment record.'
                    );
                }

                $appointmentId = (int) $existing['id'];
                $paymentId = (int) $payment['id'];
                $this->commitOrFail();
            } else {
                $slot = $this->db->query(
                    'SELECT
                        s.*,
                        dp.user_id AS doctor_user_id,
                        dp.consultation_fee,
                        dp.verification_status,
                        u.status AS doctor_status,
                        u.deleted_at AS doctor_deleted_at
                    FROM availability_slots s
                    INNER JOIN doctor_profiles dp
                        ON dp.id = s.doctor_profile_id
                    INNER JOIN users u ON u.id = dp.user_id
                    INNER JOIN user_roles ur ON ur.user_id = u.id
                    INNER JOIN roles r ON r.id = ur.role_id
                    WHERE s.id = ? AND r.slug = ?
                    LIMIT 1
                    FOR UPDATE',
                    [$slotId, 'doctor']
                )->getRowArray();

                if (
                    $slot === null
                    || $slot['verification_status'] !== 'verified'
                    || $slot['doctor_status'] !== 'active'
                    || $slot['doctor_deleted_at'] !== null
                ) {
                    throw new DomainException(
                        'This doctor or availability slot is not bookable.'
                    );
                }

                if (
                    $slot['status'] !== 'available'
                    || $slot['hold_expires_at'] !== null
                ) {
                    throw new DomainException(
                        'This appointment slot is no longer available. Please choose another time.'
                    );
                }

                $startAt = new \DateTimeImmutable(
                    $slot['starts_at_utc'],
                    new \DateTimeZone('UTC')
                );
                if ($startAt <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
                    throw new DomainException(
                        'This appointment time has already passed.'
                    );
                }

                $overlap = $this->db->query(
                    "SELECT id FROM appointments
                    WHERE patient_profile_id = ?
                        AND status IN ('pending', 'pending_payment', 'confirmed')
                        AND scheduled_start_at < ?
                        AND scheduled_end_at > ?
                    LIMIT 1
                    FOR UPDATE",
                    [
                        (int) $lockedPatient['id'],
                        $slot['ends_at_utc'],
                        $slot['starts_at_utc'],
                    ]
                )->getRowArray();
                if ($overlap !== null) {
                    throw new DomainException(
                        'You already have an appointment during this time.'
                    );
                }

                $amountMinor = $this->amountToMinorUnits(
                    (string) $slot['consultation_fee']
                );
                $now = gmdate('Y-m-d H:i:s');
                $holdExpiresAt = gmdate('Y-m-d H:i:s', time() + 600);
                $appointmentId = (int) $this->appointmentModel->insert([
                    'appointment_number' => $this->appointmentNumber(),
                    'patient_profile_id' => (int) $lockedPatient['id'],
                    'doctor_profile_id' => (int) $slot['doctor_profile_id'],
                    'availability_slot_id' => $slotId,
                    'scheduled_start_at' => $slot['starts_at_utc'],
                    'scheduled_end_at' => $slot['ends_at_utc'],
                    'timezone' => $slot['timezone'],
                    'status' => AppointmentModel::STATUS_PENDING_PAYMENT,
                    'consultation_mode' => $mode,
                    'consultation_fee' => $slot['consultation_fee'],
                    'reason_for_visit' => $reason,
                    'created_by_user_id' => $actorUserId,
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($appointmentId <= 0) {
                    throw new RuntimeException(
                        'Unable to create the consultation hold.'
                    );
                }

                $paymentId = (int) $this->paymentModel->insert([
                    'appointment_id' => $appointmentId,
                    'provider' => 'stripe',
                    'idempotency_key' => 'consultation-payment-' . $appointmentId,
                    'amount_minor' => $amountMinor,
                    'currency' => 'INR',
                    'status' => PaymentModel::STATUS_PENDING,
                    'refund_amount_minor' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($paymentId <= 0) {
                    throw new RuntimeException(
                        'Unable to create the consultation payment.'
                    );
                }

                $this->db->table('availability_slots')
                    ->where('id', $slotId)
                    ->where('status', 'available')
                    ->update([
                        'status' => 'held',
                        'hold_expires_at' => $holdExpiresAt,
                        'updated_at' => $now,
                    ]);

                if ($this->db->affectedRows() !== 1) {
                    throw new DomainException(
                        'This appointment slot was just booked by someone else. Choose another time.'
                    );
                }

                $this->auditLogService->record(
                    $actorUserId,
                    'consultation.hold_created',
                    'appointment',
                    $appointmentId,
                    [],
                    [
                        'availability_slot_id' => $slotId,
                        'payment_id' => $paymentId,
                        'status' => AppointmentModel::STATUS_PENDING_PAYMENT,
                        'hold_expires_at' => $holdExpiresAt,
                    ],
                    [],
                    $context['ip_address'] ?? null,
                    $context['user_agent'] ?? null
                );

                $this->commitOrFail();
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        $paymentIntent = $this->stripePaymentService->createPaymentIntent(
            $paymentId,
            $actorUserId
        );

        $appointment = $this->appointmentModel->find($appointmentId);
        if ($appointment === null) {
            throw new RuntimeException(
                'The held consultation could not be retrieved.'
            );
        }

        return [
            'appointment' => [
                'id' => (int) $appointment['id'],
                'appointment_number' => $appointment['appointment_number'],
                'scheduled_start_at' => $appointment['scheduled_start_at'],
                'scheduled_end_at' => $appointment['scheduled_end_at'],
                'timezone' => $appointment['timezone'],
                'status' => $appointment['status'],
                'consultation_fee' => $appointment['consultation_fee'],
                'consultation_mode' => $appointment['consultation_mode'],
            ],
            'payment' => $paymentIntent,
        ];
    }

    private function amountToMinorUnits(string $amount): int
    {
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/', $amount, $matches)) {
            throw new DomainException(
                'Doctor consultation fee is invalid.'
            );
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');
        $minorUnits = ($whole * 100) + $fraction;

        if ($minorUnits <= 0) {
            throw new DomainException(
                'This doctor does not have a payable consultation fee configured.'
            );
        }

        return $minorUnits;
    }

    private function positiveInteger(mixed $value, string $message): int
    {
        if (
            !(is_int($value) || (is_string($value) && ctype_digit($value)))
            || (int) $value <= 0
        ) {
            throw new InvalidArgumentException($message);
        }

        return (int) $value;
    }

    private function assertAllowedFields(array $data, array $allowed): void
    {
        $unexpected = array_diff(array_keys($data), $allowed);
        if ($unexpected !== []) {
            throw new InvalidArgumentException(
                'Unsupported booking fields: ' . implode(', ', $unexpected)
            );
        }
    }

    private function appointmentNumber(): string
    {
        return 'APT-' . strtoupper(bin2hex(random_bytes(8)));
    }

    private function commitOrFail(): void
    {
        if (!$this->db->transCommit()) {
            throw new RuntimeException(
                'Unable to commit the consultation hold.'
            );
        }
    }
}
