<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Models\DoctorProfileModel;
use App\Services\{AvailabilitySlotPublishingService,DoctorAvailabilityService};
use CodeIgniter\HTTP\ResponseInterface;
use InvalidArgumentException;
use DomainException;
use RuntimeException;
use App\Exceptions\{AuthorizationException,ResourceNotFoundException};
use JsonException;
use Throwable;

class DoctorAvailabilityController extends BaseController
{
    private ?DoctorAvailabilityService $availabilityService = null;
    private ?AvailabilitySlotPublishingService $publishedSlotService = null;

    /**
     * Get the availability service.
     */
    private function availability(): DoctorAvailabilityService
    {
        return $this->availabilityService
            ??= new DoctorAvailabilityService();
    }



    private function publishedSlots(): AvailabilitySlotPublishingService
    {
        return $this->publishedSlotService
            ??= new AvailabilitySlotPublishingService();
    }


   

    /**
     * Get authenticated user ID from AuthenticationFilter.
     */
    private function authenticatedUserId(): int
    {
        $userId = $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (
            !is_numeric($userId)
            || (int) $userId <= 0
        ) {
            throw new DomainException(
                'Authenticated user information is unavailable.'
            );
        }

        return (int) $userId;
    }

    private function authenticatedDoctorProfileId(): int
    {
        $profile = (new DoctorProfileModel())->findByUserId(
            $this->authenticatedUserId()
        );

        if ($profile === null) {
            throw new ResourceNotFoundException(
                'Doctor profile not found.'
            );
        }

        return (int) $profile['id'];
    }

    private function requestedExceptionDate(): string
    {
        $date = $this->request->getGet('date');

        if (!is_string($date) || trim($date) === '') {
            throw new InvalidArgumentException(
                'An exception date is required.'
            );
        }

        return $date;
    }

    /**
     * Validate doctor profile ID.
     */
    private function validateDoctorProfileId(string $id): int
    {
        if (!ctype_digit($id) || (int) $id <= 0) {
            throw new InvalidArgumentException(
                'Invalid doctor profile ID.'
            );
        }

        return (int) $id;
    }

    /**
     * Standard success response.
     */
    private function successResponse(
        mixed $data,
        string $message = 'Request completed successfully.',
        int $statusCode = 200
    ): ResponseInterface {
        return $this->response
            ->setStatusCode($statusCode)
            ->setJSON([
                'success' => true,
                'message' => $message,
                'data' => $data,
            ]);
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
     * Handle controller exceptions consistently.
     */
    private function handleException(Throwable $e)
    {
        if ($e instanceof JsonException) {
            return $this->errorResponse(
                $e->getMessage(),
                400
            );
        }

        if ($e instanceof AuthorizationException) {
            return $this->errorResponse(
                $e->getMessage(),
                403
            );
        }

        if ($e instanceof ResourceNotFoundException) {
            return $this->errorResponse(
                $e->getMessage(),
                404
            );
        }

        if ($e instanceof InvalidArgumentException) {
            return $this->errorResponse(
                $e->getMessage(),
                422
            );
        }

        if ($e instanceof DomainException) {
            return $this->errorResponse(
                $e->getMessage(),
                409
            );
        }

        if ($e instanceof RuntimeException) {
            log_message(
                'error',
                'Doctor availability API error: {message}',
                ['message' => $e->getMessage()]
            );

            return $this->errorResponse(
                'Unable to process the availability request.',
                500
            );
        }

        log_message(
            'error',
            'Unexpected doctor availability API error: {message}',
            ['message' => $e->getMessage()]
        );

        return $this->errorResponse(
            'An unexpected server error occurred.',
            500
        );
    }

    /**
     * PUT /api/v1/doctors/availability/settings
     */
    public function updateSettings()
    {
        try {
            return $this->saveSettings(
                (string) $this->authenticatedDoctorProfileId()
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function saveSettings(string $id)
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $data = $this->getJsonObject();

            $this->validateSettingsPayload($data);

            $result = $this->availability()->saveSettings(
                $doctorProfileId,
                $actorUserId,
                $data
            );

            return $this->successResponse(
                $result,
                'Doctor availability settings saved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }
    
    /**
     * GET /api/v1/doctors/availability/settings
     */
    public function getSettings(?string $id = null)
    {
        try {
            $doctorProfileId = $id === null
                ? $this->authenticatedDoctorProfileId()
                : $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $result = $this->availability()->getSettings(
                $doctorProfileId,
                $actorUserId
            );

            return $this->successResponse(
                $result,
                'Doctor availability settings retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

   

    /**
     * PUT /api/v1/doctors/availability/weekly
     */
    public function updateWeekly()
    {
        try {
            return $this->replaceWeeklyAvailability(
                (string) $this->authenticatedDoctorProfileId()
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function replaceWeeklyAvailability(string $id)
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $data = $this->getJsonObject();

            $this->assertAllowedFields($data, ['periods']);

            $periods = $this->validateRecordList(
                $data,
                'periods'
            );

            $result = $this->availability()->replaceWeeklyAvailability(
                $doctorProfileId,
                $actorUserId,
                $periods
            );

            return $this->successResponse(
                $result,
                'Weekly availability replaced successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * GET /api/v1/doctors/availability/weekly
     */
    public function getWeekly()
    {
        try {
            $doctorProfileId = $this->authenticatedDoctorProfileId();
            $actorUserId = $this->authenticatedUserId();
            $result = $this->availability()->getWeeklyAvailability(
                $doctorProfileId,
                $actorUserId
            );

            return $this->successResponse(
                $result,
                'Weekly availability retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function getWeeklyAvailability(string $id)
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $result = $this->availability()->getWeeklyAvailability(
                $doctorProfileId,
                $actorUserId
            );

            return $this->successResponse(
                $result,
                'Weekly availability retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * PUT /api/v1/doctors/availability/exceptions?date=YYYY-MM-DD
     */
    public function updateExceptions()
    {
        try {
            return $this->replaceDateExceptions(
                (string) $this->authenticatedDoctorProfileId(),
                $this->requestedExceptionDate()
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function replaceDateExceptions(
        string $id,
        string $date
    ) {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $this->validateExceptionDate($date);

            $data = $this->getJsonObject();

            $this->assertAllowedFields($data, ['exceptions']);

            $exceptions = $this->validateRecordList(
                $data,
                'exceptions'
            );

            $result = $this->availability()->replaceDateExceptions(
                $doctorProfileId,
                $actorUserId,
                $date,
                $exceptions
            );

            return $this->successResponse(
                $result,
                'Date-specific availability exceptions replaced successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * GET /api/v1/doctors/availability/exceptions?date=YYYY-MM-DD
     */
    public function getExceptions()
    {
        try {
            $doctorProfileId = $this->authenticatedDoctorProfileId();
            $actorUserId = $this->authenticatedUserId();
            $result = $this->availability()->getDateExceptions(
                $doctorProfileId,
                $actorUserId,
                $this->requestedExceptionDate()
            );

            return $this->successResponse(
                $result,
                'Date-specific availability exceptions retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function getDateExceptions(
        string $id,
        string $date
    ) {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $actorUserId = $this->authenticatedUserId();

            $this->validateExceptionDate($date);

            $result = $this->availability()->getDateExceptions(
                $doctorProfileId,
                $actorUserId,
                $date
            );

            return $this->successResponse(
                $result,
                'Date-specific availability exceptions retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    private function getJsonObject(): array
    {
        $body = trim($this->request->getBody());

        if ($body === '') {
            throw new InvalidArgumentException(
                'Request body is required.'
            );
        }

        try {
            $data = json_decode(
                $body,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new JsonException(
                'Request body contains invalid JSON.',
                0,
                $e
            );
        }

        // The API expects a JSON object, not a JSON array or scalar.
        if (
            !str_starts_with($body, '{')
            || !is_array($data)
        ) {
            throw new InvalidArgumentException(
                'Request body must be a JSON object.'
            );
        }

        return $data;
    }


    private function assertAllowedFields(
        array $data,
        array $allowedFields
    ): void {
        $unknownFields = array_diff(
            array_keys($data),
            $allowedFields
        );

        if ($unknownFields !== []) {
            throw new InvalidArgumentException(
                'Unsupported request fields: '
                . implode(', ', $unknownFields)
            );
        }
    }


    private function validateExceptionDate(string $date): void
    {
        $parsedDate = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date
        );

        $errors = \DateTimeImmutable::getLastErrors();

        if (
            $parsedDate === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
            || $parsedDate->format('Y-m-d') !== $date
        ) {
            throw new InvalidArgumentException(
                'Exception date must use the YYYY-MM-DD format.'
            );
        }
    }


    private function validateSettingsPayload(array $data): void
    {
        $allowedFields = [
            'timezone',
            'appointment_duration_minutes',
            'buffer_minutes',
            'is_active',
        ];

        $this->assertAllowedFields($data, $allowedFields);

        if ($data === []) {
            throw new InvalidArgumentException(
                'At least one availability setting must be provided.'
            );
        }

        if (
            array_key_exists('timezone', $data)
            && (
                !is_string($data['timezone'])
                || trim($data['timezone']) === ''
            )
        ) {
            throw new InvalidArgumentException(
                'Timezone must be a non-empty string.'
            );
        }

        foreach (
            ['appointment_duration_minutes', 'buffer_minutes']
            as $field
        ) {
            if (
                array_key_exists($field, $data)
                && !(
                    is_int($data[$field])
                    || (
                        is_string($data[$field])
                        && ctype_digit($data[$field])
                    )
                )
            ) {
                throw new InvalidArgumentException(
                    "{$field} must be an integer."
                );
            }
        }

        if (array_key_exists('is_active', $data)) {
            $value = $data['is_active'];

            if (
                !is_bool($value)
                && !in_array($value, [0, 1], true)
            ) {
                throw new InvalidArgumentException(
                    'is_active must be a boolean or 0/1.'
                );
            }
        }
    }


    private function validateRecordList(
        array $data,
        string $field
    ): array {
        if (
            !array_key_exists($field, $data)
            || !is_array($data[$field])
        ) {
            throw new InvalidArgumentException(
                "{$field} must be an array."
            );
        }

        foreach ($data[$field] as $index => $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException(
                    "{$field}[{$index}] must be an object."
                );
            }

            if (array_is_list($record)) {
                throw new InvalidArgumentException(
                    "{$field}[{$index}] must be a JSON object."
                );
            }
        }

        return $data[$field];
    }

     /**
     * Validate availability slot date.
     */
    private function validateSlotDate(string $date): void
    {
        $parsedDate = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date
        );

        $errors = \DateTimeImmutable::getLastErrors();

        if (
            $parsedDate === false
            || (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            )
            || $parsedDate->format('Y-m-d') !== $date
        ) {
            throw new InvalidArgumentException(
                'Date must use the YYYY-MM-DD format.'
            );
        }
    }


    /**
     * GET /api/v1/doctors/{id}/availability/slots?date=YYYY-MM-DD
     *
     * Retrieve available consultation slots for a doctor.
     */
    public function getAvailableSlots(string $id)
    {
        try {
            $doctorProfileId = $this->validateDoctorProfileId($id);
            $this->assertPublicDoctorProfile($doctorProfileId);

            $date = $this->request->getGet('date');

            if (
                !is_string($date)
                || trim($date) === ''
            ) {
                throw new InvalidArgumentException(
                    'The date query parameter is required.'
                );
            }

            $this->validateSlotDate($date);

            $result = $this->publishedSlots()->publishAndListAvailableSlots(
                $doctorProfileId,
                $date
            );

            return $this->successResponse(
                $result,
                'Available slots retrieved successfully.'
            );
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    private function assertPublicDoctorProfile(int $doctorProfileId): void
    {
        $isPublic = \Config\Database::connect()
            ->table('doctor_profiles dp')
            ->join('users u', 'u.id = dp.user_id', 'inner')
            ->join('user_roles ur', 'ur.user_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.role_id', 'inner')
            ->where('dp.id', $doctorProfileId)
            ->where('dp.verification_status', 'verified')
            ->where('u.status', 'active')
            ->where('u.deleted_at', null)
            ->where('r.slug', 'doctor')
            ->countAllResults() > 0;

        if (!$isPublic) {
            throw new ResourceNotFoundException(
                'Doctor profile not found.'
            );
        }
    }
}