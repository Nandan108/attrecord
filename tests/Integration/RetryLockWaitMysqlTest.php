<?php

declare(strict_types=1);

namespace Nandan108\Attrecord\Tests\Integration;

use Nandan108\Attrecord\Session\PdoDbSession;
use Nandan108\Attrecord\Session\RetryingDbSession;
use Nandan108\Attrecord\Tests\Fixtures\UserRecord;
use Nandan108\Attrecord\Tests\Support\IntegrationTestCase;

/**
 * A row another connection never lets go of: the one conflict where every attempt is slow.
 *
 * @group mysql
 */
final class RetryLockWaitMysqlTest extends IntegrationTestCase
{
    #[\Override]
    protected static function recordClasses(): array
    {
        return [UserRecord::class];
    }

    public function testARowThatStaysLockedStopsBeingRetriedAtTheTimeLimit(): void
    {
        static::$pdo->exec("INSERT INTO attrecord_users (id, name) VALUES (1, 'held')");
        $holder = self::secondConnection();
        $holder->beginTransaction();
        $holder->exec("UPDATE attrecord_users SET name = 'holder' WHERE id = 1");

        static::$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $attempts = 0;
        $session = new RetryingDbSession(new PdoDbSession(static::$pdo), maxAttempts: 10, baseDelayUs: 1_000, maxLockWaitSeconds: 2.5);
        $startedAt = hrtime(true);

        try {
            $session->transactional(static function () use ($session, &$attempts): void {
                ++$attempts;
                $session->exec("UPDATE attrecord_users SET name = 'waiter' WHERE id = 1");
            });
            self::fail('the row never came free');
        } catch (\PDOException $e) {
            self::assertSame(1205, $e->errorInfo[1] ?? null, 'the server\'s own error, unwrapped');
        } finally {
            $holder->rollBack();
            static::$pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }

        // The server checks its timeout about once a second, so the count is a range: more than one
        // attempt shows a short wait is still retried, fewer than ten that the limit ended it.
        self::assertGreaterThan(1, $attempts);
        self::assertLessThan(10, $attempts);
        self::assertGreaterThanOrEqual(2.5, (float) (hrtime(true) - $startedAt) / 1e9);
    }

    private static function secondConnection(): \PDO
    {
        $env = static fn (string $k, string $d): string => (($v = getenv($k)) !== false && '' !== $v) ? $v : $d;

        return new \PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env('DB_HOST', '127.0.0.1'), $env('DB_PORT', '3306'), $env('DB_NAME', 'attrecord_test')),
            $env('DB_USER', 'root'),
            $env('DB_PASS', 'root'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
