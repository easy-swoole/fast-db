<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\Config;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Pool;
use EasySwoole\Pool\AbstractPool;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class PoolStatusTest extends TestCase
{
    public function testReadingRegisteredStatusDoesNotCreateAPoolOrQuery(): void
    {
        // 最小数量大于零，确保读状态不会隐式预热连接。
        $config = new Config(['minObjectNum' => 4, 'maxObjectNum' => 20]);
        $db = (new FastDb())->addDb($config)->configureQueryStack(true);
        $db->setOnQuery(static function (): void { self::fail('Reading pool status must not execute SQL'); });
        $expected = [
            'initialized' => false, 'minObjectNum' => 4, 'maxObjectNum' => 20,
            'createdNum' => 0, 'idleNum' => 0, 'busyNum' => 0, 'loadAverageTime' => 0.0,
        ];

        $this->assertSame($expected, $db->getPoolStatus());
        $this->assertSame($expected, $db->getPoolStatus());
        $this->assertSame([], (new ReflectionProperty(FastDb::class, 'pools'))->getValue($db));
        $this->assertSame([], (new ReflectionProperty(FastDb::class, 'contextCleanupRegistered'))->getValue($db));
        $this->assertNull($db->currentConnection());
        $this->assertNull($db->getQueryStack());
        // 读取后仍允许替换配置，说明没有提前创建该池。
        $db->addDb(new Config(['minObjectNum' => 0, 'maxObjectNum' => 8]));
        $this->assertSame(8, $db->getPoolStatus()['maxObjectNum']);
    }

    public function testStatusUsesTheNamedPoolAndRegisteredConfigSnapshot(): void
    {
        $config = new Config(['minObjectNum' => 2, 'maxObjectNum' => 8]);
        $db = (new FastDb())->addDb(new Config())->addDb($config, 'reporting');
        $config->setMinObjectNum(3);
        $config->setMaxObjectNum(12);
        $pool = $this->createMock(Pool::class);
        $pool->expects($this->never())->method('getObj');
        $pool->expects($this->never())->method('keepMin');
        $pool->expects($this->never())->method('recycleObj');
        $pool->expects($this->exactly(2))->method('status')->willReturnOnConsecutiveCalls(
            ['createdNum' => 3, 'idleNum' => 1, 'busyNum' => 2, 'loadAverageTime' => 0.12],
            ['createdNum' => 3, 'idleNum' => 3, 'busyNum' => 0, 'loadAverageTime' => 0.08]
        );
        (new ReflectionProperty(FastDb::class, 'pools'))->setValue($db, ['reporting' => $pool]);

        $this->assertSame([
            'initialized' => true, 'minObjectNum' => 2, 'maxObjectNum' => 8,
            'createdNum' => 3, 'idleNum' => 1, 'busyNum' => 2, 'loadAverageTime' => 0.12,
        ], $db->getPoolStatus('reporting'));
        $this->assertSame([
            'initialized' => true, 'minObjectNum' => 2, 'maxObjectNum' => 8,
            'createdNum' => 3, 'idleNum' => 3, 'busyNum' => 0, 'loadAverageTime' => 0.08,
        ], $db->getPoolStatus('reporting'));
        $this->assertSame('default', $db->selectConnection());
        $db->selectConnection('reporting');
        $this->assertFalse($db->getPoolStatus()['initialized']);
        $this->assertSame('reporting', $db->selectConnection());
    }

    public function testReadingAnExistingPoolDoesNotInitializeItsQueue(): void
    {
        $config = new Config(['minObjectNum' => 4, 'maxObjectNum' => 20]);
        $db = (new FastDb())->addDb($config);
        $pool = new Pool($config);
        (new ReflectionProperty(FastDb::class, 'pools'))->setValue($db, ['default' => $pool]);

        $this->assertSame([
            'initialized' => true, 'minObjectNum' => 4, 'maxObjectNum' => 20,
            'createdNum' => 0, 'idleNum' => 0, 'busyNum' => 0, 'loadAverageTime' => 0.0,
        ], $db->getPoolStatus());
        foreach (['poolChannel', 'intervalCheckTimerId', 'loadAverageTimerId'] as $property) {
            $this->assertNull((new ReflectionProperty(AbstractPool::class, $property))->getValue($pool));
        }
    }

    public function testUnregisteredConnectionFailsWithoutCreatingAPool(): void
    {
        $db = new FastDb();
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('connection missing not register yet');
        try {
            $db->getPoolStatus('missing');
        } finally {
            $this->assertSame([], (new ReflectionProperty(FastDb::class, 'pools'))->getValue($db));
        }
    }
}
