<?php

namespace App\Services;

use App\Models\AuditLogModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

class AuditLogService
{
    private AuditLogModel $auditLogModel;
    private BaseConnection $db;

    public function __construct(
        ?AuditLogModel $auditLogModel = null,
        ?BaseConnection $db = null
    ) {
        $this->db = $db ?? Database::connect();

        $this->auditLogModel =
            $auditLogModel ?? new AuditLogModel($this->db);
    }

    /**
     * Record an audit event.
     */
    public function record(
        ?int $actorUserId,
        string $action,
        string $entityType,
        ?int $entityId = null,
        array $oldValues = [],
        array $newValues = [],
        array $metadata = [],
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): int {
        if (trim($action) === '' || trim($entityType) === '') {
            throw new InvalidArgumentException(
                'Audit action and entity type are required.'
            );
        }

        $ipAddress ??= $metadata['ip_address'] ?? null;
        $userAgent ??= $metadata['user_agent'] ?? null;

        unset($metadata['ip_address'], $metadata['user_agent']);

        $id = $this->auditLogModel->insert([
            'actor_user_id' => $actorUserId,
            'action'        => $action,
            'entity_type'   => $entityType,
            'entity_id'     => $entityId,
            'old_values'    => $this->encode($this->sanitize($oldValues)),
            'new_values'    => $this->encode($this->sanitize($newValues)),
            'metadata'      => $this->encode($this->sanitize($metadata)),
            'ip_address'    => $ipAddress,
            'user_agent'    => $userAgent,
            'created_at'    => date('Y-m-d H:i:s'),
        ], true);

        if (! $id) {
            throw new RuntimeException('Unable to create audit log entry.');
        }

        return (int) $id;
    }

    /**
     * Retrieve paginated audit logs with optional filters.
     */
    public function listLogs(array $filters = []): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $normalizedFilters = $this->validateFilters($filters);

        $countBuilder = $this->db->table('audit_logs');
        $this->applyFilters($countBuilder, $normalizedFilters);

        $total = $countBuilder->countAllResults();

        $builder = $this->db->table('audit_logs');

        $builder->select([
            'id',
            'actor_user_id',
            'action',
            'entity_type',
            'entity_id',
            'old_values',
            'new_values',
            'metadata',
            'ip_address',
            'user_agent',
            'created_at',
        ]);

        $this->applyFilters($builder, $normalizedFilters);

        $items = $builder
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        foreach ($items as &$item) {
            $item['old_values'] = $this->decode($item['old_values']);
            $item['new_values'] = $this->decode($item['new_values']);
            $item['metadata'] = $this->decode($item['metadata']);
        }
        unset($item);

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ];
    }

    private function applyFilters($builder, array $filters): void
    {
        if (isset($filters['action'])) {
            $builder->where('action', $filters['action']);
        }

        if (isset($filters['actor_user_id'])) {
            $builder->where('actor_user_id', $filters['actor_user_id']);
        }

        if (isset($filters['entity_type'])) {
            $builder->where('entity_type', $filters['entity_type']);
        }

        if (isset($filters['entity_id'])) {
            $builder->where('entity_id', $filters['entity_id']);
        }

        if (isset($filters['date_from'])) {
            $builder->where(
                'created_at >=',
                $filters['date_from'] . ' 00:00:00'
            );
        }

        if (isset($filters['date_to'])) {
            $builder->where(
                'created_at <=',
                $filters['date_to'] . ' 23:59:59'
            );
        }
    }

    private function validateFilters(array $filters): array
    {
        $result = [];

        foreach (['action', 'entity_type'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $value = trim((string) $filters[$field]);

                if (mb_strlen($value) > 100) {
                    throw new InvalidArgumentException(
                        "The {$field} filter is too long."
                    );
                }

                $result[$field] = $value;
            }
        }

        foreach (['actor_user_id', 'entity_id'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $value = filter_var(
                    $filters[$field],
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if ($value === false) {
                    throw new InvalidArgumentException(
                        "The {$field} filter must be a positive integer."
                    );
                }

                $result[$field] = $value;
            }
        }

        foreach (['date_from', 'date_to'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $result[$field] = $this->validateDate(
                    (string) $filters[$field],
                    $field
                );
            }
        }

        if (
            isset($result['date_from'], $result['date_to'])
            && $result['date_from'] > $result['date_to']
        ) {
            throw new InvalidArgumentException(
                'date_from cannot be later than date_to.'
            );
        }

        return $result;
    }

    private function validateDate(string $date, string $field): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || ($errors !== false && (
                $errors['warning_count'] > 0
                || $errors['error_count'] > 0
            ))
            || $parsed->format('Y-m-d') !== $date
        ) {
            throw new InvalidArgumentException(
                "{$field} must use YYYY-MM-DD format."
            );
        }

        return $date;
    }

    private function encode(array $data): ?string
    {
        if ($data === []) {
            return null;
        }

        return json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }

    private function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Remove common credential fields before persisting audit data.
     */
    private function sanitize(array $data): array
    {
        $sensitiveKeys = [
            'password',
            'password_hash',
            'token',
            'access_token',
            'refresh_token',
            'secret',
            'api_key',
            'authorization',
        ];

        $clean = [];

        foreach ($data as $key => $value) {
            if (
                is_string($key)
                && in_array(strtolower($key), $sensitiveKeys, true)
            ) {
                continue;
            }

            $clean[$key] = is_array($value)
                ? $this->sanitize($value)
                : $value;
        }

        return $clean;
    }
}