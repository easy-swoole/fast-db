<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\PrimaryKey;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Beans\Query;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\Mysqli\QueryBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ChunkTest extends EntityTestCase
{
    public function testChunkPreservesConditionsAndOutputWithoutCountingEveryPage(): void
    {
        $this->withDatabase([
            [['id' => 1, 'name' => 'one'], ['id' => 2, 'name' => 'two']],
            [['id' => 3, 'name' => 'three']],
        ], function (array &$queries): void {
            $entity = new ChunkEntity();
            $entity->queryLimit()->where('status', 1)->orderBy('id', 'ASC')
                ->fields(['id', 'name'])->hideFields('name')->persistFieldLimit();
            $items = [];
            $entity->chunk(function (ChunkEntity $item) use (&$items): void {
                $items[] = $item->toArray();
            }, 2);

            $this->assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $items);
            $this->assertCount(2, $queries);
            foreach ($queries as $page => [$sql, $params]) {
                $this->assertMatchesRegularExpression('/SELECT\s+`?id`?,\s*`?name`?\s+FROM/', $sql);
                $this->assertMatchesRegularExpression('/WHERE\s+`status`\s*=\s*\?/', $sql);
                $this->assertMatchesRegularExpression('/ORDER BY\s+`?id`?\s+ASC/', $sql);
                $this->assertStringContainsString('LIMIT ' . ($page * 2) . ', 2', $sql);
                $this->assertSame([1], $params);
            }
            $this->assertFalse($entity->queryLimit()->__getQueryBuilder()->isWithTotalCount());
            $this->assertNull($entity->queryLimit()->getFields());
            $this->assertNull($entity->queryLimit()->getHideFields());
        });
    }

    public function testOffsetPagesKeepTheExplicitTotalCountOption(): void
    {
        $this->withDatabase([
            [['id' => 1], ['id' => 2]],
            [['aggregate' => 3]],
            [['id' => 3]],
            [['aggregate' => 3]],
        ], function (array &$queries): void {
            $entity = new ChunkEntity();
            $entity->queryLimit()->where('status', 1)->limit(10, true);
            $entity->chunk(static function (): void {}, 2);

            $this->assertCount(4, $queries);
            $this->assertStringContainsString('LIMIT 0, 2', $queries[0][0]);
            $this->assertStringContainsString('LIMIT 2, 2', $queries[2][0]);
            $this->assertStringStartsWith('SELECT COUNT(*)', $queries[1][0]);
            $this->assertSame($queries[1], $queries[3]);
            $this->assertSame([[1], [1], [1], [1]], array_column($queries, 1));
        });
    }

    public function testExactMultipleStopsAfterTheEmptyPage(): void
    {
        $this->withDatabase([
            [['id' => 1], ['id' => 2]],
            [],
        ], function (array &$queries): void {
            $ids = [];
            (new ChunkEntity())->chunk(function (ChunkEntity $item) use (&$ids): void {
                $ids[] = $item->id;
            }, 2);

            $this->assertSame([1, 2], $ids);
            $this->assertCount(2, $queries);
        });
    }

    public function testOffsetPagesReuseTheInitialQueryLimitConditions(): void
    {
        $this->withDatabase([[['id' => 1]], [['id' => 2]], []], function (array &$queries): void {
            $entity = new ScopedChunkEntity(['status' => 1]);
            $ids = [];
            $entity->chunk(static function (ChunkEntity $row) use ($entity, &$ids): void {
                $ids[] = $row->id;
                $entity->status = 2;
            }, 1);

            $this->assertSame([1, 2], $ids);
            foreach ($queries as $page => [$sql, $parameters]) {
                $this->assertSame([1], $parameters);
                $this->assertStringContainsString('LIMIT ' . $page . ', 1', $sql);
            }
        });
    }

    public static function invalidChunkSizes(): array { return [[0], [-1]]; }

    #[DataProvider('invalidChunkSizes')]
    public function testInvalidChunkSizeFailsBeforeQueryAndClearsSelection(int $size): void
    {
        $this->withDatabase([], function (array &$queries) use ($size): void {
            $entity = new ChunkEntity();
            $entity->queryLimit()->fields(['id']);
            try {
                $entity->chunk(static function (): void { self::fail('Unexpected callback'); }, $size);
                $this->fail('Expected invalid chunk size to fail');
            } catch (InvalidArgumentException $error) {
                $this->assertSame('Chunk size must be greater than zero', $error->getMessage());
            }
            $this->assertSame([], $queries);
            $this->assertNull($entity->queryLimit()->getFields());
        });
    }

    public function testEmptyResultDoesNotCallTheCallback(): void
    {
        $this->withDatabase([[]], function (array &$queries): void {
            $called = false;
            (new ChunkEntity())->chunk(function () use (&$called): void { $called = true; }, 2);

            $this->assertFalse($called);
            $this->assertCount(1, $queries);
        });
    }

    public function testFalseStopsInsideAFullPageWithoutCallingRemainingRowsOrReadingAnotherPage(): void
    {
        $this->withDatabase([[['id' => 1], ['id' => 2], ['id' => 3]]], function (array &$queries): void {
            $entity = new ChunkEntity();
            $entity->queryLimit()->where('status', 1)->orderBy('id', 'ASC')
                ->fields(['id'])->hideFields('name')->persistFieldLimit();
            $seen = [];
            $result = $entity->chunk(static function (ChunkEntity $item) use (&$seen): bool {
                $seen[] = $item->id;
                return $item->id !== 2;
            }, 3);

            $this->assertNull($result, 'The existing chunk() return contract remains unchanged.');
            $this->assertSame([1, 2], $seen);
            $this->assertCount(1, $queries);
            $this->assertNull($entity->queryLimit()->getFields());
            $this->assertNull($entity->queryLimit()->getHideFields());
            $this->assertFalse($entity->queryLimit()->isPersistFieldLimit());
            $next = $entity->queryLimit()->__getQueryBuilder()->get($entity->tableName());
            $this->assertSame([], $next->getLastBindParams());
            $this->assertNull($next->getTotalCountBuilder());
            $this->assertStringNotContainsString('WHERE', $next->getLastPrepareQuery());
            $this->assertStringNotContainsString('ORDER BY', $next->getLastPrepareQuery());
            $this->assertStringNotContainsString('LIMIT', $next->getLastPrepareQuery());
        });
    }

    public function testZeroReturnValueDoesNotStopDeliveryAndChunkStillReturnsNull(): void
    {
        $this->withDatabase([
            [['id' => 1], ['id' => 2]],
            [['id' => 3]],
        ], function (array &$queries): void {
            $seen = [];
            $result = (new ChunkEntity())->chunk(static function (ChunkEntity $item) use (&$seen): int {
                $seen[] = $item->id;
                return 0;
            }, 2);

            $this->assertNull($result);
            $this->assertSame([1, 2, 3], $seen);
            $this->assertCount(2, $queries);
        });
    }

    public function testCallbackFailureClearsTheOriginalQueryState(): void
    {
        $this->withDatabase([[['id' => 1]]], function (array &$queries): void {
            $entity = new ChunkEntity();
            $entity->queryLimit()->where('status', 1)->orderBy('id', 'ASC')->fields(['id']);
            $failure = new RuntimeException('stop chunk');
            try {
                $entity->chunk(static function () use ($failure): void { throw $failure; }, 2);
                $this->fail('The callback exception must propagate.');
            } catch (RuntimeException $caught) {
                $this->assertSame($failure, $caught);
            }

            $this->assertCount(1, $queries);
            $this->assertNull($entity->queryLimit()->getFields());
            $next = $entity->queryLimit()->__getQueryBuilder()->get($entity->tableName());
            $this->assertSame([], $next->getLastBindParams());
            $this->assertStringNotContainsString('WHERE', $next->getLastPrepareQuery());
            $this->assertStringNotContainsString('ORDER BY', $next->getLastPrepareQuery());
            $this->assertStringNotContainsString('LIMIT', $next->getLastPrepareQuery());
        });
    }

    public static function observerModes(): array { return [['global'],['entity']]; }

    #[DataProvider('observerModes')]
    public function testNestedAllCannotReplaceTheOuterChunkPageCount(string $mode): void
    {
        $this->withDatabase([[['id'=>1],['id'=>2]], [['id'=>10]], [['id'=>3]]],
            function (array &$queries, FastDb $db) use ($mode): void {
                $entity = new ChunkEntity();
                $entity->queryLimit()->orderBy('id','ASC');
                $entered = false;
                $observer = function () use (&$entered,$entity): void {
                    if ($entered) { return; }
                    $entered = true;
                    $this->assertSame(10, $entity->all()->first()->id);
                };
                if ($mode === 'global') { $db->setOnQuery($observer); }
                else { $entity->setOnQuery($observer); }
                $seen = [];
                $entity->chunk(static function (ChunkEntity $row) use (&$seen): void { $seen[] = $row->id; },2);
                $this->assertSame([1,2,3], $seen);
                $this->assertCount(3, $queries);
            });
    }

    private function withDatabase(array $responses, callable $test): void
    {
        $queries = [];
        $client = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['query', 'rawQuery', 'getLastAffectRows', 'getLastInsertId'])->getMock();
        $client->expects($this->exactly(count($responses)))->method('query')
            ->willReturnCallback(static function (QueryBuilder $query) use (&$responses, &$queries): array {
                $queries[] = [$query->getLastPrepareQuery(), $query->getLastBindParams()];
                return array_shift($responses);
            });
        $client->expects($this->never())->method('rawQuery');
        $client->method('getLastAffectRows')->willReturn(0);
        $client->method('getLastInsertId')->willReturn(0);
        $db = $this->useEntityConnection($client);
        $test($queries, $db);
    }
}

class ChunkEntity extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public int $id;

    #[Property]
    public ?string $name;

    #[Property]
    public ?int $status;

    public function tableName(): string { return 'chunk_test'; }
}

class ScopedChunkEntity extends ChunkEntity
{
    public function queryLimit(): Query
    {
        return parent::queryLimit()->where('status', $this->status);
    }
}
