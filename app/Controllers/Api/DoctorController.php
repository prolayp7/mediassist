<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\DoctorProfileService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class DoctorController extends BaseController
{
    private DoctorProfileService $doctorProfileService;

    public function __construct()
    {
        $this->doctorProfileService = new DoctorProfileService();
    }

    /**
     * Register a new doctor.
     *
     * POST /api/v1/doctors
     */
    public function register(): ResponseInterface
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
                'name',
                'email',
                'password',
                'phone',
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
                'specialization_ids',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->registerDoctor(
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setStatusCode(201)->setJSON([
                'success' => true,
                'message' => 'Doctor registered successfully. Verification is pending.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::register] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to register doctor.',
                500
            );
        }
    }

    /**
     * Retrieve doctor profile.
     *
     * GET /api/v1/doctors/{id}
     */
    public function show(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $doctor = $this->doctorProfileService
                ->getPublicDoctorProfile($id);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile retrieved successfully.',
                'data'    => $doctor,
            ]);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::show] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to retrieve doctor profile.',
                500
            );
        }
    }

    /**
     * Update doctor profile.
     *
     * PUT /api/v1/doctors/{id}
     */
    public function update(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            $allowedFields = [
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
            ];

            if ($data === []) {
                return $this->errorResponse(
                    'At least one profile field is required.',
                    422
                );
            }

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported or restricted fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->updateProfile(
                $id,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor profile updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::update] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to update doctor profile.',
                500
            );
        }
    }

    /**
     * Verify or reject doctor profile.
     *
     * PATCH /api/v1/doctors/{id}/verification
     */
    public function verify(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if (
                $data === null
                || ! array_key_exists('verification_status', $data)
            ) {
                return $this->errorResponse(
                    'Verification status is required.',
                    422
                );
            }

            if (
                ! $this->hasOnlyAllowedFields(
                    $data,
                    ['verification_status']
                )
            ) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            if (! is_string($data['verification_status'])) {
                return $this->errorResponse(
                    'Verification status must be a string.',
                    422
                );
            }

            $doctor = $this->doctorProfileService->verifyDoctor(
                $id,
                (string) $data['verification_status'],
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor verification status updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message('error', '[DoctorController::verify] ' . $e->getMessage());

            return $this->errorResponse(
                'Unable to update doctor verification status.',
                500
            );
        }
    }

    /**
     * Replace doctor specializations.
     *
     * PUT /api/v1/doctors/{id}/specializations
     */
    public function updateSpecializations(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid doctor profile ID.',
                    400
                );
            }

            $data = $this->getJsonPayload();

            if (
                ! is_array($data)
                || ! isset($data['specialization_ids'])
                || ! is_array($data['specialization_ids'])
            ) {
                return $this->errorResponse(
                    'A specialization_ids array is required.',
                    422
                );
            }

            $allowedFields = [
                'name',
                'email',
                'password',
                'phone',
                'registration_number',
                'qualification',
                'experience_years',
                'consultation_fee',
                'bio',
                'specialization_ids',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $doctor = $this->doctorProfileService
                ->updateSpecializations(
                    $id,
                    $data['specialization_ids'],
                    $this->getActorUserId(),
                    $this->requestContext()
                );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Doctor specializations updated successfully.',
                'data'    => $doctor,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 422);

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);
        } catch (Throwable $e) {
            log_message(
                'error',
                '[DoctorController::updateSpecializations] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update doctor specializations.',
                500
            );
        }
    }

    /**
     * Get authenticated user ID from AuthenticationFilter.
     */
    private function getActorUserId(): ?int
    {
        $userId = $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (
            ! is_numeric($userId)
            || (int) $userId <= 0
        ) {
            return null;
        }

        return (int) $userId;
    }

    /**
     * Build audit context.
     */
    private function requestContext(): array
    {
        return [
            'ip_address' => $this->request->getIPAddress(),
            'user_agent' => $this->request
                ->getUserAgent()
                ->getAgentString(),
        ];
    }

    /**
     * Standard API error response.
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
                'data'    => null,
            ]);
    }


    /**
     * Validate JSON request body.
     */
    private function getJsonPayload(): ?array
    {
        $data = $this->request->getJSON(true);

        if (! is_array($data)) {
            return null;
        }

        return $data;
    }

    /**
     * Reject unexpected request fields.
     */
    private function hasOnlyAllowedFields(
        array $data,
        array $allowedFields
    ): bool {
        return array_diff(
            array_keys($data),
            $allowedFields
        ) === [];
    }

    /**
     * Map expected business exceptions to safe API responses.
     */
    private function handleRuntimeException(
        RuntimeException $e
    ): ResponseInterface {
        $message = $e->getMessage();

        if (str_contains($message, 'not found')) {
            return $this->errorResponse(
                $message,
                404
            );
        }

        if (
            str_contains($message, 'already exists')
            || str_contains($message, 'already registered')
        ) {
            return $this->errorResponse(
                $message,
                409
            );
        }

        log_message(
            'error',
            '[DoctorController] Unexpected runtime exception: ' . $message
        );

        return $this->errorResponse(
            'An internal error occurred while processing the request.',
            500
        );
    }
}