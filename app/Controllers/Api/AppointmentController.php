<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\AppointmentModel;
use App\Services\{AuthorizationService,AppointmentService,ConsultationCancellationService,SlotHoldService};
use CodeIgniter\HTTP\ResponseInterface;
use App\Exceptions\IdempotencyConflictException;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AppointmentController extends BaseController
{
    private AppointmentService $appointmentService;
    private SlotHoldService $slotHoldService;
    private ConsultationCancellationService $cancellationService;

    public function __construct()
    {
        $this->appointmentService = new AppointmentService();
        $this->slotHoldService = new SlotHoldService();
        $this->cancellationService = new ConsultationCancellationService();
    }

    /**
     * POST /api/v1/appointments/hold
     *
     * Hold a published slot and create its server-priced Stripe PaymentIntent.
     */
    public function hold(): ResponseInterface
    {
        try {
            $data = $this->getJsonPayload();
            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $booking = $this->slotHoldService->createHoldAndPayment(
                $this->getActorUserId(),
                $data,
                $this->requestContext()
            );

            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'message' => 'The slot is held for 10 minutes. Complete payment to confirm the consultation.',
                'data' => $booking,
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (IdempotencyConflictException $e) {
            return $this->errorResponse($e->getMessage(), 409);
        } catch (DomainException $e) {
            $statusCode = str_starts_with(
                $e->getMessage(),
                'Only patients'
            ) || str_starts_with(
                $e->getMessage(),
                'Patient account'
            ) ? 403 : 409;

            return $this->errorResponse($e->getMessage(), $statusCode);
        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::hold] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to hold this consultation slot.',
                500
            );
        }
    }

    /**
     * POST /api/v1/appointments
     *
     * Create a slot hold and payment intent.
     */
    public function create(): ResponseInterface
    {
        return $this->hold();
    }

    /**
     * GET /api/v1/appointments/{id}
     *
     * Retrieve an appointment after authorization.
     */
    public function show(int $id): ResponseInterface
    {
        try {
            $appointment = $this->appointmentService
                ->getAppointmentById(
                    $id,
                    $this->getActorUserId()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Appointment retrieved successfully.',
                'data' => $appointment,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (DomainException $e) {
            // Avoid exposing whether another user's appointment exists.
            $statusCode = str_contains(
                strtolower($e->getMessage()),
                'not found'
            ) ? 404 : 403;

            return $this->handleDomainException($e);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::show] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to retrieve appointment.',
                500
            );
        }
    }

    /**
     * GET /api/v1/appointments/admin
     *
     * Retrieve a searchable, paginated appointment list for administrators.
     */
    public function adminAppointments(): ResponseInterface
    {
        try {
            $actorUserId = $this->getActorUserId();
            $authorizationService = new AuthorizationService();
            if (
                !$authorizationService->hasRole($actorUserId, 'admin')
                && !$authorizationService->hasRole(
                    $actorUserId,
                    'super-admin'
                )
            ) {
                return $this->errorResponse(
                    'Administrator access is required.',
                    403
                );
            }

            $statusValue = $this->request->getGet('status');
            if ($statusValue !== null && !is_string($statusValue)) {
                throw new InvalidArgumentException(
                    'Invalid status filter.'
                );
            }
            $status = trim($statusValue ?? '');
            if (
                $status !== ''
                && !in_array(
                    $status,
                    AppointmentModel::getAllowedStatuses(),
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    'Invalid status filter.'
                );
            }

            $page = $this->getIntegerQueryParameter('page', 1);
            $perPage = $this->getIntegerQueryParameter('perPage', 25);
            if ($page < 1 || $perPage < 1 || $perPage > 100) {
                throw new InvalidArgumentException(
                    'Invalid pagination parameters.'
                );
            }

            $searchValue = $this->request->getGet('search');
            if ($searchValue !== null && !is_string($searchValue)) {
                throw new InvalidArgumentException(
                    'Invalid search query.'
                );
            }
            $search = substr(trim($searchValue ?? ''), 0, 100);
            $db = db_connect();

            $buildQuery = static function () use (
                $db,
                $status,
                $search
            ) {
                $query = $db->table('appointments')
                    ->join(
                        'patient_profiles',
                        'patient_profiles.id = appointments.patient_profile_id',
                        'inner'
                    )
                    ->join(
                        'users AS patient_users',
                        'patient_users.id = patient_profiles.user_id',
                        'inner'
                    )
                    ->join(
                        'doctor_profiles',
                        'doctor_profiles.id = appointments.doctor_profile_id',
                        'inner'
                    )
                    ->join(
                        'users AS doctor_users',
                        'doctor_users.id = doctor_profiles.user_id',
                        'inner'
                    );

                if ($status !== '') {
                    $query->where('appointments.status', $status);
                }

                if ($search !== '') {
                    $query->groupStart()
                        ->like(
                            'appointments.appointment_number',
                            $search
                        )
                        ->orLike('patient_users.name', $search)
                        ->orLike('patient_users.email', $search)
                        ->orLike('doctor_users.name', $search)
                        ->groupEnd();
                }

                return $query;
            };

            $totalResult = $buildQuery()
                ->select(
                    'COUNT(DISTINCT appointments.id) AS total',
                    false
                )
                ->get()
                ->getRowArray();
            $total = (int) $totalResult['total'];
            $totalPages = (int) ceil($total / $perPage);
            $page = min($page, max(1, $totalPages));

            $appointments = $buildQuery()
                ->select([
                    'appointments.id',
                    'appointments.appointment_number',
                    'appointments.status',
                    'appointments.scheduled_start_at',
                    'appointments.scheduled_end_at',
                    'appointments.timezone',
                    'appointments.consultation_mode',
                    'appointments.consultation_fee',
                    'appointments.created_at',
                    'patient_users.name AS patient_name',
                    'patient_users.email AS patient_email',
                    'doctor_users.name AS doctor_name',
                    'doctor_profiles.qualification AS doctor_qualification',
                ])
                ->orderBy('appointments.scheduled_start_at', 'DESC')
                ->orderBy('appointments.id', 'DESC')
                ->limit($perPage, ($page - 1) * $perPage)
                ->get()
                ->getResultArray();

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Consultations retrieved successfully.',
                'data' => $appointments,
                'meta' => [
                    'pagination' => [
                        'current_page' => $page,
                        'per_page' => $perPage,
                        'total' => $total,
                        'total_pages' => $totalPages,
                    ],
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::adminAppointments] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to retrieve consultations.',
                500
            );
        }
    }

    /**
     * GET /api/v1/appointments/patient/me
     *
     * Retrieve the authenticated patient's appointments.
     */
    public function patientAppointments(): ResponseInterface
    {
        try {
            $status = $this->request->getGet('status');

            $limit = $this->getIntegerQueryParameter(
                'limit',
                20
            );

            $offset = $this->getIntegerQueryParameter(
                'offset',
                0
            );

            $appointments = $this->appointmentService
                ->getPatientAppointments(
                    $this->getActorUserId(),
                    $status,
                    $limit,
                    $offset
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient appointments retrieved successfully.',
                'data' => $appointments,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (DomainException $e) {
            return $this->handleDomainException($e);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::patientAppointments] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to retrieve patient appointments.',
                500
            );
        }
    }

    /**
     * GET /api/v1/appointments/doctor/me
     *
     * Retrieve the authenticated doctor's appointments.
     */
    public function doctorAppointments(): ResponseInterface
    {
        try {
            $status = $this->request->getGet('status');

            $limit = $this->getIntegerQueryParameter(
                'limit',
                20
            );

            $offset = $this->getIntegerQueryParameter(
                'offset',
                0
            );

            $appointments = $this->appointmentService
                ->getDoctorAppointments(
                    $this->getActorUserId(),
                    $status,
                    $limit,
                    $offset
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor appointments retrieved successfully.',
                'data' => $appointments,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (DomainException $e) {
            return $this->handleDomainException($e);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::doctorAppointments] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to retrieve doctor appointments.',
                500
            );
        }
    }

    /**
     * PATCH /api/v1/appointments/{id}/status
     *
     * Change appointment status.
     */
    public function changeStatus(int $id): ResponseInterface
    {
        try {
            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $allowedFields = [
                'status',
                'reason',
            ];

            $unexpectedFields = array_diff(
                array_keys($data),
                $allowedFields
            );

            if ($unexpectedFields !== []) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            if (
                !isset($data['status'])
                || !is_string($data['status'])
            ) {
                return $this->errorResponse(
                    'A valid appointment status is required.',
                    422
                );
            }

            $reason = $data['reason'] ?? null;

            if (
                $reason !== null
                && !is_string($reason)
            ) {
                return $this->errorResponse(
                    'Reason must be a string or null.',
                    422
                );
            }

            $appointment = $data['status'] === 'cancelled'
                ? $this->cancellationService->cancel(
                    $id,
                    $this->getActorUserId(),
                    $reason,
                    $this->requestContext()
                )
                : $this->appointmentService->changeAppointmentStatus(
                    $id,
                    $this->getActorUserId(),
                    $data['status'],
                    $reason,
                    $this->requestContext()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Appointment status updated successfully.',
                'data' => $appointment,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (DomainException $e) {
            return $this->handleDomainException($e);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[AppointmentController::changeStatus] {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to update appointment status.',
                500
            );
        }
    }

    /**
     * Get authenticated user ID from AuthenticationFilter.
     */
    private function getActorUserId(): int
    {
        return (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );
    }

    /**
     * Decode JSON request payload.
     */
    private function getJsonPayload(): ?array
    {
        $data = $this->request->getJSON(true);

        return is_array($data) ? $data : null;
    }

    /**
     * Read an integer query parameter without accepting
     * malformed numeric values.
     */
    private function getIntegerQueryParameter(
        string $name,
        int $default
    ): int {
        $value = $this->request->getGet($name);

        if ($value === null) {
            return $default;
        }

        if (
            !is_string($value)
            || !preg_match('/^(0|[1-9][0-9]*)$/', $value)
        ) {
            throw new InvalidArgumentException(
                "Invalid {$name} parameter."
            );
        }

        return (int) $value;
    }

    /**
     * Build audit context.
     */
    private function requestContext(): array
    {
        return [
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => $this->request->getUserAgent()->getAgentString(),
        ];
    }

    /**
     * Handle runtime exceptions.
     */
    private function handleRuntimeException(
        RuntimeException $e
    ): ResponseInterface {
        if (str_contains(
            strtolower($e->getMessage()),
            'not found'
        )) {
            return $this->errorResponse(
                $e->getMessage(),
                404
            );
        }

        log_message(
            'error',
            '[AppointmentController] {message}',
            ['message' => $e->getMessage()]
        );

        return $this->errorResponse(
            'Unable to process appointment request.',
            500
        );
    }

    /**
     * Standard error response.
     */
    private function errorResponse(
        string $message,
        int $statusCode
    ): ResponseInterface {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => false,
                'message' => $message,
                'data' => null,
            ]);
    }


    /**
     * Handle domain exceptions consistently.
     */
    private function handleDomainException(
        DomainException $e
    ): ResponseInterface {
        $message = strtolower($e->getMessage());

        if (str_contains($message, 'not found')) {
            return $this->errorResponse(
                $e->getMessage(),
                404
            );
        }

        return $this->errorResponse(
            $e->getMessage(),
            403
        );
    }
}