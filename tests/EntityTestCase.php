<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Swoole\Coroutine;

abstract class EntityTestCase extends TestCase
{
    protected function useEntityConnection(Connection $client, string $name = 'default'): FastDb
    {
        $db = FastDb::getInstance();
        (new ReflectionProperty(FastDb::class, 'currentConnection'))->setValue($db,
            [Coroutine::getCid() => [$name => $client]]);
        return $db;
    }

    protected function tearDown(): void
    {
        // 多个用例共用同一协程，保留退出清理登记，避免重复注册 defer。
        $db = FastDb::getInstance();
        foreach (['currentConnection', 'selectConnection', 'pools', 'configs'] as $name) {
            (new ReflectionProperty(FastDb::class, $name))->setValue($db, []);
        }
        (new ReflectionProperty(FastDb::class, 'diagnostics'))->setValue($db, null);
        parent::tearDown();
    }
}
