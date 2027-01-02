<?php

require dirname(__DIR__, 2) . '/system/Test/bootstrap.php';

use App\Models\AgentActionOperationModel;
use App\Models\AgentPendingActionModel;
use App\Services\Agent\AgentConversationService;
use App\Services\Agent\AgentPendingActionService;
use App\Services\AppointmentService;
use App\Services\AuditLogService;
use App\Services\AuthorizationService;
use App\Services\ConsultationCancellationService;
use App\Services\SlotHoldService;
use CodeIgniter\Cache\Handlers\FileHandler;
use Config\Cache;
use Config\Database;

$input = json_decode(
    stream_get_contents(STDIN),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$basePath = (string) ($input['base_path'] ?? '');
$worker = (int) ($input['worker'] ?? -1);
$resultPath = $basePath . '.result.' . $worker;

try {
    $db = Database::connect('tests', false);
    $identity = $db->query(
        'SELECT DATABASE() AS db_name, CONNECTION_ID() AS connection_id'
    )->getRowArray();
    if (($identity['db_name'] ?? null) !== 'mediassist_test') {
        throw new RuntimeException('worker_database_mismatch');
    }

    $db->query('SET SESSION innodb_lock_wait_timeout = 10');
    file_put_contents(
        $basePath . '.ready.' . $worker,
        json_encode(
            ['connection_id' => (int) $identity['connection_id']],
            JSON_THROW_ON_ERROR
        )
    );

    $authorization = new AuthorizationService(null, null, $db);
    $audit = new AuditLogService(null, $db);
    $appointment = new AppointmentService(
        $db,
        authorizationService: $authorization,
        auditLogService: $audit
    );
    $service = new AgentPendingActionService(
        db: $db,
        actionModel: new AgentPendingActionModel($db),
        operationModel: new AgentActionOperationModel($db),
        conversationService: new AgentConversationService(
            new FileHandler(config(Cache::class))
        ),
        authorizationService: $authorization,
        auditLogService: $audit,
        slotHoldService: new SlotHoldService(
            $db,
            authorizationService: $authorization,
            auditLogService: $audit
        ),
        cancellationService: new ConsultationCancellationService(
            $db,
            $appointment
        ),
        appointmentService: $appointment
    );

    $method = new ReflectionMethod(
        AgentPendingActionService::class,
        (string) ($input['method'] ?? '')
    );
    $value = $method->invokeArgs($service, $input['arguments'] ?? []);
    $result = ['ok' => true];
    if ($value === null || is_string($value)) {
        $result['value'] = $value;
    } elseif (is_array($value)) {
        $result['returned_array'] = true;
        $result['status'] = $value['status'] ?? null;
        $result['execution_status'] = $value['execution']['status'] ?? null;
    } else {
        $result['value'] = get_debug_type($value);
    }
} catch (Throwable $exception) {
    $result = [
        'ok' => false,
        'error' => get_class($exception),
        'category' => method_exists($exception, 'category')
            ? $exception->category()
            : null,
    ];
    if (isset($db, $input['arguments'][0]) && is_int($input['arguments'][0])) {
        $userId = $input['arguments'][0];
        $actionId = is_int($input['arguments'][1] ?? null)
            ? $input['arguments'][1]
            : (int) ($input['arguments'][1]['id'] ?? 0);
        $action = $db->table('agent_pending_actions')
            ->where('id', $actionId)
            ->get()
            ->getRowArray();
        $authorization = new AuthorizationService(null, null, $db);
        $result['diagnostics'] = [
            'patient_role' => $authorization->hasRole($userId, 'patient'),
            'create_permission' => $authorization->hasPermission(
                $userId,
                'appointments.create'
            ),
            'conversation_owned' => is_array($action)
                && (new AgentConversationService())->owns(
                    (string) $action['conversation_id'],
                    $userId
                ),
        ];
    }
}

file_put_contents(
    $resultPath,
    json_encode($result, JSON_THROW_ON_ERROR)
);
