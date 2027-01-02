<?php

namespace Config;

use App\Services\DelegatedInternalTokenService;
use App\Services\KnowledgeIndexingExecutionClient;
use App\Services\Agent\AgentOrchestrator;
use App\Services\Agent\AgentSecurityLogger;
use App\Services\Agent\AgentToolExecutor;
use App\Services\Agent\AgentToolRegistry;
use App\Services\Agent\EmergencyHandler;
use App\Services\Agent\OutputGuardrails;
use App\Services\Agent\Tools\GetConsultationStatusTool;
use App\Services\Agent\Tools\GetMyConsultationsTool;
use App\Services\Agent\Tools\ListAvailableSlotsTool;
use App\Services\AppointmentService;
use App\Services\AuditLogService;
use App\Services\AuthorizationService;
use App\Services\AvailabilitySlotService;
use App\Models\DoctorProfileModel;
use App\Services\Agent\AgentProviderFactory;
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

        $appointmentService = new AppointmentService();

        return new AgentToolRegistry([
            new ListAvailableSlotsTool(
                new AvailabilitySlotService(),
                new DoctorProfileModel()
            ),
            new GetMyConsultationsTool($appointmentService),
            new GetConsultationStatusTool($appointmentService),
        ]);
    }

    public static function agentToolExecutor(
        bool $getShared = true
    ): AgentToolExecutor {
        if ($getShared) {
            return static::getSharedInstance('agentToolExecutor');
        }

        return new AgentToolExecutor(
            static::agentToolRegistry(),
            new AuthorizationService(),
            new AuditLogService(),
            new AgentSecurityLogger(),
            config: new AgentOrchestrationConfig()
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
        $toolExecutor = new AgentToolExecutor(
            static::agentToolRegistry(),
            new AuthorizationService(),
            new AuditLogService(),
            $logger,
            config: $config
        );

        return new AgentOrchestrator(
            static::agentProviderFactory()->create(),
            static::agentToolRegistry(),
            $toolExecutor,
            new AuthorizationService(),
            $config,
            new EmergencyHandler(null, $logger),
            new OutputGuardrails(null, $logger),
            $logger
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
