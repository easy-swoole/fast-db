<?php

namespace EasySwoole\FastDb;

use EasySwoole\Component\Singleton;
use EasySwoole\FastDb\Beans\QueryStack;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\Internal\QueryDiagnostics;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Mysql\Pool;
use EasySwoole\FastDb\Mysql\QueryResult;
use EasySwoole\Mysqli\Client;
use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\Transaction\TransactionCompletionFlags;
use EasySwoole\Mysqli\Transaction\TransactionStartFlags;
use InvalidArgumentException;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler;
use Throwable;

/** 管理配置、协程连接借用与执行入口；执行状态和诊断各有唯一拥有者。 */
class FastDb
{
    use Singleton;

    // 未配置诊断时保持为空；读取和清理都不应额外创建诊断对象。
    private ?QueryDiagnostics $diagnostics = null;

    protected array $configs = [];
    protected array $pools = [];
    protected array $currentConnection = [];
    protected array $selectConnection = [];

    // 每个协程只登记一次退出清理；提前回收后仍保留登记，防止退出回调累积。
    private array $contextCleanupRegistered = [];

    public function configureQueryStack(bool $enabled, int $maxStackSize = 256): static
    {
        ($this->diagnostics ??= new QueryDiagnostics())->configure($enabled, $maxStackSize);
        return $this;
    }

    public function getQueryStack(?int $index = null): null|array|QueryStack
    {
        return $this->diagnostics?->stack(Coroutine::getCid(), $index);
    }

    public function setOnQuery(?callable $call): static
    {
        if ($call !== null) {
            $this->diagnostics ??= new QueryDiagnostics();
        }
        $this->diagnostics?->setOnQuery($call);
        return $this;
    }

    public function addDb(Config $config, ?string $name = null): static
    {
        $connectionName = $name ?? $config->getName();
        if ($connectionName === '' || $connectionName === '0') {
            throw new InvalidArgumentException('Connection name must be non-empty and cannot be "0"');
        }
        if (isset($this->pools[$connectionName])) {
            throw new RuntimeError("Cannot replace configuration for connection {$connectionName} after its pool has been created");
        }
        // 注册时保存配置快照，外部再修改 Config 不会改变池中已有连接的配置。
        $config = clone $config;
        if ($name !== null) { $config->setName($name); }
        $this->configs[$connectionName] = $config;
        return $this;
    }

    public function getConfig(string $name = 'default'): bool|Config
    {
        return isset($this->configs[$name]) ? clone $this->configs[$name] : false;
    }

    /** 只读取注册配置和已有池的状态，不创建池或触发其懒初始化。 */
    public function getPoolStatus(string $name = 'default'): array
    {
        $config = $this->configs[$name] ?? throw new RuntimeError("connection {$name} not register yet");
        $pool = $this->pools[$name] ?? null;
        return [
            'initialized' => $pool !== null,
            'minObjectNum' => $config->getMinObjectNum(),
            'maxObjectNum' => $config->getMaxObjectNum(),
        ] + ($pool?->status() ?? [
            'createdNum' => 0,
            'idleNum' => 0,
            'busyNum' => 0,
            'loadAverageTime' => 0.0,
        ]);
    }

    public function testDb(string $connectionName = 'default'): bool
    {
        $config = $this->getConfig($connectionName);
        if ($config === false) { throw new RuntimeError("connection {$connectionName} no register yet"); }
        $client = new Client($config->toMysqliConfig());
        $connect = static function () use ($client): bool {
            try {
                return $client->connect();
            } finally {
                $client->close();
            }
        };
        if (Coroutine::getCid() >= 0) { return $connect(); }

        // 调度器不会把协程内的异常交回调用方，在协程边界传回原异常。
        $error = null;
        $connected = false;
        $scheduler = new Scheduler();
        $scheduler->add(static function () use ($connect, &$connected, &$error): void {
            try {
                $connected = $connect();
            } catch (Throwable $failure) {
                $error = $failure;
            }
        });
        $scheduler->start();
        if ($error !== null) { throw $error; }
        return $connected;
    }

    public function selectConnection(?string $name = null): static|string
    {
        $cid = Coroutine::getCid();
        if ($name !== null) {
            $this->registerContextCleanup($cid);
            $this->selectConnection[$cid] = $name;
            return $this;
        }
        return $this->selectConnection[$cid] ?? 'default';
    }

    public function withConnection(string $name, callable $callback): mixed
    {
        if (!isset($this->configs[$name])) {
            throw new RuntimeError('connection ' . $name . ' not register yet');
        }
        $cid = Coroutine::getCid();
        $hadPrevious = array_key_exists($cid, $this->selectConnection);
        $previous = $this->selectConnection[$cid] ?? null;
        $this->selectConnection($name);
        try { return $callback($this); }
        finally {
            if ($hadPrevious) {
                $this->selectConnection[$cid] = $previous;
            } else {
                unset($this->selectConnection[$cid]);
            }
        }
    }

    public function currentConnection(): ?Connection
    {
        return $this->currentConnection[Coroutine::getCid()][$this->selectConnection()] ?? null;
    }

    public function transaction(callable $callback, TransactionStartFlags $flags = TransactionStartFlags::None,
        ?float $timeout = null): mixed
    {
        $client = $this->getOrBorrowConnection();
        // 已有事务由原调用层负责结束，加入层只执行自己的业务回调。
        if ($client->isInTransaction()) { return $callback($this); }
        try {
            $this->startTransaction($client, $flags, $timeout);
            $value = $callback($this);
        } catch (Throwable $error) {
            if ($client->isInTransaction()) {
                try {
                    $this->executeTransactionCompletion(true, $client, TransactionCompletionFlags::NoChainNoRelease, $timeout);
                } catch (Throwable) {
                    // 清理失败时保留触发回滚的原异常。
                }
            }
            throw $error;
        }
        // 提交失败交给调用者处理，也不把提交后的日志异常当成业务回调失败。
        $this->completeTransaction(false, $client, TransactionCompletionFlags::NoChainNoRelease, $timeout);
        return $value;
    }

    public function begin(?Connection $client = null, TransactionStartFlags $flags = TransactionStartFlags::None,
        ?float $timeout = null): bool
    {
        $client ??= $this->getOrBorrowConnection();
        if ($client->isInTransaction()) { return true; }
        return $this->startTransaction($client, $flags, $timeout);
    }

    private function startTransaction(Connection $client, TransactionStartFlags $flags, ?float $timeout): bool
    {
        $sql = $flags->toSql();
        return $this->execute($client, static fn () => $client->rawQuery($sql, $timeout), sql: $sql)->getResult() === true;
    }

    public function commit(?Connection $client = null,
        TransactionCompletionFlags $flags = TransactionCompletionFlags::NoChainNoRelease, ?float $timeout = null): bool
    {
        return $this->completeTransaction(false, $client, $flags, $timeout);
    }

    public function rollback(?Connection $client = null,
        TransactionCompletionFlags $flags = TransactionCompletionFlags::NoChainNoRelease, ?float $timeout = null): bool
    {
        return $this->completeTransaction(true, $client, $flags, $timeout);
    }

    private function completeTransaction(bool $rollback, ?Connection $client,
        TransactionCompletionFlags $flags, ?float $timeout): bool
    {
        $client ??= $this->currentConnection();
        // 丢失的事务也走执行入口，由驱动报告原异常。
        if ($client === null || (!$client->isInTransaction() && !$client->mysqlClient()?->isTransactionLost())) {
            return true;
        }
        return $this->executeTransactionCompletion($rollback, $client, $flags, $timeout);
    }

    private function executeTransactionCompletion(bool $rollback, Connection $client,
        TransactionCompletionFlags $flags, ?float $timeout): bool
    {
        $sql = ($rollback ? 'ROLLBACK' : 'COMMIT') . $flags->toSqlSuffix();
        $result = $this->executeResult($client, static fn () => $client->rawQuery($sql, $timeout), null, $sql);
        if ($result->getResult() === true && $flags->releasesConnection()) {
            // 先保存 SQL 结果；池内连接由池关闭，独立连接由本次调用关闭。
            if (!isset($client->connectionName)
                || !$this->recycleConnection(Coroutine::getCid(), $client->connectionName, $client, discard: true)) {
                $client->close();
            }
        }
        return $this->publishQueryResult($result)->getResult() === true;
    }

    public function isInTransaction(?Connection $connection = null): bool
    {
        return ($connection ?? $this->currentConnection())?->isInTransaction() ?? false;
    }

    public function query(QueryBuilder|callable $queryBuilder, ?float $timeout = null,
        ?string $connection = null, ?callable $onQuery = null): QueryResult
    {
        // 先固定本次连接名，再构建 SQL；构建失败时无需借用连接。
        $connection ??= $this->selectConnection();
        if ($queryBuilder instanceof QueryBuilder) {
            $builder = $queryBuilder;
        } else {
            $builder = new QueryBuilder();
            $queryBuilder($builder);
        }
        if ($builder->getLastPrepareQuery() === null) {
            throw new InvalidArgumentException('QueryBuilder has no SQL to execute');
        }

        $client = $this->getOrBorrowConnection($connection);
        return $this->execute($client, static fn () => $client->query($builder, $timeout), $builder, onQuery: $onQuery);
    }

    public function rawQuery(string $sql, ?float $timeout = null, ?string $connection = null): QueryResult
    {
        $client = $this->getOrBorrowConnection($connection);
        return $this->execute($client, static fn () => $client->rawQuery($sql, $timeout), null, $sql);
    }

    private function execute(Connection $client, callable $operation, ?QueryBuilder $builder = null,
        ?string $sql = null, ?callable $onQuery = null): QueryResult
    {
        return $this->publishQueryResult($this->executeResult($client, $operation, $builder, $sql), $onQuery);
    }

    private function publishQueryResult(QueryResult $queryResult, ?callable $onQuery = null): QueryResult
    {
        // 先记录本条 SQL，再通知观察者。回调异常直接交给调用方。
        $this->diagnostics?->record($queryResult);
        $this->diagnostics?->notify($queryResult);
        if ($onQuery !== null) { $onQuery($queryResult); }
        $error = $queryResult->getException();
        if ($error !== null) { throw $error; }
        return $queryResult;
    }

    /** 驱动返回后立即保存本次结果；异常只在此记录，统一由调用层通知后抛出。 */
    private function executeResult(Connection $client, callable $operation, ?QueryBuilder $builder, ?string $sql): QueryResult
    {
        $startTick = hrtime(true);
        $startTime = microtime(true);
        $connectionName = $client->connectionName ?? 'default';
        $result = $exception = $affectedRows = $insertId = null;
        try {
            $result = $operation();
            $affectedRows = $client->getLastAffectRows();
            $insertId = $client->getLastInsertId();
        } catch (Throwable $error) {
            $exception = $error;
        }
        $duration = (hrtime(true) - $startTick) / 1_000_000_000;
        $endTime = microtime(true);

        return new QueryResult($startTime, $endTime, $duration, $connectionName, $result, $exception,
            $affectedRows, $insertId, $sql, $builder);
    }

    public function invoke(callable $call): mixed
    {
        $ownsConnection = $this->currentConnection() === null;
        $client = $this->getOrBorrowConnection();
        $name = $client->connectionName;
        $borrowNumber = $client->poolBorrowNumber;
        try { return $call($client); }
        finally {
            // 回调提前归还后可能再次借到同一个对象，后一次借用归新的调用流程管理。
            if ($ownsConnection && $client->poolBorrowNumber === $borrowNumber) {
                $this->recycleConnection(Coroutine::getCid(), $name, $client);
            }
        }
    }

    public function recycleContext(): void
    {
        $cid = Coroutine::getCid();
        foreach ($this->currentConnection[$cid] ?? [] as $name => $client) {
            $this->recycleConnection($cid, $name, $client);
        }
        $this->diagnostics?->clear($cid);
    }

    /** 返回连接是否由当前协程登记在池中。 */
    private function recycleConnection(int $cid, string $name, Connection $client, bool $discard = false): bool
    {
        // 回调可能已经归还连接，只有当前登记的连接才由本次流程归还。
        if (($this->currentConnection[$cid][$name] ?? null) !== $client) { return false; }
        unset($this->currentConnection[$cid][$name]);
        if ($this->currentConnection[$cid] === []) { unset($this->currentConnection[$cid]); }
        $pool = $this->pools[$name];
        try {
            if ($discard) {
                $pool->unsetObj($client);
            } else {
                $pool->recycleObj($client);
            }
        } catch (Throwable) {
            // 连接池负责处理归还失败。隔离异常，避免清理覆盖业务结果或中断其他连接归还。
        }
        return true;
    }

    private function registerContextCleanup(int $cid): void
    {
        if ($cid < 0 || isset($this->contextCleanupRegistered[$cid])) { return; }
        $this->contextCleanupRegistered[$cid] = true;
        Coroutine::defer(function () use ($cid): void {
            try {
                $this->recycleContext();
            } finally {
                unset($this->currentConnection[$cid], $this->selectConnection[$cid], $this->contextCleanupRegistered[$cid]);
            }
        });
    }

    private function getOrBorrowConnection(?string $name = null): Connection
    {
        $cid = Coroutine::getCid();
        $name ??= $this->selectConnection();
        if (isset($this->currentConnection[$cid][$name])) { return $this->currentConnection[$cid][$name]; }
        $this->registerContextCleanup($cid);
        $pool = $this->pools[$name] ?? null;
        if ($pool === null) {
            $config = $this->getConfig($name);
            if ($config === false) { throw new RuntimeError("connection {$name} not register yet"); }
            $pool = $this->pools[$name] = new Pool($config);
        }
        // 仅在借用入口已开启查询跟踪时计时；计时值始终在本方法内消费。
        $trace = $this->diagnostics?->enabled() ?? false;
        $startTime = $trace ? microtime(true) : 0.0;
        $startTick = $trace ? hrtime(true) : 0;
        $error = null;
        try {
            $client = $pool->getObj() ?? throw new RuntimeError("connection {$name} returned no usable client");
        } catch (Throwable $failure) {
            $error = $failure;
            throw $failure;
        } finally {
            if ($trace) {
                $duration = (hrtime(true) - $startTick) / 1_000_000_000;
                $this->diagnostics->recordAcquire($name, $startTime, microtime(true), $duration, $error);
            }
        }
        $client->connectionName = $name;
        $client->poolBorrowNumber++;
        $this->currentConnection[$cid][$name] = $client;
        return $client;
    }

    public function reset(): void
    {
        foreach ($this->pools as $pool) { $pool->reset(); }
    }

    public function preConnect(): void
    {
        foreach ($this->configs as $name => $config) {
            ($this->pools[$name] ??= new Pool(clone $config))->keepMin();
        }
    }
}
