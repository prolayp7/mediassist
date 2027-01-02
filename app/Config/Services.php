<?php

namespace Config;

use App\Services\DelegatedInternalTokenService;
use App\Services\KnowledgeIndexingExecutionClient;
use App\Services\Agent\AgentProviderFactory;
use CodeIgniter\Config\BaseService;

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
