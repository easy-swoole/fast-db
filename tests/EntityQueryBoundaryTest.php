<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\PrimaryKey;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Attributes\Relate;
use EasySwoole\FastDb\Attributes\RelationType;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Tests\Model\ConvertedKey;
use EasySwoole\Mysqli\Config;
use EasySwoole\Mysqli\QueryBuilder;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

final class EntityQueryBoundaryTest extends EntityTestCase
{
    private QueryBoundaryConnection $client;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) { $this->markTestSkipped('SQLite is required for offline SQL execution.'); }
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE query_boundary (id TEXT PRIMARY KEY, value REAL, `order` INTEGER, grp INTEGER)');
        $pdo->exec("INSERT INTO query_boundary VALUES ('is_object',1.5,4,1),('trim',2.5,6,1),('other',NULL,8,2)");
        $this->client = new QueryBoundaryConnection($pdo);
        $this->useEntityConnection($this->client);
    }

    public function testFunctionNamesAreKeysAndCannotExpandTheWriteScope(): void
    {
        $this->assertSame('trim', QueryBoundaryRecord::findRecord('trim')->id);
        $this->assertSame(['is_object'], array_column(QueryBoundaryRecord::findAll('is_object', returnAsArray: true), 'id'));
        $this->assertSame(1, QueryBoundaryRecord::fastUpdate('is_object', ['order' => 99]));
        $this->assertSame(99, QueryBoundaryRecord::findRecord('is_object')->order);
        $this->assertSame(6, QueryBoundaryRecord::findRecord('trim')->order);
        $this->assertSame(8, QueryBoundaryRecord::findRecord('other')->order);
        $this->assertSame(0, QueryBoundaryRecord::fastUpdate('is_null', ['order' => 0]));
        $this->assertSame(0, QueryBoundaryRecord::fastDelete('is_null'));
        $this->assertSame(1, QueryBoundaryRecord::fastDelete('is_object'));
        $this->assertSame(['other', 'trim'], $this->client->database->query('SELECT id FROM query_boundary ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function findRecordLimits(): array
    {
        return [
            'default' => [null, null, 'is_object', 'LIMIT 1'],
            'one row' => [1, null, 'is_object', 'LIMIT 1'],
            'one row with offset' => [1, 1, 'other', 'LIMIT 1, 1'],
            'zero rows' => [0, null, null, 'LIMIT 0'],
            'zero rows with offset' => [1, 0, null, 'LIMIT 1, 0'],
        ];
    }

    #[DataProvider('findRecordLimits')]
    public function testFindRecordPreservesExplicitLimit(?int $first, ?int $second, ?string $expectedId, string $expectedLimit): void
    {
        $record = QueryBoundaryRecord::findRecord(static function (QueryBuilder $query) use ($first, $second): void {
            $query->orderBy('id', 'ASC');
            if ($first !== null) {
                $query->limit($first, $second);
            }
        });

        $this->assertSame($expectedId, $record?->id);
        $this->assertCount(1, $this->client->queries);
        $this->assertStringEndsWith($expectedLimit, $this->client->queries[0]['sql']);
    }

    public static function multiRowFindRecordLimits(): array
    {
        return ['count only' => [2, null], 'offset and count' => [10, 2]];
    }

    #[DataProvider('multiRowFindRecordLimits')]
    public function testFindRecordRejectsMultipleRowsBeforeExecutingSql(int $first, ?int $second): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('findRecord() supports a LIMIT of at most one row');
        try {
            QueryBoundaryRecord::findRecord(static function (QueryBuilder $query) use ($first, $second): void {
                $query->limit($first, $second);
            });
        } finally {
            $this->assertSame([], $this->client->queries);
        }
    }

    public function testUnchangedUpdateDoesNotAppendThePrimaryKeyToTheHeldBuilder(): void
    {
        $entity = new QueryBoundaryRecord(['id' => 'trim']);
        $builder = $entity->queryLimit()->where('grp', 1)->orWhere('order', 6)->__getQueryBuilder();

        $this->assertTrue($entity->update());
        $this->assertSame([], $this->client->queries);
        $this->assertSame([1, 6], $builder->get($entity->tableName())->getLastBindParams());
    }

    public static function zeroKeys(): array { return [['integer', 0], ['string', '0']]; }

    #[DataProvider('zeroKeys')]
    public function testZeroPrimaryKeySupportsEntityUpdateAndDelete(string $type, int|string $key): void
    {
        $this->client->database->exec("INSERT INTO query_boundary VALUES ('0',0,0,0)");
        $class = $type === 'integer' ? IntegerPrimaryKeyRecord::class : QueryBoundaryRecord::class;
        $entity = new $class(['id' => $key, 'order' => 0]);
        $entity->order = 10;
        $this->assertTrue($entity->update());
        $this->assertSame(10, QueryBoundaryRecord::findRecord('0')->order);
        $this->assertSame(4, QueryBoundaryRecord::findRecord('is_object')->order);
        $this->assertTrue($entity->delete());
        $this->assertNull(QueryBoundaryRecord::findRecord('0'));
        $this->assertSame(3, (int)$this->client->database->query('SELECT COUNT(*) FROM query_boundary')->fetchColumn());
    }

    #[DataProvider('zeroKeys')]
    public function testFastDeleteAcceptsBothZeroRepresentations(string $type, int|string $key): void
    {
        $this->client->database->exec("INSERT INTO query_boundary VALUES ('0',0,0,0)");
        $this->assertSame(1, QueryBoundaryRecord::fastDelete($key));
        $this->assertNull(QueryBoundaryRecord::findRecord('0'));
        $this->assertSame(3, (int)$this->client->database->query('SELECT COUNT(*) FROM query_boundary')->fetchColumn());
    }

    public static function missingFastWriteConditions(): iterable
    {
        $conditions = [
            'empty array' => [[], 'WHERE condition'],
            'empty primary key' => ['', 'non-empty primary key'],
            'empty callback' => [static function (QueryBuilder $query): void {}, 'WHERE condition'],
            'only limit' => [static fn (QueryBuilder $query) => $query->limit(1), 'WHERE condition'],
            'only join' => [static fn (QueryBuilder $query) => $query->join('other', 'other.id = query_boundary.id'), 'WHERE condition'],
            'cleared conditions' => [static fn (QueryBuilder $query) => $query->where('id', 'trim')->reset(), 'WHERE condition'],
        ];
        foreach (['update', 'delete'] as $operation) {
            foreach ($conditions as $case => [$condition, $message]) {
                yield "$operation $case" => [$operation, $condition, $message];
            }
        }
    }

    #[DataProvider('missingFastWriteConditions')]
    public function testFastWritesRejectMissingConditionsBeforeExecutingSql(string $operation,
        array|string|callable $condition, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        try {
            if ($operation === 'update') {
                QueryBoundaryRecord::fastUpdate($condition, ['order' => 99]);
            } else {
                QueryBoundaryRecord::fastDelete($condition);
            }
        } finally {
            $this->assertSame([], $this->client->queries);
        }
    }

    public function testFastWritesUseExplicitRawAndGroupedWhereConditions(): void
    {
        $allRows = static fn (QueryBuilder $query) => $query->whereRaw('1 = 1');
        $this->assertSame(3, QueryBoundaryRecord::fastUpdate($allRows, ['order' => 99]));

        $oneRow = static fn (QueryBuilder $query) => $query->whereGroup(
            static fn (QueryBuilder $group) => $group->where('id', 'trim')
        );
        $this->assertSame(1, QueryBoundaryRecord::fastDelete($oneRow));
        $this->assertSame(['is_object', 'other'], array_column(QueryBoundaryRecord::findAll(returnAsArray: true), 'id'));
    }

    public static function missingKeys(): iterable
    {
        foreach (['update', 'delete'] as $operation) {
            foreach (['uninitialized', 'null', 'empty'] as $kind) {
                yield "$operation $kind" => [$operation, $kind];
            }
        }
    }

    #[DataProvider('missingKeys')]
    public function testMissingPrimaryKeysStillFailBeforeSql(string $operation, string $kind): void
    {
        $entity = $kind === 'uninitialized' ? new QueryBoundaryRecord() : new NullablePrimaryKeyRecord();
        if ($kind === 'empty') { $entity->id = ''; }
        $entity->order = 1;
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('without primary key value');
        try { $entity->$operation(); }
        finally { $this->assertSame([], $this->client->queries); }
    }

    public function testConvertedPrimaryKeySupportsUpdateAndDeleteWithItsDatabaseValue(): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => 'trim', 'order' => 6]);
        $key = $entity->id;
        $entity->order = 10;
        $this->assertTrue($entity->update());
        $this->assertSame([10, 'trim'], $this->client->queries[0]['parameters']);
        $this->assertSame($key, $entity->id);
        $this->assertSame(10, QueryBoundaryRecord::findRecord('trim')->order);
        $this->assertSame(4, QueryBoundaryRecord::findRecord('is_object')->order);
        $this->assertTrue($entity->delete());
        $this->assertSame(['trim'], $this->client->queries[array_key_last($this->client->queries)]['parameters']);
        $this->assertNull(QueryBoundaryRecord::findRecord('trim'));
    }

    public function testUpdateConvertsItsPrimaryKeyOnce(): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => 'trim', 'order' => 6]);
        $key = new class('trim') extends ConvertedKey {
            public int $conversions = 0;

            public function toValue(): string
            {
                $this->conversions++;
                return parent::toValue();
            }
        };
        $entity->id = $key;

        $this->assertTrue($entity->update());
        $this->assertSame(1, $key->conversions);
        $this->assertSame([], $this->client->queries);

        $entity->order = 10;
        $this->assertTrue($entity->update());
        $this->assertSame(2, $key->conversions);
        $this->assertSame([10, 'trim'], $this->client->queries[0]['parameters']);
    }

    public function testAnEqualReplacementKeyCanUpdateAndDeleteWithoutChangingTheKey(): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => 'trim', 'order' => 6]);
        $key = new ConvertedKey('trim');
        $entity->id = $key;
        $entity->order = 11;
        $this->assertTrue($entity->update());
        $this->assertSame([11, 'trim'], $this->client->queries[0]['parameters']);
        $this->assertSame($key, $entity->id);
        $entity->id = new ConvertedKey('trim');
        $this->assertTrue($entity->delete());
        $this->assertSame(['trim'], $this->client->queries[1]['parameters']);
        $this->assertSame(2, (int)$this->client->database->query('SELECT COUNT(*) FROM query_boundary')->fetchColumn());
    }

    public static function changedConvertedKeys(): iterable
    {
        foreach (['update', 'delete'] as $operation) {
            foreach (['replace', 'mutate'] as $change) {
                yield "$operation $change" => [$operation, $change];
            }
        }
    }

    #[DataProvider('changedConvertedKeys')]
    public function testChangedConvertedPrimaryKeysStillFailBeforeSql(string $operation, string $change): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => 'trim', 'order' => 6]);
        if ($change === 'replace') { $entity->id = new ConvertedKey('other'); }
        else { $entity->id->value = 'other'; }
        $entity->order = 12;
        // 主键未参与字段写入时，也必须校验数据库定位值没有变化。
        $entity->queryLimit()->fields(['order']);
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('Cannot change entity primary key: id');
        try { $entity->$operation(); }
        finally {
            $this->assertSame([], $this->client->queries);
            $this->assertSame(6, (int)$this->client->database->query("SELECT `order` FROM query_boundary WHERE id='trim'")->fetchColumn());
            $this->assertSame(8, (int)$this->client->database->query("SELECT `order` FROM query_boundary WHERE id='other'")->fetchColumn());
        }
    }

    public function testConvertedZeroKeyAndInsertedKeyKeepTheirComparisonBaseline(): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => '0', 'order' => 1]);
        $this->assertTrue($entity->insert());
        $entity->id = new ConvertedKey('0');
        $entity->order = 2;
        $this->assertTrue($entity->update());
        $this->assertSame(2, ConvertedKeyBoundaryRecord::findRecord('0')->order);
        $count = count($this->client->queries);
        $this->assertTrue($entity->update());
        $this->assertCount($count, $this->client->queries);
        $this->assertTrue($entity->delete());
        $this->assertNull(ConvertedKeyBoundaryRecord::findRecord('0'));
    }

    public function testConvertedKeysSupportLazyRelationsAndValueBasedCacheMatching(): void
    {
        $entity = new ConvertedKeyBoundaryRecord(['id' => 'trim', 'order' => 6]);
        $this->assertSame('trim', $entity->record()->id);
        $this->assertSame(['trim'], $this->client->queries[0]['parameters']);
        $entity->id = new ConvertedKey('trim');
        $this->assertSame('trim', $entity->record()->id);
        $this->assertCount(1, $this->client->queries);
        $this->assertSame('trim', $entity->records()->first()->id);
        $this->assertCount(2, $this->client->queries);
        $entity->id->value = 'other';
        $this->assertSame('other', $entity->record()->id);
        $this->assertCount(3, $this->client->queries);
    }

    public static function relationOutputs(): array { return [[false], [true]]; }

    #[DataProvider('relationOutputs')]
    public function testConvertedKeysSupportEntityAndArrayPreloading(bool $asArray): void
    {
        $owner = new ConvertedKeyBoundaryRecord();
        $owner->queryLimit()->fields(null, $asArray)->orderBy('id', 'ASC')->withRelations(['record', 'records']);
        $parents = $owner->all()->list();
        $this->assertCount(3, $this->client->queries);
        foreach ($parents as $parent) {
            if ($asArray) {
                $this->assertSame($parent['id'], $parent['record']['id']);
                $this->assertSame([$parent['id']], array_column($parent['records'], 'id'));
            } else {
                $parent->id = new ConvertedKey($parent->id->value);
                $this->assertSame($parent->id->value, $parent->record()->id);
                $this->assertSame($parent->id->value, $parent->records()->first()->id);
            }
        }
        $this->assertCount(3, $this->client->queries);
    }

    public static function aggregates(): array
    {
        return [['sum', 18.0], ['avg', 6.0], ['min', 4.0], ['max', 8.0]];
    }

    #[DataProvider('aggregates')]
    public function testAggregatesQuoteReservedAndQualifiedColumns(string $method, float $expected): void
    {
        $this->assertSame($expected, (new QueryBoundaryRecord())->$method('order'));
        $this->assertSame($expected, (new QueryBoundaryRecord())->$method('query_boundary.order'));
        $this->assertSame(['order' => $expected, 'query_boundary.order' => $expected],
            (new QueryBoundaryRecord())->$method(['order', 'query_boundary.order']));
    }

    public function testCountSupportsQualifiedColumnsAndKeepsTheOriginalKeys(): void
    {
        $this->assertSame(3, (new QueryBoundaryRecord())->count());
        $this->assertSame(3, (new QueryBoundaryRecord())->count('order'));
        $this->assertSame(2, (new QueryBoundaryRecord())->count('query_boundary.value'));
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->fields(['order', 'query_boundary.value']);
        $this->assertSame(['order' => 3, 'query_boundary.value' => 2], $entity->count());
    }

    public function testCountUsesColumnNamesWithoutGuessingSqlExpressions(): void
    {
        $entity = new QueryBoundaryRecord();
        $this->assertSame(3, $entity->count('`query_boundary`.`order`'));
        $this->expectException(PDOException::class);
        $entity->count('DISTINCT grp');
    }

    public function testJoinedAggregatesUseTheSpecifiedAliasAndPreserveBindings(): void
    {
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->join('query_boundary AS b', 'query_boundary.id = b.id', 'INNER')
            ->where('query_boundary.grp', 1)->fields(['query_boundary.id', 'b.value']);
        $this->assertSame(['query_boundary.id' => 2, 'b.value' => 2], $entity->count());
        $entity->queryLimit()->join('query_boundary AS b', 'query_boundary.id = b.id', 'INNER')->where('b.grp', 1);
        $this->assertSame(10.0, $entity->sum('b.order'));
        $this->assertSame([1], $this->client->queries[array_key_last($this->client->queries)]['parameters']);
    }

    public function testAggregationKeepsGroupingForceModeAndQueryCleanup(): void
    {
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->where('grp', 1);
        $this->assertSame(['order' => 10, 'grp' => 2], $entity->sum(['order', 'grp'], force: false));
        $this->assertSame(18.0, $entity->sum('order'));
        $this->assertSame(10.0, $entity->sum('order', 'grp'));
        $entity->queryLimit()->fields(['order', 'grp']);
        $this->assertSame(['order' => 2, 'grp' => 2], $entity->count(null, 'grp'));
        $entity->queryLimit()->where('id', 'missing');
        $this->assertSame(0.0, $entity->sum('order'));
        $this->assertSame(3, $entity->count());
    }

    public function testPageAndLimitCanTurnOffAnEarlierTotalCountRequest(): void
    {
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->orderBy('id', 'ASC')->page(1, true, 1)->page(2, false, 1);
        $page = $entity->all();
        $this->assertSame('other', $page->first()->id);
        $this->assertNull($page->totalCount());
        $this->assertStringEndsWith('LIMIT 1, 1', $this->client->queries[0]['sql']);

        $entity->queryLimit()->orderBy('id', 'ASC')->page(1, true, 1)->limit(2);
        $list = $entity->all();
        $this->assertCount(2, $list);
        $this->assertNull($list->totalCount());
        $this->assertStringEndsWith('LIMIT 2', $this->client->queries[1]['sql']);
        $this->assertCount(2, $this->client->queries);
    }

    public function testEmptyPageStillCountsMatchesWithoutOrderBindings(): void
    {
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->where('grp', 1)->page(3, true, 1)
            ->func(static fn (QueryBuilder $query) => $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', ['trim']));
        $page = $entity->all();

        $this->assertSame([], $page->list());
        $this->assertSame(2, $page->totalCount());
        $this->assertSame([[1, 'trim'], [1]], array_column($this->client->queries, 'parameters'));
        $this->assertStringNotContainsString('ORDER BY', $this->client->queries[1]['sql']);

        $entity->queryLimit()->where('grp', 99)->limit(1, true);
        $this->assertSame(0, $entity->all()->totalCount());
    }

    public function testCountKeepsJoinedSubqueryAndCountsGroupsBeforePaging(): void
    {
        $groups = QueryBuilder::subQuery('selected')->where('order', 4, '>=')
            ->groupBy('grp')->get('query_boundary', null, ['grp']);
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->fields(['query_boundary.grp'], true)->page(1, true, 1)
            ->func(static function (QueryBuilder $query) use ($groups): void {
                $query->join($groups, 'selected.grp = query_boundary.grp', 'INNER')
                    ->where('query_boundary.order', 9, '<')->groupBy('query_boundary.grp')
                    ->having('query_boundary.grp', 1, '>=')->orderBy('query_boundary.grp', 'ASC');
            });
        $page = $entity->all();

        $this->assertSame([['grp' => 1]], $page->list());
        $this->assertSame(2, $page->totalCount());
        $this->assertSame([[4, 9, 1], [4, 9, 1]], array_column($this->client->queries, 'parameters'));
    }

    public function testEntityListGetsTotalOnlyWhenRequested(): void
    {
        $entity = new QueryBoundaryRecord();
        $entity->queryLimit()->limit(1, true);
        $list = $entity->all();
        $this->assertSame(3, $list->totalCount());
        $this->assertCount(1, $list);
        $this->assertCount(2, $this->client->queries);
        $this->assertStringStartsWith('SELECT COUNT(*)', $this->client->queries[1]['sql']);

        $entity->queryLimit()->limit(1);
        $this->assertNull($entity->all()->totalCount());
        $this->assertCount(3, $this->client->queries);
    }
}

class QueryBoundaryRecord extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public string $id;
    #[Property] public ?float $value;
    #[Property] public int $order;
    #[Property] public int $grp;
    public function tableName(): string { return 'query_boundary'; }
}

class QueryBoundaryConnection extends Connection
{
    public array $queries = [];
    public function __construct(public PDO $database) { parent::__construct(new Config()); $this->connectionName = 'default'; }
    public function query(QueryBuilder $builder, ?float $timeout = null): bool|array
    {
        $sql = $builder->getLastPrepareQuery();
        $parameters = $builder->getLastBindParams();
        $this->queries[] = ['sql' => $sql, 'parameters' => $parameters];
        $statement = $this->database->prepare($sql); $statement->execute($parameters);
        $this->lastAffectRows = $statement->rowCount(); $this->lastInsertId = 0;
        return $statement->columnCount() > 0 ? $statement->fetchAll(PDO::FETCH_ASSOC) : true;
    }
}

class IntegerPrimaryKeyRecord extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public int $id;
    #[Property] public int $order;
    public function tableName(): string { return 'query_boundary'; }
}

class NullablePrimaryKeyRecord extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public ?string $id;
    #[Property] public int $order;
    public function tableName(): string { return 'query_boundary'; }
}

class ConvertedKeyBoundaryRecord extends AbstractEntity
{
    #[Property(convertObject: ConvertedKey::class)]
    #[PrimaryKey]
    public ?ConvertedKey $id;
    #[Property] public int $order;
    public function tableName(): string { return 'query_boundary'; }
    #[Relate(QueryBoundaryRecord::class, 'id', type: RelationType::One, cacheResult: true)]
    public function record() { return $this->relateOne(); }
    #[Relate(QueryBoundaryRecord::class, 'id', type: RelationType::Many, cacheResult: true)]
    public function records() { return $this->relateMany(); }
}
