<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\Exception\TimeoutException;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Mysql\QueryResult;
use EasySwoole\FastDb\Tests\Model\User;
use EasySwoole\Mysqli\Client;
use EasySwoole\Mysqli\Config;
use EasySwoole\Mysqli\Exception\Exception as DriverException;
use EasySwoole\Mysqli\Exception\TimeoutException as DriverTimeoutException;
use EasySwoole\Mysqli\Exception\TransactionLostException;
use EasySwoole\Mysqli\Protocol\Connection as ProtocolConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;
use Throwable;

final class TransactionScopeObserverTest extends TestCase
{
    public function testCommitObserverFailureDoesNotSendRollbackAfterACompletedCommit(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer): void {
            $failure = new RuntimeException('commit logger');
            $db->setOnQuery(static function ($result) use ($failure): void {
                if (str_starts_with($result->getRawSql() ?? '', 'COMMIT')) { throw $failure; }
            });
            $this->reply($peer, 1); $this->reply($peer, 2);
            try { $db->transaction(static fn () => 'done'); $this->fail('Expected observer error'); }
            catch (RuntimeException $error) { $this->assertSame($failure, $error); }
            $this->assertFalse($connection->isInTransaction());
            $this->assertCommands($peer, ['START TRANSACTION', 'COMMIT']);
        });
    }

    public function testCommitObserverMayStartAnotherTransactionWithoutCleanupRollingItBack(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer): void {
            $failure = new RuntimeException('observer after new begin'); $once = false;
            $db->setOnQuery(static function ($result) use ($db, $connection, $failure, &$once): void {
                if (!$once && str_starts_with($result->getRawSql() ?? '', 'COMMIT')) {
                    $once = true;
                    $db->begin($connection);
                    throw $failure;
                }
            });
            $this->reply($peer, 1); $this->reply($peer, 2); $this->reply($peer, 1);
            try { $db->transaction(static fn () => 'done'); $this->fail('Expected observer error'); }
            catch (RuntimeException $error) { $this->assertSame($failure, $error); }
            $this->assertTrue($connection->isInTransaction());
            $this->assertCommands($peer, ['START TRANSACTION', 'COMMIT', 'START TRANSACTION']);
        });
    }

    public function testRollbackObserverFailureKeepsTheOriginalBusinessException(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer): void {
            $failure = new RuntimeException('business failure');
            $db->setOnQuery(static function ($result): void {
                if (str_starts_with($result->getRawSql() ?? '', 'ROLLBACK')) { throw new RuntimeException('rollback logger'); }
            });
            $this->reply($peer, 1); $this->reply($peer, 2);
            try { $db->transaction(static function () use ($failure): void { throw $failure; }); $this->fail('Expected business error'); }
            catch (RuntimeException $error) { $this->assertSame($failure, $error); }
            $this->assertFalse($connection->isInTransaction());
            $this->assertCommands($peer, ['START TRANSACTION', 'ROLLBACK']);
        });
    }

    public function testBeginObserverFailureRollsBackTheStartedConnectionAndSkipsTheCallback(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer): void {
            $failure = new RuntimeException('begin logger'); $entered = false;
            $db->setOnQuery(static function ($result) use ($failure): void {
                if (str_starts_with($result->getRawSql() ?? '', 'START TRANSACTION')) { throw $failure; }
            });
            $this->reply($peer, 1); $this->reply($peer, 2);
            try { $db->transaction(static function () use (&$entered): void { $entered = true; }); $this->fail('Expected begin error'); }
            catch (RuntimeException $error) { $this->assertSame($failure, $error); }
            $this->assertFalse($entered);
            $this->assertFalse($connection->isInTransaction());
            $this->assertCommands($peer, ['START TRANSACTION', 'ROLLBACK']);
        });
    }

    public function testCommitTimeoutDoesNotRetryOrSendRollbackOnAnotherSession(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer, ProtocolConnection $protocol): void {
            $db->configureQueryStack(true);
            $this->reply($peer, 1);
            try { $db->transaction(static function (): void {}, timeout: 0.01); $this->fail('Expected commit timeout'); }
            catch (TimeoutException $error) {
                $this->assertSame($error, $db->getQueryStack(-1)->exception);
                $this->assertSame('COMMIT AND NO CHAIN NO RELEASE', $error->getLastPrepareQuery());
                $this->assertInstanceOf(DriverTimeoutException::class, $error->getPrevious());
            }
            $this->assertFalse($protocol->isConnected());
            $this->assertFalse($connection->isInTransaction());
            $this->assertTrue($protocol->isTransactionLost());
            $this->assertCommands($peer, ['START TRANSACTION', 'COMMIT']);
        });
    }

    public function testSqlTimeoutPreservesItsSqlContextWithoutSendingRollback(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer, ProtocolConnection $protocol): void {
            $db->configureQueryStack(true);
            $failure = null;
            $db->setOnQuery(static function (QueryResult $result) use (&$failure): void {
                if ($result->getException() !== null) { $failure = $result; }
            });
            $this->reply($peer, 1);
            try {
                $db->transaction(static fn () => $db->rawQuery('SELECT 41 AS first_statement', 0.005));
                $this->fail('Expected SQL timeout');
            } catch (TimeoutException $error) {
                $this->assertSame($error, $failure->getException());
                $this->assertSame($error, $db->getQueryStack(-1)->exception);
                $this->assertSame('SELECT 41 AS first_statement', $error->getLastPrepareQuery());
                $this->assertSame($error->getLastPrepareQuery(), $failure->getLastPrepareQuery());
                $this->assertSame([], $failure->getLastBindParams());
                $this->assertInstanceOf(DriverTimeoutException::class, $error->getPrevious());
            }
            $this->assertTrue($protocol->isTransactionLost());
            $this->assertFalse($connection->isInTransaction());
            $this->assertSame($connection, $db->currentConnection());
            $this->assertCommands($peer, ['START TRANSACTION', 'SELECT 41']);
        });
    }

    public function testSqlFailureRemainsPrimaryWhenAutomaticRollbackAlsoTimesOut(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer, ProtocolConnection $protocol): void {
            $db->configureQueryStack(true);
            $failures = [];
            $db->setOnQuery(static function (QueryResult $result) use (&$failures): void {
                if ($result->getException() !== null) { $failures[] = $result; }
            });
            $this->reply($peer, 1);
            // 1205 通常只撤销当前语句，事务仍活动；随后回滚的收包超时才使会话失效。
            $this->replyError($peer, 1205, 'Lock wait timeout exceeded');
            $sql = 'UPDATE accounts SET balance = balance - 1 WHERE id = 7';
            try {
                $db->transaction(static fn () => $db->rawQuery($sql), timeout: 0.005);
                $this->fail('Expected original SQL error');
            } catch (DriverException $error) {
                $this->assertSame(1205, $error->getCode());
                $this->assertSame($error, $failures[0]->getException());
            }
            $this->assertCount(2, $failures);
            $this->assertSame($sql, $failures[0]->getLastPrepareQuery());
            $cleanup = $failures[1]->getException();
            $this->assertInstanceOf(TimeoutException::class, $cleanup);
            $this->assertSame('ROLLBACK AND NO CHAIN NO RELEASE', $failures[1]->getLastPrepareQuery());
            $this->assertSame($cleanup, $db->getQueryStack(-1)->exception);
            $this->assertTrue($protocol->isTransactionLost());
            try { $db->rollback(); $this->fail('Expected lost transaction'); }
            catch (TransactionLostException $error) {
                $this->assertSame(DriverTimeoutException::class, $error->getCauseClass());
                $this->assertSame($cleanup->getCode(), $error->getCauseCode());
                $this->assertSame($cleanup->getMessage(), $error->getCauseMessage());
            }
            $this->assertCommands($peer, ['START TRANSACTION', $sql, 'ROLLBACK']);
        });
    }

    public static function manualRollbackFailures(): iterable
    {
        foreach (['lost session', 'active session'] as $state) {
            yield "$state/unprotected" => [$state === 'lost session', false];
            yield "$state/protected" => [$state === 'lost session', true];
        }
    }

    #[DataProvider('manualRollbackFailures')]
    public function testManualRollbackCanMaskTheFirstErrorUnlessTheCallerProtectsIt(bool $alreadyLost, bool $protect): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer, ProtocolConnection $protocol) use ($alreadyLost, $protect): void {
            $failures = [];
            $db->setOnQuery(static function (QueryResult $result) use (&$failures): void {
                if ($result->getException() !== null) { $failures[] = $result; }
            });
            $this->reply($peer, 1);
            if (!$alreadyLost) { $this->replyError($peer, 1205, 'Lock wait timeout exceeded'); }
            $sql = $alreadyLost ? 'SELECT 42 AS original_statement' : 'UPDATE accounts SET balance = balance - 1 WHERE id = 7';
            $first = $cleanup = $outside = null;
            $recordedBeforeCleanup = false;
            $db->begin();
            try {
                try { $db->rawQuery($sql, 0.005); }
                catch (Throwable $original) {
                    $first = $original;
                    if ($protect) {
                        // 与 README 相同：先记录，活动事务才回滚，单独捕获清理失败。
                        $recordedBeforeCleanup = true;
                        try {
                            if ($db->isInTransaction()) { $db->rollback(timeout: 0.005); }
                        } catch (Throwable $error) { $cleanup = $error; }
                    } else {
                        $db->rollback(timeout: 0.005);
                        $recordedBeforeCleanup = true;
                    }
                    throw $original;
                }
            } catch (Throwable $error) { $outside = $error; }

            $this->assertInstanceOf($alreadyLost ? TimeoutException::class : DriverException::class, $first);
            $this->assertSame($first, $failures[0]->getException());
            $this->assertSame($sql, $failures[0]->getLastPrepareQuery());
            $this->assertSame($protect, $recordedBeforeCleanup);
            if ($protect) {
                $this->assertSame($first, $outside);
                if ($alreadyLost) { $this->assertNull($cleanup); }
                else { $this->assertInstanceOf(TimeoutException::class, $cleanup); }
            } else {
                $this->assertNotSame($first, $outside);
                $this->assertInstanceOf($alreadyLost ? TransactionLostException::class : TimeoutException::class, $outside);
                $this->assertNotSame($first, $outside->getPrevious());
                if ($alreadyLost) { $this->assertNull($outside->getPrevious()); }
                else { $this->assertInstanceOf(DriverTimeoutException::class, $outside->getPrevious()); }
            }
            $this->assertTrue($protocol->isTransactionLost());
            $this->assertSame($connection, $db->currentConnection());
            $this->assertCommands($peer, $alreadyLost ? ['START TRANSACTION', $sql] : ['START TRANSACTION', $sql, 'ROLLBACK']);
        });
    }

    public function testFinallyEntityWriteChangesTheOutermostExceptionAndRetainsTheUnwindingError(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer): void {
            $singleton = new ReflectionProperty(FastDb::class, 'instance');
            $previous = $singleton->getValue();
            $singleton->setValue(null, $db);
            $failures = [];
            $db->setOnQuery(static function (QueryResult $result) use (&$failures): void {
                if ($result->getException() !== null) { $failures[] = $result; }
            });
            try {
                $entity = new User(['id' => 1, 'name' => 'before']);
                $entity->name = 'after';
                $this->reply($peer, 1);
                $db->begin();
                $original = null;
                try {
                    try { $db->rawQuery('SELECT 43 AS first_statement', 0.005); }
                    catch (Throwable $error) { $original = $error; throw $error; }
                    finally { $entity->update(); }
                } catch (TransactionLostException $error) {
                    $this->assertInstanceOf(TimeoutException::class, $original);
                    $this->assertNotSame($original, $error);
                    $this->assertSame($original, $error->getPrevious());
                    $this->assertSame(DriverTimeoutException::class, $error->getCauseClass());
                }
                $this->assertCount(2, $failures);
                $this->assertSame($original, $failures[0]->getException());
                $this->assertSame('SELECT 43 AS first_statement', $failures[0]->getLastPrepareQuery());
                $this->assertStringStartsWith('UPDATE', $failures[1]->getLastPrepareQuery());
                $this->assertSame(['after', 1], $failures[1]->getLastBindParams());
                $this->assertTrue($entity->hasChange('name'));
                $this->assertSame($connection, $db->currentConnection());
                $this->assertCommands($peer, ['START TRANSACTION', 'SELECT 43']);
            } finally { $singleton->setValue(null, $previous); }
        });
    }

    public function testUnknownLossCauseDoesNotPretendToBeAQueryTimeout(): void
    {
        $this->connected(function (FastDb $db, Connection $connection, Socket $peer, ProtocolConnection $protocol): void {
            $this->reply($peer, 1);
            $db->begin();
            // 直接发现传输已关闭，驱动没有捕获到首次失效异常时，原因摘要保持未知。
            (new ReflectionProperty($protocol, 'stream'))->getValue($protocol)->close();
            try { $db->rollback(); $this->fail('Expected lost transaction'); }
            catch (TransactionLostException $error) {
                $this->assertNotNull($error->getLostAt());
                $this->assertNull($error->getCauseClass());
                $this->assertNull($error->getCauseCode());
                $this->assertNull($error->getCauseMessage());
                $this->assertNull($error->getPrevious());
            }
            $this->assertSame($connection, $db->currentConnection());
            $this->assertCommands($peer, ['START TRANSACTION']);
        });
    }

    /** 使用真实连接和本地协议套接字，只预置服务端回复，不访问数据库。 */
    private function connected(callable $test): void
    {
        [$socket, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
        $config = new Config(['timeout' => 0.03]);
        $protocol = new ProtocolConnection($config);
        $stream = (new ReflectionProperty($protocol, 'stream'))->getValue($protocol);
        (new ReflectionProperty($stream, 'socket'))->setValue($stream, $socket);
        $state = (new ReflectionProperty($protocol, 'state'))->getValue($protocol);
        $state->established(); $state->applyServerStatus(2);
        $connection = new Connection($config); $connection->connectionName = 'default';
        (new ReflectionProperty(Client::class, 'mysqlClient'))->setValue($connection, $protocol);
        $db = new FastDb();
        $current = new ReflectionProperty(FastDb::class, 'currentConnection');
        $current->setValue($db, [Coroutine::getCid() => ['default' => $connection]]);
        try { $test($db, $connection, $peer, $protocol); }
        finally { $current->setValue($db, []); $connection->close(); $peer->close(); }
    }

    private function reply(Socket $peer, int $status): void
    {
        $payload = "\0\0\0" . pack('v', $status) . "\0\0";
        $packet = substr(pack('V', strlen($payload)), 0, 3) . "\x01" . $payload;
        $this->assertSame(strlen($packet), $peer->sendAll($packet, 0.1));
    }

    private function replyError(Socket $peer, int $code, string $message): void
    {
        $payload = "\xff" . pack('v', $code) . '#HY000' . $message;
        $packet = substr(pack('V', strlen($payload)), 0, 3) . "\x01" . $payload;
        $this->assertSame(strlen($packet), $peer->sendAll($packet, 0.1));
    }

    private function assertCommands(Socket $peer, array $expected): void
    {
        foreach ($expected as $sql) {
            $header = $peer->recvAll(4, 0.1);
            $this->assertIsString($header);
            $length = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
            $payload = $peer->recvAll($length, 0.1);
            $this->assertIsString($payload);
            $this->assertSame("\x03", $payload[0]);
            $this->assertStringStartsWith($sql, substr($payload, 1));
        }
        $extra = $peer->recv(1, 0.002);
        $this->assertFalse(is_string($extra) && $extra !== '', 'Unexpected extra command');
    }
}
