<?php

namespace Config;

use App\Services\DelegatedInternalTokenService;
use App\Services\KnowledgeIndexingExecutionClient;
use App\Services\Agent\AgentOrchestrator;
use App\Services\Agent\AgentDatabaseDeadlineScope;
use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\AgentToolExecutor;
use App\Services\Agent\AgentToolRegistry;
use App\Services\Agent\EmergencyHandler;
use App\Services\Agent\OutputGuardrails;
use App\Services\Agent\Tools\GetConsultationStatusTool;
use App\Services\Agent\Tools\GetMyConsultationsTool;
use App\Services\Agent\Tools\ListAvailableSlotsTool;
use App\Services\Agent\Tools\CreateBookingRequestTool;
use App\Services\Agent\Tools\CancelConsultationRequestTool;
use App\Services\Agent\AgentPendingActionService;
use App\Services\AppointmentService;
use App\Services\AuditLogService;
use App\Services\AuthorizationService;
use App\Services\AvailabilitySlotService;
use App\Models\DoctorProfileModel;
use App\Services\Agent\AgentProviderFactory;
use App\Database\AgentMySQLi\Connection as AgentMySQLiConnection;
use CodeIgniter\Config\BaseService;
use Config\AgentOrchestration as AgentOrchestrationConfig;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    public static function agentDatabaseConnection(
        bool $getShared = true
    ): AgentMySQLiConnection {
        if ($getShared) {
            return static::getSharedInstance('agentDatabaseConnection');
        }

        $databaseConfig = config(Database::class);
        $group = $databaseConfig->defaultGroup;
        $parameters = $databaseConfig->{$group};
        if (
            ! is_array($parameters)
            || ($parameters['DBDriver'] ?? null) !== 'MySQLi'
        ) {
            throw new \LogicException(
                'Agent tools require the configured MySQLi database driver.'
            );
        }

        $parameters['DBDriver'] = 'App\\Database\\AgentMySQLi';
        $parameters['pConnect'] = false;
        $connection = \Config\Database::connect($parameters, false);
        if (! $connection instanceof AgentMySQLiConnection) {
            throw new \LogicException(
                'Agent tools require a deadline-aware database connection.'
            );
        }

        return $connection;
    }

    public static function agentProviderFactory(
        bool $getShared = true
    ): AgentProviderFactory {
        if ($getShared) {
            return static::getSharedInstance('agentProviderFactory');
        }

        return new AgentProviderFactory();
    }

    public static function agentToolRegistry(
        bool $getShared = true
    ): AgentToolRegistry {
        if ($getShared) {
            return static::getSharedInstance('agentToolRegistry');
        }

        $config = new AgentOrchestrationConfig();
        if (! $config->toolExecutionEnabled) {
            return new AgentToolRegistry([]);
        }

        $db = static::agentDatabaseConnection();
        $authorizationService = new AuthorizationService(db: $db);
        $appointmentService = new AppointmentService(
            db: $db,
            authorizationService: $authorizationService
        );

        return new AgentToolRegistry([
            new ListAvailableSlotsTool(
                new AvailabilitySlotService($db),
                new DoctorProfileModel($db)
            ),
            new GetMyConsultationsTool($appointmentService),
            new GetConsultationStatusTool($appointmentService),
            new CreateBookingRequestTool(
                new AgentPendingActionService(
                    $db,
                    appointmentService: $appointmentService
                )
            ),
            new CancelConsultationRequestTool(
                new AgentPendingActionService(
                    $db,
                    appointmentService: $appointmentService
                )
            ),
        ]);
    }

    public static function agentToolExecutor(
        bool $getShared = true
    ): AgentToolExecutor {
        if ($getShared) {
            return static::getSharedInstance('agentToolExecutor');
        }

        $db = static::agentDatabaseConnection();
        $logger = new AgentSecurityLogger();

        return new AgentToolExecutor(
            static::agentToolRegistry(),
            new AuthorizationService(db: $db),
            new AuditLogService(db: $db),
            $logger,
            config: new AgentOrchestrationConfig(),
            databaseDeadlineScope: new AgentDatabaseDeadlineScope($db)
        );
    }

    public static function agentOrchestrator(
        bool $getShared = true
    ): AgentOrchestrator {
        if ($getShared) {
            return static::getSharedInstance('agentOrchestrator');
        }

        $logger = new AgentSecurityLogger();
        $config = new AgentOrchestrationConfig();
        $db = static::agentDatabaseConnection();
        $authorizationService = new AuthorizationService(db: $db);
        $registry = static::agentToolRegistry();
        $deadlineScope = new AgentDatabaseDeadlineScope($db);
        $toolExecutor = new AgentToolExecutor(
            $registry,
            $authorizationService,
            new AuditLogService(db: $db),
            $logger,
            config: $config,
            databaseDeadlineScope: $deadlineScope
        );

        return new AgentOrchestrator(
            static::agentProviderFactory()->create(),
            $registry,
            $toolExecutor,
            $authorizationService,
            $config,
            new EmergencyHandler(null, $logger),
            new OutputGuardrails(null, $logger),
            $logger,
            databaseDeadlineScope: $deadlineScope
        );
    }

    public static function knowledgeIndexingExecutionClient(
        bool $getShared = true
    ): KnowledgeIndexingExecutionClient {
        if ($getShared) {
            return static::getSharedInstance(
                'knowledgeIndexingExecutionClient'
            );
        }

        return new KnowledgeIndexingExecutionClient();
    }

    public static function delegatedInternalToken(
        bool $getShared = true
    ): DelegatedInternalTokenService {
        if ($getShared) {
            return static::getSharedInstance(
                'delegatedInternalToken'
            );
        }

        return new DelegatedInternalTokenService();
    }

    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */
}
