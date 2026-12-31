<?php

namespace Tests\App\Services;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

class ConsultationSlotClaimConcurrencyTest extends CIUnitTestCase
{
    public function testOnlyOneConcurrentClaimCanMoveAnAvailableSlot(): void
    {
        if (
            getenv('MEDIASSIST_RUN_MYSQL_CONCURRENCY_TEST') !== '1'
            || !function_exists('pcntl_fork')
        ) {
            $this->markTestSkipped(
                'Set MEDIASSIST_RUN_MYSQL_CONCURRENCY_TEST=1 and enable pcntl to run the MySQL concurrency check.'
            );
        }

        $db = Database::connect('tests', false);
        if ($db->getPlatform() !== 'MySQLi') {
            $this->markTestSkipped(
                'The slot concurrency check requires MySQL/InnoDB.'
            );
        }
        $databaseName = $db->getDatabase();
        if (
            !str_contains(strtolower($databaseName), 'test')
            && !str_contains(strtolower($databaseName), 'testing')
        ) {
            $this->markTestSkipped(
                'The CI test database name must include "test" or "testing".'
            );
        }

        $table = 'test_slot_claim_' . bin2hex(random_bytes(6));
        $token = bin2hex(random_bytes(8));
        $startedFile = sys_get_temp_dir() . '/slot-claim-' . $token . '.started';
        $resultFile = sys_get_temp_dir() . '/slot-claim-' . $token . '.result';
        $childPid = null;
        $transactionOpen = false;

        try {
            $db->query(
                "CREATE TABLE `{$table}` (
                    id INT UNSIGNED NOT NULL PRIMARY KEY,
                    status VARCHAR(20) NOT NULL
                ) ENGINE=InnoDB"
            );
            $db->query(
                "INSERT INTO `{$table}` (id, status) VALUES (1, 'available')"
            );
            $db->transBegin();
            $transactionOpen = true;
            $db->query(
                "SELECT id FROM `{$table}` WHERE id = 1 FOR UPDATE"
            )->getRowArray();

            $childPid = pcntl_fork();
            if ($childPid === -1) {
                $this->fail('Could not start the concurrent slot claimant.');
            }

            if ($childPid === 0) {
                try {
                    file_put_contents($startedFile, 'started', LOCK_EX);
                    $otherConnection = Database::connect('tests', false);
                    $otherConnection->query(
                        "UPDATE `{$table}`
                        SET status = 'held'
                        WHERE id = 1 AND status = 'available'"
                    );
                    file_put_contents(
                        $resultFile,
                        (string) $otherConnection->affectedRows(),
                        LOCK_EX
                    );
                    exit(0);
                } catch (\Throwable $e) {
                    file_put_contents(
                        $resultFile,
                        'error:' . $e->getMessage(),
                        LOCK_EX
                    );
                    exit(1);
                }
            }

            $deadline = microtime(true) + 5;
            while (!is_file($startedFile) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertFileExists($startedFile);

            usleep(200_000);
            $db->query(
                "UPDATE `{$table}`
                SET status = 'held'
                WHERE id = 1 AND status = 'available'"
            );
            $this->assertSame(1, $db->affectedRows());
            $this->assertTrue($db->transCommit());
            $transactionOpen = false;

            pcntl_waitpid($childPid, $childStatus);
            $childPid = null;

            $this->assertSame(0, pcntl_wexitstatus($childStatus));
            $this->assertSame('0', file_get_contents($resultFile));
            $this->assertSame(
                'held',
                $db->query(
                    "SELECT status FROM `{$table}` WHERE id = 1"
                )->getRowArray()['status']
            );
        } finally {
            if ($transactionOpen) {
                $db->transRollback();
            }
            if ($childPid !== null) {
                pcntl_waitpid($childPid, $childStatus);
            }
            $db->query("DROP TABLE IF EXISTS `{$table}`");
            if (is_file($startedFile)) {
                unlink($startedFile);
            }
            if (is_file($resultFile)) {
                unlink($resultFile);
            }
        }
    }
}
