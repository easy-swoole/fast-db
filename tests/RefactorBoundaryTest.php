<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Beans\ArrayList;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Tests\Model\User;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class RefactorBoundaryTest extends TestCase
{
    public function testSparseCollectionUsesKeysForIdentityRemoval(): void
    {
        $a = new User(['id' => 1]); $b = new User(['id' => 2]); $c = new User(['id' => 3]);
        $list = new ArrayList([$a, $b, $c]); unset($list[0]);
        $this->assertSame($b, $list->first());
        $list->remove($b);
        $this->assertSame([$c], $list->list());
    }

    public function testClonedEntityHasIndependentStateAndQueryOwner(): void
    {
        $a = new User(['id' => 1, 'name' => 'A']); $a->queryLimit()->fields(['name']);
        $b = clone $a;
        $this->assertSame($b, $b->queryLimit()->returnEntity());
        $b->setData(['name' => 'B'], true);
        $this->assertSame('A', $a->name);
        $a->queryLimit()->fields(['id']);
        $this->assertSame(['name'], $b->queryLimit()->getFields()['fields']);
        $property = new ReflectionProperty(AbstractEntity::class, 'entityState');
        $this->assertNotSame($property->getValue($a), $property->getValue($b));
        $this->assertSame('A', $property->getValue($a)->baseline['name']);
    }

    public function testFailedWriteConsumesQueryOptionsWithoutAcceptingChanges(): void
    {
        $instance = new ReflectionProperty(FastDb::class, 'instance');
        $original = $instance->getValue();
        $db = $this->createStub(FastDb::class);
        $db->method('query')->willThrowException(new RuntimeException('SQL failure'));
        $instance->setValue(null, $db);
        try {
            $user = new User(['id' => 1, 'name' => 'A']);
            $user->name = 'B';
            $user->queryLimit()->fields(['name']);
            try { $user->update(); $this->fail('Expected SQL failure'); }
            catch (RuntimeException $error) { $this->assertSame('SQL failure', $error->getMessage()); }
            $this->assertNull($user->queryLimit()->getFields());
            $state = (new ReflectionProperty(AbstractEntity::class, 'entityState'))->getValue($user);
            $this->assertSame('A', $state->baseline['name']);
            $this->assertSame('B', $user->name);
        } finally { $instance->setValue(null, $original); }
    }

    public function testAggregateRejectsEmptyColumns(): void
    {
        $user = new User();
        $this->expectException(\InvalidArgumentException::class);
        $user->sum([]);
    }

    public function testWithConnectionDoesNotLeaveDefaultEntryWhenPreviouslyUnset(): void
    {
        $db = new FastDb();
        $config = new \EasySwoole\FastDb\Config();
        $db->addDb($config, 'secondary');
        $selectProp = new ReflectionProperty(FastDb::class, 'selectConnection');
        $cid = \Swoole\Coroutine::getCid();
        $this->assertArrayNotHasKey($cid, $selectProp->getValue($db));
        $db->withConnection('secondary', function (FastDb $inner): void {
            $this->assertSame('secondary', $inner->selectConnection());
        });
        $this->assertArrayNotHasKey($cid, $selectProp->getValue($db));
        $this->assertSame('default', $db->selectConnection());
    }

    public function testExternalConnectionTransactionDiagnosticsCleanUpOnCoroutineExit(): void
    {
        $db = new FastDb();
        $db->configureQueryStack(true);
        $client = $this->createStub(\EasySwoole\FastDb\Mysql\Connection::class);
        $client->connectionName = 'external';
        $client->method('isInTransaction')->willReturn(false);
        $client->method('rawQuery')->willReturn(true);
        $client->method('getLastAffectRows')->willReturn(0);
        $client->method('getLastInsertId')->willReturn(0);

        $recordedCid = null;
        $stackCountInside = 0;
        $childCid = \Swoole\Coroutine::create(static function () use ($db, $client, &$recordedCid, &$stackCountInside): void {
            $recordedCid = \Swoole\Coroutine::getCid();
            $db->begin($client);
            $stackCountInside = count($db->getQueryStack() ?? []);
        });
        \Swoole\Coroutine::join([$childCid]);

        $this->assertSame(1, $stackCountInside);
        $this->assertNotNull($recordedCid);
        $diagnostics = (new ReflectionProperty(FastDb::class, 'diagnostics'))->getValue($db);
        $this->assertNull($diagnostics->stack($recordedCid));
    }

}
