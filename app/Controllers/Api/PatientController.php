<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Services\PatientProfileService;
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use RuntimeException;
use DomainException; //This ensures authorization failures return HTTP 403 instead of being reported as server errors.
use Throwable;

class PatientController extends BaseController
{
    private PatientProfileService $patientProfileService;

    public function __construct()
    {
        $this->patientProfileService = new PatientProfileService();
    }

    /**
     * Create a patient profile for an existing user.
     *
     * POST /api/v1/patients
     */
    public function create(): ResponseInterface
    {
        try {
            $data = $this->getJsonPayload();

            if ($data === null) {
                return $this->errorResponse(
                    'A valid JSON request body is required.',
                    400
                );
            }

            if (
                ! array_key_exists('user_id', $data)
                || filter_var(
                    $data['user_id'],
                    FILTER_VALIDATE_INT
                ) === false
                || (int) $data['user_id'] <= 0
            ) {
                return $this->errorResponse(
                    'A valid user_id is required.',
                    422
                );
            }

            $allowedFields = [
                'user_id',
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            if (
                !isset($data['user_id'])
                || !is_int($data['user_id'])
                || $data['user_id'] <= 0
            ) {
                return $this->errorResponse(
                    'A valid integer user_id is required.',
                    422
                );
            }

            $userId = (int) $data['user_id'];

            unset($data['user_id']);

            $profile = $this->patientProfileService->createProfile(
                $userId,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response
                ->setStatusCode(201)
                ->setJSON([
                    'success' => true,
                    'message' => 'Patient profile created successfully.',
                    'data'    => $profile,
                ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::create] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to create patient profile.',
                500
            );
        }
    }

    /**
     * Retrieve patient profile by profile ID.
     *
     * GET /api/v1/patients/{id}
     */
    public function show(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid patient profile ID.',
                    400
                );
            }

           $profile = $this->patientProfileService->getProfileById($id,$this->getActorUserId());

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile retrieved successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::show] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve patient profile.',
                500
            );
        }
    }

    /**
     * Update patient profile by profile ID.
     *
     * PUT /api/v1/patients/{id}
     */
    public function update(int $id): ResponseInterface
    {
        try {
            if ($id <= 0) {
                return $this->errorResponse(
                    'Invalid patient profile ID.',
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
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if ($data === []) {
                return $this->errorResponse(
                    'At least one profile field is required.',
                    422
                );
            }

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $profile = $this->patientProfileService->updateProfile(
                $id,
                $data,
                $this->getActorUserId(),
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile updated successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::update] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update patient profile.',
                500
            );
        }
    }

    /**
     * Retrieve authenticated patient's own profile.
     *
     * GET /api/v1/patients/me
     */
    public function me(): ResponseInterface
    {
        try {
            $userId = $this->getActorUserId();

            if ($userId === null) {
                return $this->errorResponse(
                    'Authentication is required.',
                    401
                );
            }

            $profile = $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile retrieved successfully.',
                'data'    => $profile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::me] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to retrieve patient profile.',
                500
            );
        }
    }

    /**
     * Update authenticated patient's own profile.
     *
     * PUT /api/v1/patients/me
     */
    public function updateMe(): ResponseInterface
    {
        try {
            $userId = $this->getActorUserId();

            if ($userId === null) {
                return $this->errorResponse(
                    'Authentication is required.',
                    401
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
                'date_of_birth',
                'gender',
                'emergency_contact_name',
                'emergency_contact_phone',
            ];

            if (! $this->hasOnlyAllowedFields($data, $allowedFields)) {
                return $this->errorResponse(
                    'Request contains unsupported fields.',
                    422
                );
            }

            $profile = $this->patientProfileService
                ->getAuthenticatedPatientProfile($userId);

            $updatedProfile = $this->patientProfileService->updateProfile(
                (int) $profile['id'],
                $data,
                $userId,
                $this->requestContext()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Patient profile updated successfully.',
                'data'    => $updatedProfile,
            ]);

        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );

        } catch (RuntimeException $e) {
            return $this->handleRuntimeException($e);

        } catch (DomainException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        } catch (Throwable $e) {
            log_message(
                'error',
                '[PatientController::updateMe] ' . $e->getMessage()
            );

            return $this->errorResponse(
                'Unable to update patient profile.',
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
     * Retrieve JSON request payload.
     */
    private function getJsonPayload(): ?array
    {
        $data = $this->request->getJSON(true);

        return is_array($data) ? $data : null;
    }

    /**
     * Reject unsupported request fields.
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
     * Map expected runtime exceptions.
     */
    private function handleRuntimeException(
        RuntimeException $e
    ): ResponseInterface {
        $message = $e->getMessage();

        if (str_contains(strtolower($message), 'not found')) {
            return $this->errorResponse(
                $message,
                404
            );
        }

        if (
            str_contains(strtolower($message), 'already exists')
        ) {
            return $this->errorResponse(
                $message,
                409
            );
        }

        log_message(
            'error',
            '[PatientController] Unexpected runtime exception: ' . $message
        );

        return $this->errorResponse(
            'An internal error occurred while processing the request.',
            500
        );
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
}