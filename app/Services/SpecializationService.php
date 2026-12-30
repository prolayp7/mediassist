<?php

namespace App\Services;

use App\Models\SpecializationModel;
use InvalidArgumentException;
use RuntimeException;

class SpecializationService
{
    private SpecializationModel $specializationModel;

    private AuditLogService $auditLogService;

    public function __construct(
        ?SpecializationModel $specializationModel = null,
        ?AuditLogService $auditLogService = null
    ) {
        $this->specializationModel = $specializationModel
            ?? new SpecializationModel();

        $this->auditLogService = $auditLogService
            ?? new AuditLogService();
    }

    /**
     * Create specialization.
     */
    public function create(
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException(
                'A valid specialization name is required.'
            );
        }

        $slug = trim((string) ($data['slug'] ?? ''));

        if ($slug === '') {
            $slug = url_title($name, '-', true);
        }

        if (mb_strlen($slug) > 180) {
            throw new InvalidArgumentException(
                'Specialization slug cannot exceed 180 characters.'
            );
        }

        if ($this->specializationModel->findBySlug($slug) !== null) {
            throw new RuntimeException(
                'This specialization already exists.'
            );
        }

        $existingName = $this->specializationModel
            ->where('name', $name)
            ->first();

        if ($existingName !== null) {
            throw new RuntimeException(
                'This specialization name already exists.'
            );
        }

        $status = $data['status'] ?? 'active';

        if (! in_array($status, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException(
                'Invalid specialization status.'
            );
        }

        $description = isset($data['description'])
            ? trim((string) $data['description'])
            : null;

        $id = $this->specializationModel->insert([
            'name'        => $name,
            'slug'        => $slug,
            'description' => $description !== '' ? $description : null,
            'status'      => $status,
        ], true);

        if ($id === false) {
            throw new RuntimeException(
                'Unable to create specialization.'
            );
        }

        $this->auditLogService->record(
            $actorUserId,
            'specialization.created',
            'specialization',
            (int) $id,
            [],
            [
                'name'   => $name,
                'slug'   => $slug,
                'status' => $status,
            ],
            [],
            $context['ip_address'] ?? null,
            $context['user_agent'] ?? null
        );

        return $this->specializationModel->find((int) $id);
    }

    /**
     * Update specialization.
     */
    public function update(
        int $id,
        array $data,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        $specialization = $this->specializationModel->find($id);

        if ($specialization === null) {
            throw new RuntimeException(
                'Specialization not found.'
            );
        }

        $allowedFields = [
            'name',
            'slug',
            'description',
        ];

        $updates = [];

        foreach ($allowedFields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];

            if ($field === 'name' || $field === 'slug') {
                $value = trim((string) $value);

                if ($value === '') {
                    throw new InvalidArgumentException(
                        "The {$field} field cannot be empty."
                    );
                }
            }

            $updates[$field] = $value;
        }

        if (isset($updates['name']) && mb_strlen($updates['name']) > 150) {
            throw new InvalidArgumentException(
                'Specialization name is too long.'
            );
        }

        if (isset($updates['slug']) && mb_strlen($updates['slug']) > 180) {
            throw new InvalidArgumentException(
                'Specialization slug is too long.'
            );
        }

        if (isset($updates['slug'])) {
            $existing = $this->specializationModel
                ->where('slug', $updates['slug'])
                ->where('id !=', $id)
                ->first();

            if ($existing !== null) {
                throw new RuntimeException(
                    'Specialization slug already exists.'
                );
            }
        }

        if (isset($updates['name'])) {
            $existing = $this->specializationModel
                ->where('name', $updates['name'])
                ->where('id !=', $id)
                ->first();

            if ($existing !== null) {
                throw new RuntimeException(
                    'Specialization name already exists.'
                );
            }
        }

        if ($updates === []) {
            throw new InvalidArgumentException(
                'No valid fields provided for update.'
            );
        }

        if (! $this->specializationModel->update($id, $updates)) {
            throw new RuntimeException(
                'Unable to update specialization.'
            );
        }

        $this->auditLogService->record(
            $actorUserId,
            'specialization.updated',
            'specialization',
            $id,
            $specialization,
            $updates,
            [],
            $context['ip_address'] ?? null,
            $context['user_agent'] ?? null
        );

        return $this->specializationModel->find($id);
    }

    /**
     * Change specialization status.
     */
    public function changeStatus(
        int $id,
        string $status,
        ?int $actorUserId = null,
        array $context = []
    ): array {
        if (! in_array($status, ['active', 'inactive'], true)) {
            throw new InvalidArgumentException(
                'Invalid specialization status.'
            );
        }

        $specialization = $this->specializationModel->find($id);

        if ($specialization === null) {
            throw new RuntimeException(
                'Specialization not found.'
            );
        }

        if ($specialization['status'] === $status) {
            return $specialization;
        }

        if (! $this->specializationModel->update($id, [
            'status' => $status,
        ])) {
            throw new RuntimeException(
                'Unable to update specialization status.'
            );
        }

        $this->auditLogService->record(
            $actorUserId,
            'specialization.status_changed',
            'specialization',
            $id,
            ['status' => $specialization['status']],
            ['status' => $status],
            [],
            $context['ip_address'] ?? null,
            $context['user_agent'] ?? null
        );

        return $this->specializationModel->find($id);
    }

    /**
     * Get specialization listing.
     */
    public function getAll(?string $status = null): array
    {
        if (
            $status !== null
            && ! in_array($status, ['active', 'inactive'], true)
        ) {
            throw new InvalidArgumentException(
                'Invalid specialization status filter.'
            );
        }

        return $this->specializationModel
            ->getSpecializations($status);
    }

    /**
     * Get specialization details.
     */
    public function getById(int $id): ?array
    {
        return $this->specializationModel->find($id);
    }
}