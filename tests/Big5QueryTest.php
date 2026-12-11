<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\PrimaryKey;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Attributes\Relate;
use EasySwoole\FastDb\Attributes\RelationType;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Internal\RelationPlan;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\Mysqli\QueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Swoole\Coroutine;

final class Big5QueryTest extends TestCase
{
    private array $queries = [];
    private array $responses = [];
    private mixed $previousDb;

    protected function setUp(): void
    {
        $client = $this->createStub(Connection::class);
        $client->connectionName = 'default';
        $client->method('query')->willReturnCallback(function (QueryBuilder $query): array {
            $this->queries[] = [$query->getLastPrepareQuery(), $query->getLastBindParams()];
            return array_shift($this->responses);
        });
        $db = new FastDb();
        (new ReflectionProperty(FastDb::class, 'currentConnection'))->setValue($db,
            [Coroutine::getCid() => ['default' => $client]]);
        $singleton = new ReflectionProperty(FastDb::class, 'instance');
        $this->previousDb = $singleton->getValue();
        $singleton->setValue(null, $db);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(FastDb::class, 'currentConnection'))->setValue(FastDb::getInstance(), []);
        (new ReflectionProperty(FastDb::class, 'instance'))->setValue(null, $this->previousDb);
    }

    public function testChunkByIdUsesQualifiedBig5ColumnAndReadsIdFromTheRawPage(): void
    {
        $this->responses = [[['id' => 7]], []];
        $entity = new Big5Record();
        $entity->queryLimit()->__getQueryBuilder()->big5();
        $column = '`' . $entity->tableName() . '`.`id`';
        $ids = [];
        $count = $entity->chunkById(static function (Big5Record $row) use (&$ids): void {
            $ids[] = $row->id;
            $row->id = 99;
        }, 1, $column);

        $this->assertSame(1, $count);
        $this->assertSame([7], $ids);
        $this->assertCount(2, $this->queries);
        foreach ($this->queries as [$sql]) {
            $this->assertStringContainsString("ORDER BY $column ASC", $sql);
        }
        $this->assertStringContainsString("$column > ?", $this->queries[1][0]);
        $this->assertSame([7], $this->queries[1][1]);
    }

    public function testAggregatesUseBig5ForColumnsAndResultAliases(): void
    {
        $entity = new Big5Record();
        $table = $entity->tableName();
        $column = "$table.amount";
        $reference = "`$table`.`amount`";
        $this->responses = [[['count' => 2]], [[$column => 2]], [[$column => '12.50']]];

        $entity->queryLimit()->__getQueryBuilder()->big5();
        $this->assertSame(2, $entity->count($column));
        $entity->queryLimit()->fields([$column])->__getQueryBuilder()->big5();
        $this->assertSame([$column => 2], $entity->count());
        $entity->queryLimit()->__getQueryBuilder()->big5();
        $this->assertSame('12.50', $entity->sum($column, force: false));

        $this->assertStringContainsString("COUNT($reference) AS `count`", $this->queries[0][0]);
        $this->assertStringContainsString("COUNT($reference) AS `$column`", $this->queries[1][0]);
        $this->assertStringContainsString("SUM($reference) AS `$column`", $this->queries[2][0]);
    }

    public function testLazyAndPreloadedRelationsUseTheConfiguredBig5Target(): void
    {
        $this->responses = [[['id' => 7]], [['id' => 7]], []];
        $entity = new Big5Record(['id' => 7]);
        $this->assertSame(7, $entity->related()->first()->id);

        $entity->queryLimit()->withRelations(['related'])->__getQueryBuilder()->big5();
        $this->assertCount(0, $entity->all()->first()->related());
        $this->assertCount(3, $this->queries);
        $foreignKey = '`' . $entity->tableName() . '`.`id`';
        $this->assertStringContainsString("$foreignKey = ?", $this->queries[0][0]);
        $this->assertSame([7], $this->queries[0][1]);
        $this->assertStringContainsString("$foreignKey = ?", $this->queries[2][0]);
        $this->assertStringContainsString("$foreignKey IN", $this->queries[2][0]);
        $this->assertSame([7, 7], $this->queries[2][1]);
    }

    public function testRelationForeignKeyEscapesOnlyStandaloneBackticks(): void
    {
        $builder = (new QueryBuilder())->big5();
        $relation = new Relate(Big5Record::class, "fk\xA5\x60`key", RelationType::Many);
        $plan = new RelationPlan($relation, 'records AS r', $builder, null, true, 'default', 7);
        $lookup = $plan->buildLookup($builder);
        $this->assertStringContainsString("`r`.`fk\xA5\x60``key` = ?", $lookup->getLastPrepareQuery());
        $this->assertSame([7], $lookup->getLastBindParams());
    }
}

class Big5Record extends AbstractEntity
{
    #[PrimaryKey]
    #[Property]
    public int $id;

    // 0x60 是这个 Big5 字符的尾字节，按单字节转义会改变表名。
    public function tableName(): string { return "records_\xA5\x60"; }

    #[Relate(self::class, 'id', RelationType::Many, configure: 'configureRelation')]
    public function related() { return $this->relateMany(); }

    protected function configureRelation(QueryBuilder $query): void { $query->big5(); }
}
