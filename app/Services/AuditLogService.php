<?php

namespace App\Services;

use App\Models\AuditLogModel;
use CodeIgniter\HTTP\RequestInterface;
use Config\Database;
use InvalidArgumentException;

class AuditLogService
{
    private AuditLogModel $auditLogModel;
    private $db;

    public function __construct(
        ?AuditLogModel $auditLogModel = null,
        $db = null
    ) {
        $this->auditLogModel = $auditLogModel ?? new AuditLogModel();
        $this->db = $db ?? Database::connect();
    }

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
            'old_values'    => $this->encode($oldValues),
            'new_values'    => $this->encode($newValues),
            'metadata'      => $this->encode($metadata),
            'ip_address'    => $ipAddress,
            'user_agent'    => $userAgent,
            'created_at'    => date('Y-m-d H:i:s'),
        ], true);

        if (! $id) {
            throw new \RuntimeException('Unable to create audit log entry.');
        }

        return (int) $id;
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
}