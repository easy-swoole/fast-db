<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Convert\ConvertList;
use EasySwoole\FastDb\Attributes\AutoIncrement;
use EasySwoole\FastDb\Attributes\PrimaryKey;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Attributes\Relate;
use EasySwoole\FastDb\Attributes\RelationType;
use EasySwoole\FastDb\Beans\ListResult;
use EasySwoole\FastDb\Beans\Query;
use EasySwoole\FastDb\Config;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\Exception\TimeoutException;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Mysql\QueryResult;
use EasySwoole\FastDb\Mysql\TransactionRecycleAction;
use EasySwoole\FastDb\Tests\Model\ConvertedKey;
use EasySwoole\Mysqli\Exception\Exception;
use EasySwoole\Mysqli\Exception\TimeoutException as DriverTimeoutException;
use EasySwoole\Mysqli\Exception\TransactionLostException;
use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\Transaction\TransactionCompletionFlags;
use EasySwoole\Pool\Exception\PoolEmpty;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;
use Throwable;
use WeakReference;
use mysqli;

final class TransactionTest extends TestCase
{
    private FastDb $db;
    private mysqli $observer;
    private string $table;
    private ReflectionProperty $instance;
    private mixed $original;

    protected function setUp(): void
    {
        $this->instance = new ReflectionProperty(FastDb::class, 'instance');
        $this->original = $this->instance->getValue();
        $this->db = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
        $this->instance->setValue(null, $this->db);
        $this->observer = new mysqli(MYSQL_CONFIG['host'], MYSQL_CONFIG['user'], MYSQL_CONFIG['password'],
            MYSQL_CONFIG['database'], MYSQL_CONFIG['port']);
        $this->table = 'fastdb_tx_' . bin2hex(random_bytes(8));
        TransactionEntity::$table = $this->table;
        $this->observer->query("CREATE TABLE `{$this->table}` (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (1, 0)");
    }

    protected function tearDown(): void
    {
        try {
            $this->db->setOnQuery(static function (): void {});
            $this->db->recycleContext();
            $this->db->reset();
            $this->observer->query("DROP TABLE IF EXISTS `{$this->table}`");
            $this->observer->close();
        } finally {
            $this->instance->setValue(null, $this->original);
        }
    }

    private function write(int $value): void
    {
        $this->db->rawQuery("UPDATE `{$this->table}` SET value = {$value} WHERE id = 1");
    }

    private function value(): int
    {
        return (int) $this->observer->query("SELECT value FROM `{$this->table}` WHERE id = 1")->fetch_assoc()['value'];
    }

    public function testPartialEntityCannotWriteUsingTheDefaultPrimaryKey(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2, 20)");
        $owner = new PartialKeyMysqlEntity();
        $owner->queryLimit()->where('id', 1)->fields(['value']);
        $entity = $owner->all()->first();
        $this->assertSame(2, $entity->id);
        foreach (['update', 'delete', 'insert'] as $operation) {
            try {
                $entity->$operation();
                $this->fail('A partially loaded primary key cannot locate a write');
            } catch (RuntimeError $error) {
                $this->assertStringContainsString('without primary key value', $error->getMessage());
            }
        }
        $selection = static fn (QueryBuilder $query) => $query->fields(['value'])->where('id', 1);
        $owner->queryLimit()->where('id', 1)->hideFields('id');
        foreach ([$owner->all()->first(), PartialKeyMysqlEntity::findRecord($selection),
            PartialKeyMysqlEntity::findAll($selection)[0]] as $partial) {
            try {
                $partial->update();
                $this->fail('Expected the write to reject a missing row key');
            } catch (RuntimeError $error) {
                $this->assertStringContainsString('without primary key value', $error->getMessage());
            }
        }
        $entity->setData(['id' => 1], true);
        $entity->value = 5;
        $this->assertTrue($entity->update());
        $this->assertSame(5, $this->value());
        $this->assertSame(20, TransactionEntity::findRecord(2)->value);
    }

    public static function chunkMethods(): array { return [['chunk'], ['chunkById']]; }

    #[DataProvider('chunkMethods')]
    public function testChunkKeepsFirstQueryConnectionWhenCallbackSwitchesDatabase(string $method): void
    {
        $this->db->addDb(new Config(MYSQL_CONFIG), 'other');
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2, 20)");
        $this->db->rawQuery("CREATE TEMPORARY TABLE `{$this->table}` (id INT PRIMARY KEY, value INT)", connection: 'other');
        $this->db->rawQuery("INSERT INTO `{$this->table}` VALUES (2, 200), (3, 300)", connection: 'other');
        $owner = new TransactionEntity();
        $owner->queryLimit()->orderBy('id', 'ASC');
        $seen = [];
        $owner->$method(function (TransactionEntity $row) use (&$seen): void {
            $seen[$row->id] = $row->value;
            $this->db->selectConnection('other');
        }, 1);
        $this->assertSame([1 => 0, 2 => 20], $seen);
        $this->assertSame('other', $this->db->selectConnection());
    }

    public function testChunkKeepsTheFirstTableWhenCallbackChangesTheOwner(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2, 20)");
        $owner = new class extends PartialKeyMysqlEntity {
            public bool $changed = false;
            public function tableName(): string { return $this->changed ? 'table_does_not_exist' : parent::tableName(); }
        };
        $seen = [];
        $owner->chunkById(static function (PartialKeyMysqlEntity $row) use ($owner, &$seen): void {
            $seen[] = $row->id;
            $owner->changed = true;
        }, 1);
        $this->assertSame([1, 2], $seen);
    }

    public function testWriteReturnsTheRowsExposedToTheObserver(): void
    {
        $observer = function (QueryResult $result): void { $this->assertSame(1, $result->getAffectedRows()); };
        $entity = TransactionEntity::findRecord(1);
        $entity->setOnQuery($observer);
        $entity->value = 5;
        $this->assertTrue($entity->update());
        $this->assertFalse($entity->hasChange());
        $this->assertSame(5, $this->value());
        $this->assertSame(1, TransactionEntity::fastUpdate(1, ['value' => 6], onQuery: $observer));
        $this->assertSame(2, TransactionEntity::fastInsertAll([['id' => 2, 'value' => 1], ['id' => 3, 'value' => 2]],
            onQuery: $observer, batchSize: 1));
        $this->assertTrue($entity->delete());
        $this->assertSame(1, TransactionEntity::fastDelete(2, onQuery: $observer));
    }

    public function testTransactionObserversReadTheControlStatementResults(): void
    {
        $commands = [];
        $this->db->setOnQuery(function (QueryResult $result) use (&$commands): void {
            $sql = $result->getLastPrepareQuery();
            if (!preg_match('/^(START TRANSACTION|COMMIT|ROLLBACK)\b/', $sql, $match)) { return; }
            $commands[] = $match[1];
            $this->assertTrue($result->getResult());
            $this->assertSame($sql, $result->getLastQuery());
            $this->assertSame([], $result->getLastBindParams());
            $this->assertFalse(method_exists($result, 'setResult'));
        });

        $this->assertSame('committed', $this->db->transaction(function (): string {
            $this->write(4);
            return 'committed';
        }));
        $this->assertSame(4, $this->value());
        $this->assertTrue($this->db->begin());
        $this->write(5);
        $this->assertTrue($this->db->rollback());
        $this->assertSame(4, $this->value());
        $this->assertSame(['START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'ROLLBACK'], $commands);
    }

    public function testInitializedPoolRejectsReplacementAndKeepsRegisteredSnapshot(): void
    {
        $config = new Config(MYSQL_CONFIG);
        $this->db->addDb($config);
        $config->setDatabase('external_mutation');
        $this->db->rawQuery('SELECT 1');
        $this->db->getConfig()->setDatabase('lookup_mutation');
        try {
            $this->db->addDb(new Config(array_replace(MYSQL_CONFIG, ['database' => 'replacement'])));
            $this->fail('A configured pool cannot be replaced');
        } catch (RuntimeError $error) {
            $this->assertStringContainsString('after its pool has been created', $error->getMessage());
        }
        $this->assertSame(MYSQL_CONFIG['database'], $this->db->getConfig()->getDatabase());
        $this->db->recycleContext();
        $this->assertSame(MYSQL_CONFIG['database'], $this->db->rawQuery('SELECT DATABASE() AS db')->getResultOne()['db']);
    }

    public function testChunkByIdUsesExplicitQualifiedCursorAcrossJoinedPages(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2, 10), (3, 20)");
        $entity = new TransactionEntity();
        $entity->queryLimit()->join("{$this->table} AS joined", "joined.id = {$this->table}.id", 'INNER')
            ->fields(["{$this->table}.id", "{$this->table}.value"]);
        $seen = [];

        $delivered = $entity->chunkById(static function (TransactionEntity $row) use (&$seen): void {
            $seen[] = $row->id;
        }, chunkSize: 1, column: "{$this->table}.id");

        $this->assertSame(3, $delivered);
        $this->assertSame([1, 2, 3], $seen);
    }

    public function testMysqlConvertedAutoKeySupportsUpdatesAndDeletionAfterInsert(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id INT NOT NULL AUTO_INCREMENT");
        $entity = new ConvertedKeyMysqlEntity(['value'=>7]);
        $this->db->setOnQuery(function (QueryResult $result) use ($entity): void {
            if (!str_starts_with($result->getLastPrepareQuery() ?? '', 'INSERT')) { return; }
            $this->assertFalse(isset($entity->id));
            $this->assertSame(2, $result->getInsertId());
        });
        $this->assertTrue($entity->insert());
        $this->assertInstanceOf(ConvertedKey::class, $entity->id);
        $this->assertSame('2', $entity->id->value);
        $entity->value = 8;
        $this->assertTrue($entity->update());
        $this->assertSame(8, ConvertedKeyMysqlEntity::findRecord('2')->value);
        $entity->id = new ConvertedKey('2');
        $this->assertTrue($entity->delete());
        $this->assertNull(ConvertedKeyMysqlEntity::findRecord('2'));
        $this->assertSame(0, $this->value());
    }

    public function testInsertIdFromAnotherColumnDoesNotReplaceAnExplicitModelKey(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(64) NOT NULL,
            ADD COLUMN seq INT NOT NULL AUTO_INCREMENT UNIQUE");
        $entity = new TextKeyMysqlEntity(['id' => 'order-a', 'value' => 7]);
        $this->assertTrue($entity->insert());
        $this->assertSame('order-a', $entity->id);
        $entity->value = 8;
        $this->assertTrue($entity->update());
        $this->assertSame(8, TextKeyMysqlEntity::findRecord('order-a')->value);
    }

    public function testMysqlExplicitAutoIncrementBackfillsOnlyTheDeclaredField(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(64) NOT NULL DEFAULT 'db-key',
            ADD COLUMN seq INT NOT NULL AUTO_INCREMENT UNIQUE");
        $entity = new SecondaryAutoIncrementMysqlEntity(['value' => 7]);
        $entity->setOnQuery(function (QueryResult $result) use ($entity): void {
            $this->assertGreaterThan(0, $result->getInsertId());
            $this->assertFalse(isset($entity->seq));
            $this->assertFalse($entity->hasChange('seq'));
            $this->assertFalse(isset($entity->id));
        });

        $this->assertTrue($entity->insert());
        $stored = SecondaryAutoIncrementMysqlEntity::findRecord('db-key');
        $this->assertSame($stored->seq, $entity->seq);
        $this->assertSame('db-key', $stored->id);

        $explicit = new SecondaryAutoIncrementMysqlEntity(['id' => 'explicit', 'seq' => 20, 'value' => 9]);
        $this->assertTrue($explicit->insert());
        $this->assertSame('explicit', $explicit->id);
        $this->assertSame(20, $explicit->seq);
        $this->assertSame(20, SecondaryAutoIncrementMysqlEntity::findRecord('explicit')->seq);
        $this->assertFalse($explicit->hasChange());
        $explicit->value = 10;
        $this->assertTrue($explicit->update());
        $this->assertSame(10, SecondaryAutoIncrementMysqlEntity::findRecord('explicit')->value);
        $this->assertTrue($explicit->delete());
        $this->assertNull(SecondaryAutoIncrementMysqlEntity::findRecord('explicit'));
    }

    public function testChunkByIdDefaultsToAutoIncrementAndHonorsExplicitPrimaryKey(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(64) NOT NULL,
            ADD COLUMN seq INT NOT NULL AUTO_INCREMENT UNIQUE");
        $this->observer->query("UPDATE `{$this->table}` SET id = 'z-first'");
        $this->observer->query("INSERT INTO `{$this->table}` (id, value) VALUES ('a-second', 1)");
        $owner = new SecondaryAutoIncrementMysqlEntity();
        $seen = [];
        $visit = static function (SecondaryAutoIncrementMysqlEntity $row) use (&$seen): void { $seen[] = $row->id; };

        $this->assertSame(2, $owner->chunkById($visit, 1));
        $this->assertSame(['z-first', 'a-second'], $seen);
        $seen = [];
        $this->assertSame(2, $owner->chunkById($visit, 1, 'id'));
        $this->assertSame(['a-second', 'z-first'], $seen);
    }

    public static function stringPrimaryKeyModes(): array
    {
        $cases = [];
        foreach (['uuid'=>'550e8400-e29b-41d4-a716-446655440000', 'leading-zero'=>'01', 'zero'=>'0', 'numeric'=>'123'] as $name => $key) {
            foreach (['global','entity'] as $mode) { $cases[$name . '-' . $mode] = [$key,$mode]; }
        }
        return $cases;
    }

    #[DataProvider('stringPrimaryKeyModes')]
    public function testMysqlNonAutoStringKeySurvivesInsertUpdateAndDeletion(string $key, string $mode): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(64) NOT NULL");
        $entity = new TextKeyMysqlEntity(['id'=>$key,'value'=>7]);
        $inserts = $updates = 0;
        $observer = function (QueryResult $result) use ($entity,$key,&$inserts,&$updates): void {
            $sql = $result->getLastPrepareQuery() ?? '';
            if (str_starts_with($sql,'UPDATE')) { $updates++; return; }
            if (!str_starts_with($sql,'INSERT')) { return; }
            $inserts++;
            // 非自增 VARCHAR 主键没有生成 ID，公开回调中仍应保留调用方传入的字符串。
            $this->assertSame(0, $result->getInsertId());
            $this->assertSame(1, $result->getAffectedRows());
            $this->assertSame($key, $entity->id);
        };
        if ($mode === 'global') { $this->db->setOnQuery($observer); }
        else { $entity->setOnQuery($observer); }

        $this->assertTrue($entity->insert());
        $this->assertSame(1, $inserts);
        $this->assertSame($key, $entity->id);
        $stored = TextKeyMysqlEntity::findRecord($key);
        $this->assertSame($key, $stored->id);
        $this->assertSame(7, $stored->value);
        $this->assertTrue($entity->update());
        $this->assertSame(0, $updates);
        $entity->value = 9;
        $this->assertTrue($entity->update());
        $this->assertSame(1, $updates);
        $this->assertSame(9, TextKeyMysqlEntity::findRecord($key)->value);
        $this->assertTrue($entity->delete());
        $this->assertNull(TextKeyMysqlEntity::findRecord($key));
        $this->assertSame(0, $this->value(), 'The existing string key 1 must remain unchanged, including when the inserted key is 01.');
    }

    public static function scopedRelationModes(): array { return [[false],[true]]; }

    #[DataProvider('scopedRelationModes')]
    public function testMysqlPreloadUsesQueryLimitScopeAndKeepsCacheHits(bool $arrays): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` ADD COLUMN active INT NOT NULL DEFAULT 1");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2,1,1),(3,1,1),(4,2,1),(5,1,0)");
        $owner = new ScopedMysqlEntity();
        $owner->queryLimit()->where('id',2,'<=')->orderBy('id','ASC')->withRelations('children');
        if ($arrays) { $owner->queryLimit()->returnAsArray(); }
        $queries = [];
        $this->db->setOnQuery(static function (QueryResult $result) use (&$queries): void { $queries[] = $result; });
        $parents = $owner->all()->list();
        $this->assertCount(2, $parents);
        foreach ($parents as $index => $parent) {
            $expected = $index === 0 ? [2,3] : [4];
            if ($arrays) { $this->assertSame($expected, array_column($parent['children'],'id')); }
            else {
                for ($read = 0; $read < 2; $read++) {
                    $this->assertSame($expected, array_map(static fn($child) => $child->id, $parent->children()->list()));
                }
            }
        }
        $this->assertCount(2, $queries);
    }

    public function testMysqlChunkObserverReceivesEveryPage(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2,1),(3,2),(4,3),(5,4)");
        $entity = new TransactionEntity();
        $entity->queryLimit()->orderBy('id','ASC');
        $pages = 0;
        $entity->setOnQuery(static function (QueryResult $result) use (&$pages): void {
            $pages++;
        });
        $seen = [];
        $entity->chunk(static function (TransactionEntity $row) use (&$seen): void { $seen[] = $row->id; },2);
        $this->assertSame([1,2,3,4,5], $seen);
        $this->assertSame(3, $pages);
    }

    public static function cursorTotalModes(): array { return [[false], [true]]; }

    #[DataProvider('cursorTotalModes')]
    public function testMysqlCursorQuotesReservedFieldsAndKeepsOrBoundariesLocksAndTotals(bool $withTotal): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` ADD COLUMN `order` INT NOT NULL DEFAULT 10");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2,2,20),(3,3,30),(4,4,40),(5,5,50)");
        $pages = $totals = [];
        $this->db->setOnQuery(static function (QueryResult $result) use (&$pages, &$totals): void {
            if ($result->getRawSql() === 'SELECT FOUND_ROWS() as count') { $totals[] = $result->getResultOne()['count']; }
            $sql = $result->getLastPrepareQuery();
            if ($result->getRawSql() === null && $sql !== null && str_starts_with($sql, 'SELECT')) { $pages[] = $result; }
        });
        $seen = $entityEvents = [];
        $this->db->transaction(function () use ($withTotal, &$seen, &$entityEvents): void {
            $entity = new CursorMysqlEntity();
            $entity->setOnQuery(static function (QueryResult $result) use (&$entityEvents): void {
                $entityEvents[] = $result->getRawSql();
            });
            $entity->queryLimit()->where('value',0)->orWhere('id',4,'>=')->orderBy('id','DESC')
                ->page(99, $withTotal, 1)->selectForUpdate()->returnAsArray()->hideFields('order');
            $this->assertSame(3, $entity->chunkById(function (array $row) use (&$seen): void {
                $this->assertArrayNotHasKey('order', $row);
                $seen[] = $row['id'];
                if ($row['id'] === 4) { $this->assertSame(1, TransactionEntity::fastDelete(4)); }
            }, 2, 'order'));
        });
        $this->assertSame([1,4,5], $seen);
        $this->assertCount(2, $pages);
        $this->assertSame([null, null], $entityEvents);
        foreach ($pages as $page) {
            $sql = $page->getLastPrepareQuery();
            $this->assertStringContainsString('ORDER BY `order` ASC', $sql);
            $this->assertStringContainsString('FOR UPDATE', $sql);
        }
        $this->assertSame($withTotal ? [3, 1] : [], $totals);
    }

    public function testMysqlBulkWritesUseDriverValidationAndIndependentBatchColumns(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY value INT NOT NULL DEFAULT 0");
        $this->assertSame(3, TransactionEntity::fastInsertAll([
            ['id'=>2,'value'=>20], ['id'=>3,'value'=>30], ['id'=>4],
        ], batchSize: 2));
        $this->assertSame(0, TransactionEntity::findRecord(4)->value);
        $this->assertSame(5, TransactionEntity::fastUpsert([
            ['id'=>2,'value'=>21], ['id'=>3,'value'=>31], ['id'=>5,'value'=>50],
        ], ['value'], batchSize: 2));
        $rows = $this->observer->query("SELECT id,value FROM `{$this->table}` ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        $this->assertSame([0,21,31,0,50], array_map('intval', array_column($rows, 'value')));
    }

    public function testDeclaredRelationsShareProtectedConfigurationAcrossLazyAndPreloadedQueries(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2,1),(3,1),(4,2)");
        DeclaredMysqlEntity::$getterCalls = 0;
        $owner = new DeclaredMysqlEntity();
        $owner->queryLimit()->where('id', 2, '<=')->orderBy('id', 'ASC')->withRelations('children');
        $parents = $owner->all()->list();
        $this->assertSame(0, DeclaredMysqlEntity::$getterCalls);
        $this->assertSame([3], array_map(static fn($child) => $child->id, $parents[0]->children()->list()));
        $this->assertSame([4], array_map(static fn($child) => $child->id, $parents[1]->children()->list()));
        $lazy = new DeclaredMysqlEntity(['id'=>1,'value'=>0]);
        $this->assertSame([3], array_map(static fn($child) => $child->id, $lazy->children()->list()));
        $owner->queryLimit()->where('id',2,'<=')->orderBy('id','ASC')->returnAsArray()->withRelations('children');
        $rows = $owner->all()->list();
        $this->assertSame([3], array_column($rows[0]['children'],'id'));
        $this->assertSame([4], array_column($rows[1]['children'],'id'));
        $this->assertSame(3, DeclaredMysqlEntity::$getterCalls);
    }

    public function testConditionShortcutsPreserveTextKeysAndShareOperators(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(20) NOT NULL");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES ('01',10),('02',20),('a',30),('b',40),('a,b',50)");
        $rows = TextKeyMysqlEntity::findAll(['id' => [['01', '02', 'a'], 'IN']], returnAsArray: true);
        $ids = array_column($rows, 'id'); sort($ids);
        $this->assertSame(['01', '02', 'a'], $ids);
        $this->assertSame('a,b', TextKeyMysqlEntity::findRecord('a,b')->id);
        $this->assertSame(2, TextKeyMysqlEntity::fastUpdate(['id' => [['01', 'a'], 'IN'], 'value' => [5, '>']], ['value' => 99]));
        $this->assertSame(99, TextKeyMysqlEntity::findRecord('01')->value);
        $this->assertSame(0, TextKeyMysqlEntity::findRecord('1')->value);
        $this->assertSame(20, TextKeyMysqlEntity::findRecord('02')->value);
        $this->assertSame(2, TextKeyMysqlEntity::fastDelete(['id' => [['01', 'a'], 'IN']]));
        $this->assertSame([], TextKeyMysqlEntity::findAll(['id' => [['01', 'a'], 'IN']], returnAsArray: true));
        $this->assertSame(50, TextKeyMysqlEntity::findRecord('a,b')->value);
        $this->assertSame(2, TextKeyMysqlEntity::fastUpdate(['id' => [['02', 'b'], 'IN']], ['value' => 77]));
        $this->assertSame(77, TextKeyMysqlEntity::findRecord('02')->value);
        $this->assertSame(1, TextKeyMysqlEntity::fastDelete(['value' => [75, '>'], 'id' => '02']));
        $this->assertSame('b', TextKeyMysqlEntity::findRecord(['value' => [70, '>']])->id);
    }

    public function testFunctionNameKeysAndArrayCallbacksKeepMysqlWritesScoped(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(20) NOT NULL");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES ('is_object',10),('trim',20)");
        $this->assertSame('trim', TextKeyMysqlEntity::findRecord('trim')->id);
        $this->assertSame(1, TextKeyMysqlEntity::fastUpdate('is_object', ['value' => 30]));
        $this->assertSame(0, TextKeyMysqlEntity::fastUpdate('is_null', ['value' => 99]));
        $this->assertSame(0, TextKeyMysqlEntity::fastDelete('is_null'));
        $this->assertSame(0, TextKeyMysqlEntity::findRecord('1')->value);
        $this->assertSame(20, TextKeyMysqlEntity::findRecord('trim')->value);
        $filter = new class {
            public function onlyOriginal(QueryBuilder $query): void { $query->where('id', '1'); }
        };
        $this->assertSame(1, TextKeyMysqlEntity::fastUpdate($filter->onlyOriginal(...), ['value' => 7]));
        $this->assertSame(7, TextKeyMysqlEntity::findRecord('1')->value);
        $this->assertSame(30, TextKeyMysqlEntity::findRecord('is_object')->value);
        $this->assertSame(1, TextKeyMysqlEntity::fastDelete('is_object'));
        $this->assertCount(2, TextKeyMysqlEntity::findAll());
    }

    public function testMysqlAggregatesQuoteReservedColumnsAndQualifiedAliases(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` ADD COLUMN `order` INT NULL");
        $this->observer->query("UPDATE `{$this->table}` SET `order` = 10 WHERE id = 1");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2,5,20),(3,7,NULL)");
        $entity = new TransactionEntity();
        $qualified = $this->table . '.order';
        $this->assertSame(2, $entity->count('order'));
        $this->assertSame(2, $entity->count($qualified));
        $this->assertSame(3, $entity->count());
        $entity->queryLimit()->fields(['order', $qualified]);
        $this->assertSame(['order' => 2, $qualified => 2], $entity->count());
        foreach (['sum' => 30.0, 'avg' => 15.0, 'min' => 10.0, 'max' => 20.0] as $method => $expected) {
            $this->assertSame($expected, $entity->$method('order'));
            $this->assertSame($expected, $entity->$method($qualified));
            $this->assertSame(['order' => $expected, $qualified => $expected], $entity->$method(['order', $qualified]));
        }
        $entity->queryLimit()->join($this->table . ' AS b', $this->table . '.id = b.id', 'INNER')->where('b.id', 2);
        $this->assertSame(20.0, $entity->sum('b.order'));
    }

    public function testMysqlDecimalAggregatesKeepTheDriverValueWithoutForcingFloat(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` ADD COLUMN amount DECIMAL(35,2) NULL");
        $this->observer->query("UPDATE `{$this->table}` SET amount = 9007199254740993.01 WHERE id = 1");
        $this->observer->query("INSERT INTO `{$this->table}` (id, value, amount) VALUES (2,0,0.01)");

        $entity = new TransactionEntity();
        foreach (['sum', 'avg', 'min', 'max'] as $method) {
            $expression = strtoupper($method) . '(amount)';
            $original = $this->db->rawQuery("SELECT {$expression} AS amount FROM `{$this->table}`")->getResultOne()['amount'];
            $this->assertIsString($original);
            $this->assertSame($original, $entity->$method('amount', force: false));
            $this->assertSame($original, $entity->$method(['amount', 'id'], force: false)['amount']);
            $this->assertSame((float) $original, $entity->$method('amount'));
        }
    }

    public function testZeroPrimaryKeysSupportMysqlEntityAndFastDeletion(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (0,5)");
        $integer = TransactionEntity::findRecord(0);
        $this->assertSame(0, $integer->id);
        $integer->value = 6;
        $this->assertTrue($integer->update());
        $this->assertSame(6, TransactionEntity::findRecord(0)->value);
        $this->assertSame(0, $this->value());
        $this->assertTrue($integer->delete());
        $this->assertNull(TransactionEntity::findRecord(0));

        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(20) NOT NULL");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES ('0',7)");
        $string = TextKeyMysqlEntity::findRecord('0');
        $this->assertSame('0', $string->id);
        $string->value = 8;
        $this->assertTrue($string->update());
        $this->assertSame(8, TextKeyMysqlEntity::findRecord('0')->value);
        $this->assertTrue($string->delete());
        foreach ([0, '0'] as $key) {
            $this->observer->query("INSERT INTO `{$this->table}` VALUES ('0',9)");
            $this->assertSame(1, TextKeyMysqlEntity::fastDelete($key));
            $this->assertNull(TextKeyMysqlEntity::findRecord('0'));
        }
        $this->assertSame(0, $this->value());
    }

    public function testConvertedPrimaryKeyUsesTheMysqlValueAndRejectsActualChanges(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(20) NOT NULL");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES ('0',5),('uuid-a',10),('uuid-b',20)");
        $entity = ConvertedKeyMysqlEntity::findRecord('uuid-a');
        $entity->id = new ConvertedKey('uuid-a');
        $entity->value = 11;
        $this->assertTrue($entity->update());
        $this->assertSame(11, TextKeyMysqlEntity::findRecord('uuid-a')->value);
        foreach (['update', 'delete'] as $operation) {
            $entity->id->value = 'uuid-b';
            $entity->value = 12;
            try { $entity->$operation(); $this->fail('Changed primary key must be rejected'); }
            catch (RuntimeError $error) {
                $this->assertSame('Cannot change entity primary key: id', $error->getMessage());
            }
            $this->assertSame(11, TextKeyMysqlEntity::findRecord('uuid-a')->value);
            $this->assertSame(20, TextKeyMysqlEntity::findRecord('uuid-b')->value);
            $entity->id = new ConvertedKey('uuid-a');
        }
        $this->assertTrue($entity->delete());
        $this->assertNull(TextKeyMysqlEntity::findRecord('uuid-a'));
        $zero = ConvertedKeyMysqlEntity::findRecord('0');
        $zero->value = 6;
        $this->assertTrue($zero->update());
        $this->assertSame(6, TextKeyMysqlEntity::findRecord('0')->value);
        $this->assertTrue($zero->delete());
    }

    public function testConvertedKeysSupportMysqlLazyAndPreloadedRelations(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` MODIFY id VARCHAR(20) NOT NULL");
        $this->observer->query("INSERT INTO `{$this->table}` VALUES ('uuid-a',10),('uuid-b',20)");
        $entity = ConvertedKeyMysqlEntity::findRecord('uuid-a');
        $this->assertSame('uuid-a', $entity->record()->id);
        $entity->id = new ConvertedKey('uuid-a');
        $this->assertSame('uuid-a', $entity->record()->id);
        $this->assertSame('uuid-a', $entity->records()->first()->id);
        foreach ([false, true] as $asArray) {
            $queries = 0;
            $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
            $owner = new ConvertedKeyMysqlEntity();
            $owner->queryLimit()->fields(null, $asArray)->orderBy('id', 'ASC')->withRelations(['record', 'records']);
            $parents = $owner->all()->list();
            $this->assertCount(3, $parents);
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
            $this->assertSame(3, $queries);
        }
    }

    public function testMysqlJsonEncodingFailureDoesNotReplaceStoredText(): void
    {
        $this->observer->query("ALTER TABLE `{$this->table}` ADD COLUMN items TEXT NULL");
        $this->observer->query("UPDATE `{$this->table}` SET items='[1]' WHERE id=1");
        $entity = EncodingMysqlEntity::findRecord(1);
        $entity->items->append(NAN);
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        try { $entity->update(); $this->fail('Invalid JSON must fail before SQL'); }
        catch (JsonException) {}
        $this->assertSame(0, $queries);
        $this->assertSame('[1]', $this->observer->query("SELECT items FROM `{$this->table}` WHERE id=1")->fetch_assoc()['items']);
        $this->assertTrue(is_nan($entity->items->toArray()[1]));
        $entity->setData(['items' => '[2]']);
        EncodingMysqlList::$encodes = 0;
        $this->assertTrue($entity->update());
        $this->assertSame(1, EncodingMysqlList::$encodes);
        $this->assertSame(1, $queries);
        $this->assertSame('[2]', $this->observer->query("SELECT items FROM `{$this->table}` WHERE id=1")->fetch_assoc()['items']);
    }

    public function testPoolStatusTracksBorrowAndRecycleWithoutExecutingExtraSql(): void
    {
        $this->db->addDb(new Config(array_replace(MYSQL_CONFIG, ['minObjectNum' => 0, 'maxObjectNum' => 2])))
            ->addDb(new Config(MYSQL_CONFIG), 'other')->configureQueryStack(true);
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        $this->db->selectConnection('other');
        $this->assertFalse($this->db->getPoolStatus()['initialized']);
        $this->assertSame([], (new ReflectionProperty(FastDb::class, 'pools'))->getValue($this->db));

        $result = $this->db->rawQuery('SELECT 17 AS marker', connection: 'default');
        $stack = $this->db->getQueryStack();
        for ($read = 0; $read < 2; $read++) {
            $status = $this->db->getPoolStatus();
            $this->assertTrue($status['initialized']);
            $this->assertSame(1, $status['createdNum']);
            $this->assertSame(0, $status['idleNum']);
            $this->assertSame(1, $status['busyNum']);
            $this->assertSame(2, $status['maxObjectNum']);
            $this->assertIsFloat($status['loadAverageTime']);
        }
        $this->assertSame('other', $this->db->selectConnection());
        $this->assertFalse($this->db->getPoolStatus('other')['initialized']);
        $this->assertSame($stack, $this->db->getQueryStack());
        $this->assertSame(1, $queries);
        $this->assertSame(['marker' => 17], $result->getResultOne());

        $this->db->recycleContext();
        $status = $this->db->getPoolStatus();
        $this->assertSame(1, $status['createdNum']);
        $this->assertSame(1, $status['idleNum']);
        $this->assertSame(0, $status['busyNum']);
        $this->assertNull($this->db->getQueryStack());
        $this->assertSame(1, $queries);
    }

    public function testPoolStatusReadsPrewarmedAndResetPoolsWithoutRecreatingConnections(): void
    {
        $this->db->addDb(new Config(array_replace(MYSQL_CONFIG, ['minObjectNum' => 1, 'maxObjectNum' => 2])));
        $this->assertFalse($this->db->getPoolStatus()['initialized']);
        $this->db->preConnect();
        $this->assertSame([
            'initialized' => true, 'minObjectNum' => 1, 'maxObjectNum' => 2,
            'createdNum' => 1, 'idleNum' => 1, 'busyNum' => 0, 'loadAverageTime' => 0.0,
        ], $this->db->getPoolStatus());

        $this->db->reset();
        // reset() 保留池对象；读取零状态不能因 minObjectNum=1 而再次建连。
        $this->assertSame([
            'initialized' => true, 'minObjectNum' => 1, 'maxObjectNum' => 2,
            'createdNum' => 0, 'idleNum' => 0, 'busyNum' => 0, 'loadAverageTime' => 0.0,
        ], $this->db->getPoolStatus());
    }

    public function testDefaultRecycleRollsBackTheSessionAndClearsDiagnostics(): void
    {
        $this->db->configureQueryStack(true);
        $this->db->begin();
        $this->write(1);
        $client = $this->db->currentConnection();
        $this->assertNotNull($this->db->getQueryStack());
        $this->db->recycleContext();
        $this->assertNull($this->db->currentConnection());
        $this->assertNull($this->db->getQueryStack());
        $this->assertFalse($client->isInTransaction());
        $this->assertSame(0, $this->value());
        $this->assertTrue($this->db->begin());
        $this->write(2);
        $this->assertTrue($this->db->commit());
        $this->assertSame(2, $this->value());
    }

    public static function recycleActions(): array
    {
        return array_map(static fn (TransactionRecycleAction $action) => [$action], TransactionRecycleAction::cases());
    }

    #[DataProvider('recycleActions')]
    public function testPoolAppliesItsTransactionRecycleAction(TransactionRecycleAction $action): void
    {
        $config = new Config(MYSQL_CONFIG);
        $config->setTransactionRecycleAction($action);
        $config->setMaxObjectNum(1);
        $this->db->addDb($config);
        $this->db->begin();
        $this->write(7);
        $client = $this->db->currentConnection();
        $this->assertSame($action, $client->transactionRecycleAction);
        $this->assertSame(0, $this->value());

        $this->db->recycleContext();

        $this->assertNull($this->db->currentConnection());
        $this->assertSame($action === TransactionRecycleAction::None, $client->isInTransaction());
        $this->assertSame($action === TransactionRecycleAction::Commit ? 7 : 0, $this->value());
        // 池大小为一，验证再次借到同一连接时的会话和未提交数据。
        $row = $this->db->rawQuery("SELECT value FROM {$this->table} WHERE id=1")->getResultOne();
        $this->assertSame($client, $this->db->currentConnection());
        $this->assertSame($action === TransactionRecycleAction::Rollback ? 0 : 7, $row['value']);
        if ($action === TransactionRecycleAction::None) {
            $this->assertTrue($this->db->rollback());
            $this->assertSame(0, $this->value());
        }
    }

    #[DataProvider('recycleActions')]
    public function testInvokeAppliesTheRecycleActionWhilePreservingTheBusinessError(TransactionRecycleAction $action): void
    {
        $config = new Config(MYSQL_CONFIG);
        $config->setTransactionRecycleAction($action);
        $config->setMaxObjectNum(1);
        $this->db->addDb($config);
        $failure = new RuntimeException('business failed');
        $returnedClient = null;
        try {
            $this->db->invoke(function (Connection $client) use ($failure, &$returnedClient): void {
                $returnedClient = $client;
                $this->db->begin($client);
                $this->write(9);
                throw $failure;
            });
            $this->fail('Expected the business error');
        } catch (RuntimeException $error) {
            $this->assertSame($failure, $error);
        }
        $this->assertNull($this->db->currentConnection());
        $this->assertSame($action === TransactionRecycleAction::Commit ? 9 : 0, $this->value());
        $this->assertSame($action === TransactionRecycleAction::None, $returnedClient->isInTransaction());
        if ($action === TransactionRecycleAction::None) {
            $this->db->rawQuery('SELECT 1');
            $this->assertSame($returnedClient, $this->db->currentConnection());
            $this->assertTrue($this->db->rollback());
        }
    }

    public function testInsertIdSnapshotSurvivesSqlInGlobalLogCallback(): void
    {
        $this->db->rawQuery("ALTER TABLE `{$this->table}` MODIFY id INT NOT NULL AUTO_INCREMENT");
        $nested = false;
        $this->db->setOnQuery(function () use (&$nested): void {
            if (!$nested) {
                $nested = true;
                $this->db->rawQuery("INSERT INTO `{$this->table}` (value) VALUES (9)");
            }
        });
        $entity = new TransactionEntity(['value' => 7]);
        $this->assertTrue($entity->insert());
        $this->assertSame(2, $entity->id);
        $this->assertSame(3, (int) $this->db->currentConnection()->getLastInsertId());
        $this->assertSame(7, (int) $this->observer->query("SELECT value FROM `{$this->table}` WHERE id=2")->fetch_assoc()['value']);
    }

    public function testUpdateResultAndBaselineStayOnOriginatingConnection(): void
    {
        $this->db->addDb(new Config(MYSQL_CONFIG), 'other');
        $this->db->begin();
        $origin = $this->db->currentConnection();
        $nested = false;
        $this->db->setOnQuery(function () use (&$nested): void {
            if (!$nested) {
                $nested = true;
                // 覆盖原连接的查询元数据，再切换到另一连接。
                $this->db->rawQuery("UPDATE `{$this->table}` SET value=0 WHERE id=-1");
                $this->db->selectConnection('other');
                $this->db->rawQuery('SELECT 1');
            }
        });
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $entity->value = 7;
        $this->assertTrue($entity->update());
        $this->assertSame('other', $this->db->selectConnection());
        $this->assertNotSame($origin, $this->db->currentConnection());
        $this->db->setOnQuery(static function (): void {});
        $this->db->selectConnection('default');
        $this->assertSame($origin, $this->db->currentConnection());
        $this->db->rollback();
        $this->assertSame(0, $this->value());
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        $this->assertTrue($entity->update());
        $this->assertSame(0, $queries);
        $this->assertSame(7, $entity->value);
        $this->assertSame(0, $this->value());
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 7;
        $this->assertTrue($reloaded->update());
        $this->assertSame(7, $this->value());
    }

    public function testCoroutineExitReturnsTheDatabaseSessionAfterBusinessError(): void
    {
        $db = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
        $weak = $message = null;
        $finished = new Channel(1);
        try {
            Coroutine::create(function () use ($db, &$weak, &$message, $finished): void {
                // 退出通知最后执行，观察者读到结果时会话已归还并回滚未提交写入。
                Coroutine::defer(static fn() => $finished->push(true));
                try {
                    $db->begin();
                    $result = $db->rawQuery("UPDATE `{$this->table}` SET value=7 WHERE id=1");
                    $weak = WeakReference::create($result);
                    unset($result);
                    throw new RuntimeException('business failure');
                } catch (Throwable $error) { $message = $error->getMessage(); }
            });
            $this->assertTrue($finished->pop(5));
            $this->assertSame('business failure', $message);
            $this->assertSame(0, $this->value());
            $this->assertNull($weak->get());
            $this->assertNull($db->currentConnection());
            $this->assertNull($db->getQueryStack());
            $db->begin();
            $db->rawQuery("UPDATE `{$this->table}` SET value=9 WHERE id=1");
            $db->rollback();
            $this->assertSame(0, $this->value());
        } finally { $db->recycleContext(); $db->reset(); }
    }

    public function testChangedPrimaryKeyCannotUpdateAnotherRow(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES(2, 5)");
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $entity->id = 2;
        $entity->value = 9;
        try { $entity->update(); $this->fail('Expected primary key guard'); }
        catch (RuntimeError $error) {
            $this->assertStringContainsString('primary key', $error->getMessage());
        }
        $this->assertSame(0, $this->value());
        $this->assertSame(5, (int) $this->observer->query("SELECT value FROM `{$this->table}` WHERE id=2")->fetch_assoc()['value']);
    }

    public function testRollbackInsideLoggerDoesNotChangeTheSuccessfulUpdateResultOrBaseline(): void
    {
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $this->db->begin(); $entity->value = 7; $once = false;
        $this->db->setOnQuery(function ($result) use (&$once): void {
            if (!$once && str_starts_with($result->getLastPrepareQuery() ?? '', 'UPDATE')) {
                $once = true; $this->db->rollback();
            }
        });
        $this->assertTrue($entity->update());
        $this->assertSame(0, $this->value());
        $this->assertSame(7, $entity->value);
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        $this->assertTrue($entity->update());
        $this->assertSame(0, $queries);
        $this->assertSame(0, $this->value());
        // 回滚后的数据库状态由业务重新加载，再应用待写入值。
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 7;
        $this->assertTrue($reloaded->update());
        $this->assertSame(7, $this->value());
    }

    public function testPaginationCountsAnEmptyPageOnTheSameSession(): void
    {
        $this->observer->query("INSERT INTO " . $this->table . " VALUES(2,0),(3,0)");
        $events = [];
        $this->db->setOnQuery(function (QueryResult $result) use (&$events): void {
            $events[] = [$result->getRawSql(), $this->db->currentConnection()];
        });
        $entity = new TransactionEntity();
        $entity->queryLimit()->page(4, true, 1)->orderBy('id');
        $list = $entity->all();
        $this->assertCount(0, $list);
        $this->assertSame(3, $list->totalCount());
        $this->assertCount(2, $events);
        $this->assertSame(null, $events[0][0]);
        $this->assertSame('SELECT FOUND_ROWS() as count', $events[1][0]);
        $this->assertInstanceOf(Connection::class, $events[0][1]);
        $this->assertSame($events[0][1], $events[1][1]);
    }

    public function testRawTransactionIsRolledBackWhenTheSessionIsReturned(): void
    {
        $this->db->rawQuery('START TRANSACTION');
        $this->write(7);
        $client = $this->db->currentConnection();
        $this->assertTrue($client->isInTransaction());
        $this->db->recycleContext();
        $this->assertFalse($client->isInTransaction());
        $this->assertNull($this->db->currentConnection());
        $this->db->begin(); $this->db->rollback();
        $this->assertSame(0, $this->value());
    }

    public function testCommentedRawRollbackKeepsTheEntityBaselineUntilBusinessReloads(): void
    {
        $this->db->begin();
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $entity->value = 7; $this->assertTrue($entity->update());
        $this->db->rawQuery('/* trace */ ROLLBACK AND CHAIN');
        $this->assertTrue($this->db->isInTransaction());
        $this->assertTrue($entity->update());
        $this->db->commit();
        $this->assertSame(0, $this->value());
        $this->assertSame(7, $entity->value);
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 7;
        $this->assertTrue($reloaded->update());
        $this->assertSame(7, $this->value());
    }

    public function testInsertIgnoresSerializationHiddenFields(): void
    {
        $entity = new TransactionEntity(['id' => 2, 'value' => 7]);
        $entity->queryLimit()->hideFields(['value']);
        $this->assertTrue($entity->insert());
        $this->assertArrayNotHasKey('value', $entity->toArray());
        $this->assertSame(7, (int) $this->observer->query("SELECT value FROM `{$this->table}` WHERE id=2")->fetch_assoc()['value']);
    }

    public static function transactionOperations(): array
    {
        return [
            'begin callback' => ['begin', 'START TRANSACTION', true, 0],
            'commit callback' => ['commit', 'COMMIT AND NO CHAIN NO RELEASE', false, 1],
            'rollback callback' => ['rollback', 'ROLLBACK AND NO CHAIN NO RELEASE', false, 0],
        ];
    }

    #[DataProvider('transactionOperations')]
    public function testCallbackExceptionKeepsActualTransactionState(string $operation, string $sql, bool $active, int $value): void
    {
        if($operation !== 'begin'){
            $this->db->begin();
            $this->write(1);
        }
        $this->db->setOnQuery(static function (QueryResult $result) use ($sql): void {
            if($result->getRawSql() === $sql){
                throw new RuntimeException('transaction logger error');
            }
        });
        try {
            $this->db->{$operation}();
            $this->fail('Expected the logger exception');
        } catch (RuntimeException $error) {
            $this->assertSame('transaction logger error', $error->getMessage());
        }
        $this->assertSame($active, $this->db->isInTransaction());
        $this->assertSame($value, $this->value());
        $this->db->setOnQuery(static function (): void {});
        if($active){
            $this->write(2);
            $this->assertTrue($this->db->rollback());
        }
        $this->assertTrue($this->db->begin());
        $this->write(3);
        $this->assertTrue($this->db->rollback());
        $this->assertSame($value, $this->value());
    }

    public function testInvokePreservesExistingTransaction(): void
    {
        $this->db->begin();
        $connection = $this->db->currentConnection();
        $this->write(1);
        $this->assertSame('result', $this->db->invoke(static fn () => 'result'));
        $this->assertSame($connection, $this->db->currentConnection());
        $this->assertTrue($this->db->isInTransaction());
        $this->assertTrue($this->db->commit());
        $this->assertSame(1, $this->value());
    }

    public function testNestedInvokeBusinessExceptionRollsBackAllWrites(): void
    {
        try {
            $this->db->invoke(function ($outer): void {
                $this->db->begin();
                $this->write(1);
                $this->db->invoke(function ($inner) use ($outer): void {
                    $this->assertSame($outer, $inner);
                });
                $this->write(2);
                throw new RuntimeException('outer error');
            });
            $this->fail('Expected business exception');
        } catch (RuntimeException $error) {
            $this->assertSame('outer error', $error->getMessage());
        }
        $this->assertNull($this->db->currentConnection());
        $this->assertSame(0, $this->value());
    }

    public function testNestedInvokeCanCommitOuterTransaction(): void
    {
        $this->db->invoke(function (): void {
            $this->db->begin();
            $this->db->invoke(function (): void { $this->write(1); });
            $this->write(2);
            $this->assertTrue($this->db->commit());
        });
        $this->assertNull($this->db->currentConnection());
        $this->assertSame(2, $this->value());
    }

    public function testIndependentManagersDoNotCommitOrRollbackEachOther(): void
    {
        $other = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
        try {
            $this->db->begin();
            $this->write(1);
            $other->begin();
            $this->assertTrue($other->isInTransaction());
            $this->assertTrue($other->rollback());
            $this->assertFalse($other->isInTransaction());
            $this->assertTrue($this->db->isInTransaction());
            $this->assertSame(0, $this->value());
            $this->assertTrue($this->db->rollback());
            $other->begin();
            $other->rawQuery("UPDATE `{$this->table}` SET value = 2 WHERE id = 1");
            $this->assertTrue($other->commit());
            $this->assertFalse($other->isInTransaction());
            $this->assertSame(2, $this->value());
        } finally {
            $other->recycleContext();
            $other->reset();
        }
    }

    public static function rollbackModes(): array
    {
        return ['explicit' => ['rollback'], 'recycle' => ['recycleContext'], 'invoke exception' => ['invoke']];
    }

    #[DataProvider('rollbackModes')]
    public function testRollbackRequiresBusinessReloadBeforeRetryingSuccessfulWrites(string $mode): void
    {
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $updates = function () use ($entity): void {
            $this->db->begin();
            $entity->value = 1;
            $this->assertTrue($entity->update());
            $entity->value = 2;
            $this->assertTrue($entity->update());
        };
        if($mode === 'invoke'){
            $this->db->recycleContext();
            try {
                $this->db->invoke(static function () use ($updates): void {
                    $updates();
                    throw new RuntimeException('business error');
                });
            } catch (RuntimeException $error) {
                $this->assertSame('business error', $error->getMessage());
            }
        } else {
            $updates();
            if($mode === 'recycleContext'){
                $this->db->recycleContext();
            }else{
                $this->db->{$mode}();
            }
        }
        $this->assertSame(0, $this->value());
        $this->assertSame(2, $entity->value);
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        $this->assertTrue($entity->update());
        $this->assertSame(0, $queries);
        $this->assertSame(0, $this->value());
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 2;
        $this->assertTrue($reloaded->update());
        $this->assertSame(2, $this->value());
    }

    public function testCommitAndRollbackLeaveTheLatestSuccessfulComparisonBaseline(): void
    {
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $this->db->begin();
        $entity->value = 1;
        $this->assertTrue($entity->update());
        $this->db->commit();
        $this->db->begin();
        $entity->value = 2;
        $this->assertTrue($entity->update());
        $this->db->rollback();
        $this->assertFalse($entity->hasChange());
        $this->assertSame([], $entity->getChanges());
        $queries = 0;
        $this->db->setOnQuery(static function () use (&$queries): void { $queries++; });
        $this->assertSame(2, $entity->value);
        $this->assertTrue($entity->update());
        $this->assertSame(0, $queries);
        $this->assertSame(1, $this->value());
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 2;
        $this->assertTrue($reloaded->hasChange('value'));
        $this->assertSame(['value'=>2], $reloaded->getChanges());
        $this->assertTrue($reloaded->update());
        $this->assertSame(2, $this->value());
    }

    public function testSqlExceptionCanBeRolledBack(): void
    {
        $this->db->begin();
        $this->write(1);
        try {
            $this->db->rawQuery('SELECT fastdb_missing_tx_column');
            $this->fail('Expected SQL error');
        } catch (Exception $error) {
            $this->assertStringContainsString('fastdb_missing_tx_column', $error->getMessage());
        }
        $this->assertTrue($this->db->rollback());
        $this->assertFalse($this->db->isInTransaction());
        $this->assertSame(0, $this->value());
    }

    public static function cancelledQueries(): iterable
    {
        foreach ([false, true] as $throwException) {
            $cancellation = $throwException ? 'exception' : 'default';
            foreach ([false, true] as $prepared) {
                $protocol = $prepared ? 'prepared' : 'raw';
                yield "$cancellation/$protocol/query" => [$throwException, $prepared, 'query', TransactionRecycleAction::Rollback];
                foreach (TransactionRecycleAction::cases() as $action) {
                    yield "$cancellation/$protocol/manual/$action->value" => [$throwException, $prepared, 'manual', $action];
                }
            }
            foreach (['transaction', 'invoke'] as $entry) {
                yield "$cancellation/raw/$entry" => [$throwException, false, $entry, TransactionRecycleAction::Rollback];
            }
        }
    }

    #[DataProvider('cancelledQueries')]
    public function testCancelledQueryDiscardsTheSessionAndKeepsLaterResponsesAligned(
        bool $throwException, bool $prepared, string $entry, TransactionRecycleAction $action
    ): void {
        if ($throwException && !class_exists(CanceledException::class)) {
            $this->markTestSkipped('Exception-mode cancellation requires Swoole 6.1 or newer');
        }
        $config = new Config(array_replace(MYSQL_CONFIG, ['minObjectNum' => 0, 'maxObjectNum' => 1, 'intervalCheckTime' => 0]));
        $config->setTransactionRecycleAction($action);
        $this->db->addDb($config)->configureQueryStack(true);
        $ready = new Channel(1);
        $finished = new Channel(1);
        $client = $queryError = $caughtError = null;
        $connectedAfterError = $lostAfterError = $busyAfterError = null;
        $inTransaction = $entry === 'manual' || $entry === 'transaction';
        $cid = Coroutine::create(function () use ($ready, $finished, $entry, $prepared, $inTransaction,
            &$client, &$queryError, &$caughtError, &$connectedAfterError, &$lostAfterError, &$busyAfterError): void {
            // 最先登记、最后通知，主协程收到通知时 FastDb 的退出清理已执行。
            Coroutine::defer(static fn () => $finished->push(true));
            $query = function () use ($ready, $entry, $prepared, $inTransaction, &$client,
                &$queryError, &$connectedAfterError, &$lostAfterError, &$busyAfterError): void {
                $serverId = $this->db->rawQuery('SELECT CONNECTION_ID() AS id')->getResultOne()['id'];
                $client = $this->db->currentConnection();
                if ($inTransaction) {
                    if ($entry === 'manual') { $this->db->begin(); }
                    $this->write(7);
                }
                $ready->push((int) $serverId);
                try {
                    if ($prepared) {
                        $this->db->query((new QueryBuilder())->raw('SELECT SLEEP(?) AS old_response', [2]));
                    } elseif ($entry === 'invoke') {
                        $client->rawQuery('SELECT SLEEP(2) AS old_response');
                    } else {
                        $this->db->rawQuery('SELECT SLEEP(2) AS old_response');
                    }
                } catch (Throwable $error) {
                    // 在 invoke()/协程退出归还之前，确认是驱动主动使会话失效。
                    $queryError = $error;
                    $connectedAfterError = $client->mysqlClient()->isConnected();
                    $lostAfterError = $client->mysqlClient()->isTransactionLost();
                    $busyAfterError = $client->mysqlClient()->isBusy();
                    throw $error;
                }
            };
            try {
                if ($entry === 'transaction') { $this->db->transaction($query); }
                elseif ($entry === 'invoke') { $this->db->invoke($query); }
                else { $query(); }
            } catch (Throwable $error) { $caughtError = $error; }
        });

        try {
            $serverId = $ready->pop(5);
            $this->assertIsInt($serverId);
            // 等服务端确认正在执行目标 SQL，避免取消到握手或 Channel::push()。
            $executing = false;
            $deadline = microtime(true) + 3;
            do {
                foreach ($this->observer->query('SHOW FULL PROCESSLIST') as $process) {
                    if ((int) $process['Id'] === $serverId && str_contains($process['Info'] ?? '', 'SLEEP(')) {
                        $executing = true;
                        break;
                    }
                }
                if (!$executing) { Coroutine::sleep(0.01); }
            } while (!$executing && microtime(true) < $deadline);
            $this->assertTrue($executing, 'The target SQL must be running before cancellation');
            $this->assertTrue(Coroutine::cancel($cid, $throwException));
            $this->assertTrue($finished->pop(5));

            $this->assertInstanceOf($throwException ? CanceledException::class : Exception::class, $caughtError);
            $this->assertSame($queryError, $caughtError);
            $this->assertFalse($connectedAfterError);
            $this->assertSame($inTransaction, $lostAfterError);
            $this->assertFalse($busyAfterError);
            $this->assertNull($client->mysqlClient());
            foreach (['currentConnection', 'selectConnection', 'contextCleanupRegistered'] as $property) {
                $contexts = (new ReflectionProperty(FastDb::class, $property))->getValue($this->db);
                $this->assertArrayNotHasKey($cid, $contexts);
            }
            $diagnostics = (new ReflectionProperty(FastDb::class, 'diagnostics'))->getValue($this->db);
            $this->assertNull($diagnostics->stack($cid));

            // 池容量为一；能再次借用且换了实际会话，证明坏连接已归还并淘汰。
            $this->assertNotSame($serverId, $this->assertCancellationFollowUpQueries());
            $this->assertNotSame($client, $this->db->currentConnection());
            $this->assertFalse($this->db->isInTransaction());
            if ($inTransaction) {
                // 等旧会话释放行锁后读取，确认写入确实回滚，而非仅对观察者不可见。
                $row = $this->db->rawQuery("SELECT value FROM `{$this->table}` WHERE id=1 FOR UPDATE")->getResultOne();
                $this->assertSame(0, (int) $row['value']);
            }
            $this->assertSame(0, $this->value());
        } finally {
            if (Coroutine::exists($cid)) {
                Coroutine::cancel($cid, $throwException);
                $finished->pop(5);
            }
        }
    }

    public static function cancelledBusinessWaits(): iterable
    {
        foreach ([false, true] as $throwException) {
            $cancellation = $throwException ? 'exception' : 'default';
            yield "$cancellation/no transaction" => [$throwException, null];
            foreach (TransactionRecycleAction::cases() as $action) {
                yield "$cancellation/$action->value" => [$throwException, $action];
            }
        }
    }

    #[DataProvider('cancelledBusinessWaits')]
    public function testCancellationDuringBusinessWaitKeepsTheHealthySessionAndAppliesRecycleAction(
        bool $throwException, ?TransactionRecycleAction $action
    ): void {
        if ($throwException && !class_exists(CanceledException::class)) {
            $this->markTestSkipped('Exception-mode cancellation requires Swoole 6.1 or newer');
        }
        $config = new Config(array_replace(MYSQL_CONFIG, ['minObjectNum' => 0, 'maxObjectNum' => 1, 'intervalCheckTime' => 0]));
        if ($action !== null) { $config->setTransactionRecycleAction($action); }
        $this->db->addDb($config);
        $ready = new Channel(1);
        $finished = new Channel(1);
        $client = $caughtError = $sleepResult = null;
        $continued = false;
        $cid = Coroutine::create(function () use ($ready, $finished, $action, &$client, &$caughtError, &$sleepResult, &$continued): void {
            Coroutine::defer(static fn () => $finished->push(true));
            try {
                $serverId = $this->db->rawQuery('SELECT CONNECTION_ID() AS id')->getResultOne()['id'];
                $client = $this->db->currentConnection();
                if ($action !== null) { $this->db->begin(); $this->write(7); }
                $ready->push((int) $serverId);
                $sleepResult = Coroutine::sleep(2);
                $continued = true;
            } catch (Throwable $error) { $caughtError = $error; }
        });
        try {
            $serverId = $ready->pop(5);
            $this->assertIsInt($serverId);
            // 让子协程离开 ready->push() 并进入业务等待，再取消该等待。
            Coroutine::sleep(0.01);
            $this->assertTrue(Coroutine::cancel($cid, $throwException));
            $this->assertTrue($finished->pop(5));
            $this->assertSame(!$throwException, $continued);
            if ($throwException) { $this->assertInstanceOf(CanceledException::class, $caughtError); }
            else { $this->assertNull($caughtError); $this->assertFalse($sleepResult); }
            $this->assertTrue($client->mysqlClient()->isConnected());
            $this->assertFalse($client->mysqlClient()->isTransactionLost());
            $contexts = (new ReflectionProperty(FastDb::class, 'currentConnection'))->getValue($this->db);
            $this->assertArrayNotHasKey($cid, $contexts);
            $this->assertSame($action === TransactionRecycleAction::Commit ? 7 : 0, $this->value());

            $this->assertSame($serverId, $this->assertCancellationFollowUpQueries());
            $this->assertSame($client, $this->db->currentConnection());
            $this->assertSame($action === TransactionRecycleAction::None, $this->db->isInTransaction());
            if ($action === TransactionRecycleAction::None) {
                $row = $this->db->rawQuery("SELECT value FROM `{$this->table}` WHERE id=1")->getResultOne();
                $this->assertSame(7, (int) $row['value']);
                $this->assertTrue($this->db->rollback());
                $this->assertSame(0, $this->value());
            }
        } finally {
            if (Coroutine::exists($cid)) {
                Coroutine::cancel($cid, $throwException);
                $finished->pop(5);
            }
        }
    }

    /** 使用不同绑定值连续交替两种协议，避免只检查“没有抛异常”而漏掉响应串位。 */
    private function assertCancellationFollowUpQueries(): int
    {
        $serverId = null;
        for ($marker = 900; $marker < 903; $marker++) {
            $raw = $this->db->rawQuery("SELECT $marker AS marker, CONNECTION_ID() AS id")->getResultOne();
            $this->assertIsArray($raw);
            $this->assertSame(['marker', 'id'], array_keys($raw));
            $this->assertSame($marker, (int) $raw['marker']);
            $serverId ??= (int) $raw['id'];
            $this->assertSame($serverId, (int) $raw['id']);
            $prepared = $this->db->query((new QueryBuilder())->raw('SELECT ? AS marker, CONNECTION_ID() AS id', [$marker + 100]))->getResultOne();
            $this->assertIsArray($prepared);
            $this->assertSame(['marker', 'id'], array_keys($prepared));
            $this->assertSame($marker + 100, (int) $prepared['marker']);
            $this->assertSame($serverId, (int) $prepared['id']);
        }
        return $serverId;
    }

    public function testRealQueryTimeoutRequiresRecyclingBeforeAnotherBorrow(): void
    {
        foreach (['raw', 'prepared'] as $mode) {
            $this->db->rawQuery('SELECT 1'); // 开始计时前先获取并建立连接。
            $client = $this->db->currentConnection();
            $started = microtime(true);
            try {
                if ($mode === 'raw') {
                    $this->db->rawQuery('SELECT SLEEP(1)', 0.05);
                } else {
                    $query = new QueryBuilder();
                    $query->raw('SELECT SLEEP(?)', [1]);
                    $this->db->query($query, 0.05);
                }
                $this->fail('Expected query timeout');
            } catch (TimeoutException $error) {
                $this->assertLessThan(0.5, microtime(true) - $started);
                $this->assertFalse($client->mysqlClient()->isConnected());
                $this->assertInstanceOf(DriverTimeoutException::class, $error->getPrevious());
                $this->assertSame($error->getPrevious()->getCode(), $error->getCode());
                $this->assertSame($mode === 'raw' ? 'SELECT SLEEP(1)' : 'SELECT SLEEP(?)', $error->getRawSql());
                $this->assertSame($error->getPrevious()->getMessage(), $error->getMessage());
                $this->assertSame('SELECT SLEEP(1)', $error->getLastQuery());
                if ($mode === 'raw') {
                    $this->assertSame('SELECT SLEEP(1)', $error->getLastPrepareQuery());
                    $this->assertSame([], $error->getLastBindParams());
                } else {
                    $this->assertSame([1], $error->getLastBindParams());
                    $query->raw('SELECT 2');
                    $this->assertSame('SELECT SLEEP(?)', $error->getLastPrepareQuery());
                }
            }
            try {
                $this->db->rawQuery('SELECT 1 AS value');
                $this->fail('A held, disconnected session must not reconnect');
            } catch (Exception $error) {
                $this->assertStringContainsString('connection is not open', $error->getMessage());
            }
            $this->db->recycleContext();
            $this->assertSame(1, $this->db->rawQuery('SELECT 1 AS value')->getResultOne()['value']);
            $this->assertNotSame($client, $this->db->currentConnection());
        }
    }

    public function testTimeoutInTransactionBlocksFurtherWritesAndRecycleIsClean(): void
    {
        $this->db->configureQueryStack(true);
        $this->db->begin();
        $entity = new TransactionEntity(['id' => 1, 'value' => 0]);
        $entity->value = 1;
        $this->assertTrue($entity->update());
        $client = $this->db->currentConnection();
        try {
            $this->db->rawQuery('SELECT SLEEP(1)', 0.05);
            $this->fail('Expected timeout');
        } catch (TimeoutException $error) {
            $firstFailure = $error;
            $firstSnapshot = $this->db->getQueryStack(-1);
            $this->assertSame($firstFailure, $firstSnapshot->exception);
            $this->assertSame('SELECT SLEEP(1)', $firstSnapshot->getLastPrepareQuery());
            $this->assertTrue($client->mysqlClient()->isTransactionLost());
        }
        try {
            $this->write(2);
            $this->fail('Lost transaction must not reconnect and write');
        } catch (TransactionLostException $error) {
            $this->assertSame(0, $error->getCode());
            $lostAt = $error->getLostAt();
            $this->assertNotNull($lostAt);
            $this->assertSame(DriverTimeoutException::class, $error->getCauseClass());
            $this->assertSame($firstFailure->getCode(), $error->getCauseCode());
            $this->assertSame($firstFailure->getMessage(), $error->getCauseMessage());
            $this->assertNull($error->getPrevious());
        }
        foreach (['commit', 'rollback'] as $operation) {
            try {
                $this->db->$operation();
                $this->fail('A lost connection must not report transaction completion');
            } catch (TransactionLostException $error) {
                $this->assertSame(0, $error->getCode());
                $this->assertSame($lostAt, $error->getLostAt());
                $this->assertSame(DriverTimeoutException::class, $error->getCauseClass());
                $this->assertSame($firstFailure->getCode(), $error->getCauseCode());
                $this->assertSame($firstFailure->getMessage(), $error->getCauseMessage());
            }
        }
        $this->db->recycleContext();
        $this->assertNull($client->mysqlClient());
        $this->assertNull($this->db->getQueryStack());
        $this->assertSame($firstFailure, $firstSnapshot->exception);
        $this->assertSame('SELECT SLEEP(1)', $firstSnapshot->getLastPrepareQuery());
        $this->assertTrue($this->db->begin());
        $this->assertNotSame($client, $this->db->currentConnection());
        $this->write(3); // 等待服务端释放已断开会话持有的行锁。
        $this->assertTrue($this->db->rollback());
        $this->assertSame(0, $this->value());
        $this->assertTrue($entity->update());
        $this->assertSame(0, $this->value());
        $reloaded = TransactionEntity::findRecord(1);
        $reloaded->value = 1;
        $this->assertTrue($reloaded->update());
        $this->assertSame(1, $this->value());
    }

    public static function disconnectedTransactionEntries(): array
    {
        return [['manual'], ['callback SQL'], ['callback commit']];
    }

    #[DataProvider('disconnectedTransactionEntries')]
    public function testDisconnectRequiresExplicitRecycleAndKeepsItsFirstCause(string $entry): void
    {
        $this->db->addDb(new Config(array_replace(MYSQL_CONFIG, ['minObjectNum' => 0, 'maxObjectNum' => 1])))
            ->configureQueryStack(true);
        $failures = [];
        $this->db->setOnQuery(static function (QueryResult $result) use (&$failures): void {
            if ($result->getException() !== null) { $failures[] = $result; }
        });
        $client = $serverId = null;
        $work = function () use ($entry, &$client, &$serverId): void {
            $this->write(7);
            $serverId = (int) $this->db->rawQuery('SELECT CONNECTION_ID() AS id')->getResultOne()['id'];
            $client = $this->db->currentConnection();
            // 只断开本用例刚借出的会话，验证非超时的真实断连路径。
            $this->observer->query('KILL CONNECTION ' . $serverId);
            if ($entry !== 'callback commit') {
                $this->db->rawQuery('SELECT 42 AS disconnected_statement', 1.0);
            }
        };
        try {
            if ($entry === 'manual') {
                $this->db->begin();
                $work();
                $this->db->commit();
            } else {
                $this->db->transaction($work);
            }
            $this->fail('Expected the original disconnection error');
        } catch (Exception $error) {
            $original = $error;
            $this->assertNotInstanceOf(DriverTimeoutException::class, $error);
            $this->assertNotInstanceOf(TransactionLostException::class, $error);
            $this->assertSame($error, $failures[0]->getException());
        }

        $this->assertCount(1, $failures, 'Owned transactions must not add rollback after the session is lost');
        $firstSql = $entry === 'callback commit' ? 'COMMIT AND NO CHAIN NO RELEASE' : 'SELECT 42 AS disconnected_statement';
        $this->assertSame($firstSql, $failures[0]->getLastPrepareQuery());
        $this->assertSame([], $failures[0]->getLastBindParams());
        $snapshot = $this->db->getQueryStack(-1);
        $this->assertSame($original, $snapshot->exception);
        $this->assertSame($client, $this->db->currentConnection());
        $this->assertFalse($client->mysqlClient()->isConnected());
        $this->assertTrue($client->mysqlClient()->isTransactionLost());
        $lostAt = null;
        foreach (['query', 'commit', 'rollback'] as $operation) {
            try {
                if ($operation === 'query') { $this->db->rawQuery('SELECT 88 AS must_not_run'); }
                else { $this->db->$operation(); }
                $this->fail('A lost transaction cannot silently continue on another session');
            } catch (TransactionLostException $error) {
                $this->assertNotNull($error->getLostAt());
                $lostAt ??= $error->getLostAt();
                $this->assertSame($lostAt, $error->getLostAt());
                $this->assertSame($original::class, $error->getCauseClass());
                $this->assertSame($original->getCode(), $error->getCauseCode());
                $this->assertSame($original->getMessage(), $error->getCauseMessage());
                $this->assertNull($error->getPrevious());
            }
            $this->assertSame($client, $this->db->currentConnection());
        }
        $this->db->recycleContext();
        $this->assertNull($this->db->currentConnection());
        $this->assertNull($client->mysqlClient());
        $this->assertNull($this->db->getQueryStack());
        // 清理会移除查询栈，事先保存的只读日志对象仍描述首次失败。
        $this->assertSame($original, $snapshot->exception);
        $this->assertSame($firstSql, $snapshot->getLastPrepareQuery());
        $row = $this->db->rawQuery('SELECT 99 AS marker, CONNECTION_ID() AS id')->getResultOne();
        $this->assertSame(99, (int) $row['marker']);
        $this->assertNotSame($serverId, (int) $row['id']);
        $this->assertNotSame($client, $this->db->currentConnection());
        $this->assertFalse($this->db->isInTransaction());
        $this->assertSame(1, $this->db->getPoolStatus()['createdNum']);
        $stored = $this->db->rawQuery("SELECT value FROM `{$this->table}` WHERE id=1 FOR UPDATE")->getResultOne();
        $this->assertSame(0, (int) $stored['value']);
        $this->assertSame(0, $this->value());
    }

    public function testDiscardingAnActiveSessionRollsBackItsUncommittedWrite(): void
    {
        $this->assertTrue($this->db->begin());
        $this->write(7);
        $connection = $this->db->currentConnection();
        $connection->gc();
        $this->assertNull($connection->mysqlClient());

        // 独立连接更新同一行，等待 MySQL 释放旧会话的锁，再验证未提交值已经撤销。
        $this->observer->query('SET SESSION innodb_lock_wait_timeout = 2');
        $this->observer->query("UPDATE `{$this->table}` SET value = value + 1 WHERE id = 1");
        $this->assertSame(1, $this->value());
    }

    public function testChainAndReleaseFlagsAgainstRealServer(): void
    {
        // 容量为 1 时，旧对象必须退出池登记，回调才能借到新连接。
        $this->db->addDb(new Config(array_replace(MYSQL_CONFIG, ['maxObjectNum' => 1])));
        $flags = TransactionCompletionFlags::ChainNoRelease;
        $this->db->begin();
        $this->write(1);
        $this->assertTrue($this->db->commit(null, $flags, 1.0));
        $this->assertTrue($this->db->isInTransaction());
        $this->assertTrue($this->db->currentConnection()->mysqlClient()->inTransaction());
        $this->assertSame(1, $this->value());
        $this->write(2);
        $this->assertTrue($this->db->rollback(null, $flags, 1.0));
        $this->assertTrue($this->db->isInTransaction());
        $this->assertSame(1, $this->value());
        $this->db->rollback();
        foreach (['commit', 'rollback'] as $operation) {
            $this->db->rawQuery('SET SESSION completion_type = 2');
            $this->db->begin();
            $this->write(3);
            $client = $this->db->currentConnection();
            $oldSession = $this->db->rawQuery('SELECT CONNECTION_ID() AS id')->getResultOne()['id'];
            $newSession = null;
            $this->db->setOnQuery(function (QueryResult $result) use (&$newSession): void {
                if (!str_ends_with($result->getRawSql() ?? '', ' RELEASE')) { return; }
                $this->assertNull($this->db->currentConnection());
                $newSession = $this->db->rawQuery('SELECT CONNECTION_ID() AS id')->getResultOne()['id'];
            });
            $this->assertTrue($this->db->$operation($client, TransactionCompletionFlags::NoChainRelease, 1.0));
            $this->assertNull($client->mysqlClient());
            $this->assertFalse($client->isInTransaction());
            $this->assertNotSame($client, $this->db->currentConnection());
            $this->assertNotNull($newSession);
            $this->assertNotSame($oldSession, $newSession);
            $this->assertSame(3, $this->value());
        }
    }

    public function testClientTimeoutDuringRowLockWaitRollsBackPendingWrites(): void
    {
        $this->db->begin();
        $this->write(1);
        $other = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
        try {
            $other->begin();
            $started = microtime(true);
            try {
                $other->rawQuery("UPDATE `{$this->table}` SET value = 2 WHERE id = 1", 0.05);
                $this->fail('Expected lock wait client timeout');
            } catch (TimeoutException $error) {
                $this->assertLessThan(0.5, microtime(true) - $started);
                $this->assertTrue($other->currentConnection()->mysqlClient()->isTransactionLost());
            }
            $other->recycleContext();
            $this->db->rollback();
            // 通过锁竞争等待服务端处理关闭的会话。
            $this->db->begin();
            $this->write(0);
            $this->db->commit();
            $this->assertSame(0, $this->value());
        } finally {
            $other->recycleContext();
            $other->reset();
        }
    }

    public function testRealDeadlockRestoresFastDbTransactionState(): void
    {
        $this->observer->query("INSERT INTO `{$this->table}` VALUES (2, 0)");
        $ready = new Channel(2);
        $go = new Channel(2);
        $done = new Channel(2);
        foreach ([[1, 2, 10], [2, 1, 20]] as [$first, $second, $value]) {
            Coroutine::create(function () use ($ready, $go, $done, $first, $second, $value): void {
                $db = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
                $result = [];
                try {
                    $db->begin();
                    $db->rawQuery("UPDATE `{$this->table}` SET value = {$value} WHERE id = {$first}");
                    $ready->push(true);
                    $go->pop(5.0);
                    $db->rawQuery("UPDATE `{$this->table}` SET value = {$value} WHERE id = {$second}", 3.0);
                    $db->commit();
                    $result = ['code' => 0, 'active' => $db->isInTransaction(), 'value' => $value];
                } catch (Throwable $error) {
                    $result = ['code' => $error->getCode(), 'active' => $db->isInTransaction(), 'value' => $value];
                } finally {
                    $db->recycleContext();
                    $db->reset();
                    $done->push($result);
                }
            });
        }
        $this->assertTrue($ready->pop(5.0));
        $this->assertTrue($ready->pop(5.0));
        $go->push(true); $go->push(true);
        $results = [$done->pop(5.0), $done->pop(5.0)];
        $codes = array_column($results, 'code'); sort($codes);
        $this->assertSame([0, 1213], $codes);
        foreach ($results as $result) {
            $this->assertFalse($result['active']);
            if ($result['code'] === 0) {
                $rows = $this->observer->query("SELECT value FROM `{$this->table}` ORDER BY id")->fetch_all(MYSQLI_ASSOC);
                $this->assertSame([$result['value'], $result['value']], array_map(static fn($row) => (int) $row['value'], $rows));
            }
        }
    }


    public function testPoolExhaustionHonorsAcquisitionTimeoutAndRecovers(): void
    {
        $db = (new FastDb())->addDb(new Config(array_replace(MYSQL_CONFIG,
            ['minObjectNum' => 0, 'maxObjectNum' => 1, 'getObjectTimeout' => 0.05])));
        $ready = new Channel(1);
        $release = new Channel(1);
        $done = new Channel(1);
        Coroutine::create(function () use ($db, $ready, $release, $done): void {
            try {
                $db->rawQuery('SELECT 1');
                $ready->push(true);
                $release->pop(3.0);
            } finally { $db->recycleContext(); $done->push(true); }
        });
        try {
            $this->assertTrue($ready->pop(3.0));
            $started = microtime(true);
            try {
                $db->rawQuery('SELECT 1');
                $this->fail('Expected exhausted pool');
            } catch (PoolEmpty) {
                $this->assertGreaterThanOrEqual(0.03, microtime(true) - $started);
                $this->assertLessThan(0.5, microtime(true) - $started);
            }
        } finally {
            $release->push(true);
            $this->assertTrue($done->pop(3.0));
        }
        try {
            $this->assertSame(1, $db->rawQuery('SELECT 1 AS value')->getResultOne()['value']);
        } finally { $db->recycleContext(); $db->reset(); }
    }

    public function testServerLockWaitTimeoutKeepsTransactionAvailableForRollback(): void
    {
        $this->db->begin();
        $this->write(1);
        $other = (new FastDb())->addDb(new Config(MYSQL_CONFIG));
        try {
            $other->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');
            $other->begin();
            $started = microtime(true);
            try {
                $other->rawQuery("UPDATE `{$this->table}` SET value = 2 WHERE id = 1", 2.0);
                $this->fail('Expected server lock wait timeout');
            } catch (Exception $error) {
                $this->assertSame(1205, $error->getCode());
                $this->assertGreaterThan(0.8, microtime(true) - $started);
                $this->assertLessThan(2.0, microtime(true) - $started);
                $this->assertTrue($other->isInTransaction());
                $this->assertTrue($other->currentConnection()->mysqlClient()->isConnected());
            }
            $this->assertTrue($other->rollback());
            $this->db->rollback();
            $this->assertSame(0, $this->value());
        } finally { $other->recycleContext(); $other->reset(); }
    }

    public function testTransactionCommandTimeoutAgainstRealServerThroughDelayedProxy(): void
    {
        foreach (['begin', 'commit', 'rollback'] as $operation) {
            $this->observer->query("UPDATE `{$this->table}` SET value = 0");
            $listener = new Socket(AF_INET, SOCK_STREAM, IPPROTO_IP);
            $this->assertTrue($listener->bind('127.0.0.1', 0));
            $this->assertTrue($listener->listen());
            $port = $listener->getsockname()['port'];
            $finished = new Channel(1);
            Coroutine::create(function () use ($listener, $finished, $operation): void {
                $peer = null; $upstream = null;
                $readerDone = new Channel(1);
                $delay = false;
                try {
                    $peer = $listener->accept(3.0);
                    $listener->close();
                    $upstream = new Socket(AF_INET, SOCK_STREAM, IPPROTO_IP);
                    if (!$upstream->connect(MYSQL_CONFIG['host'], MYSQL_CONFIG['port'], 3.0)) {
                        throw new RuntimeException('Proxy upstream connection failed');
                    }
                    Coroutine::create(function () use ($peer, $upstream, &$delay, $readerDone): void {
                        try {
                            while (($data = $upstream->recv(65536, 3.0)) !== false && $data !== '') {
                                if ($delay) { $delay = false; Coroutine::sleep(0.2); }
                                if ($peer->sendAll($data, 1.0) === false) { break; }
                            }
                        } finally { $readerDone->push(true); }
                    });
                    while (($header = $peer->recvAll(4, 3.0)) !== false && strlen($header) === 4) {
                        $length = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
                        $payload = $peer->recvAll($length, 3.0);
                        if ($payload === false || strlen($payload) !== $length) { break; }
                        $prefix = $operation === 'begin' ? 'START TRANSACTION' : strtoupper($operation);
                        if (str_starts_with($payload, "\x03" . $prefix)) { $delay = true; }
                        if ($upstream->sendAll($header . $payload, 1.0) === false) { break; }
                    }
                    $upstream->close();
                    $readerDone->pop(3.0);
                } finally {
                    $peer?->close(); $upstream?->close();
                    if (!$listener->isClosed()) { $listener->close(); }
                    $finished->push(true);
                }
            });
            $db = (new FastDb())->addDb(new Config(array_replace(MYSQL_CONFIG,
                ['host' => '127.0.0.1', 'port' => $port, 'minObjectNum' => 0])));
            $loggedFailure = null;
            $observerFailure = new RuntimeException('timeout logger failed');
            $db->configureQueryStack(true)->setOnQuery(static function (QueryResult $result) use (&$loggedFailure, $observerFailure): void {
                if ($result->getException() !== null) {
                    $loggedFailure = $result;
                    throw $observerFailure;
                }
            });
            try {
                $db->rawQuery('SELECT 1');
                if ($operation !== 'begin') {
                    $db->begin();
                    $db->rawQuery("UPDATE `{$this->table}` SET value = 1 WHERE id = 1");
                }
                $started = microtime(true);
                try {
                    $db->$operation(timeout: 0.05);
                    $this->fail('Expected transaction command timeout');
                } catch (RuntimeException $callbackError) {
                    $this->assertSame($observerFailure, $callbackError);
                    $error = $loggedFailure->getException();
                    $this->assertInstanceOf(TimeoutException::class, $error);
                    $this->assertGreaterThanOrEqual(0.03, microtime(true) - $started);
                    $this->assertLessThan(0.15, microtime(true) - $started);
                    $this->assertFalse($db->currentConnection()->mysqlClient()->isConnected());
                    $this->assertSame($operation === 'begin' ? 'START TRANSACTION' : strtoupper($operation) . ' AND NO CHAIN NO RELEASE', $error->getRawSql());
                    $this->assertSame($error, $db->getQueryStack(-1)->exception);
                    $this->assertSame($error->getRawSql(), $loggedFailure->getRawSql());
                    $this->assertNull($loggedFailure->getResult());
                    $this->assertSame($error->getRawSql(), $db->getQueryStack(-1)->rawQuery);
                }
                $db->recycleContext();
                $this->assertTrue($finished->pop(3.0));
                // 命令转发后才延迟响应，因此服务端可能已经成功执行 COMMIT。
                $this->assertSame($operation === 'commit' ? 1 : 0, $this->value());
            } finally { $db->recycleContext(); $db->reset(); }
        }
    }


}

final class TransactionEntity extends AbstractEntity
{
    public static string $table;
    #[Property]
    #[PrimaryKey]
    public int $id;
    #[Property]
    public int $value;

    public function tableName(): string
    {
        return self::$table;
    }
}

class PartialKeyMysqlEntity extends AbstractEntity
{
    #[Property(defaultValue: 2)]
    #[PrimaryKey]
    public int $id;
    #[Property]
    public int $value;
    public function tableName(): string { return TransactionEntity::$table; }
}

class DeclaredMysqlEntity extends AbstractEntity
{
    public static int $getterCalls = 0;
    #[Property]
    #[PrimaryKey]
    public int $id;
    #[Property] public int $value;
    public function tableName(): string { return TransactionEntity::$table; }
    #[Relate(self::class,'value',type:RelationType::Many,configure:'configureChildren')]
    public function children(): ListResult
    {
        self::$getterCalls++;
        return $this->relateMany();
    }
    protected function configureChildren(QueryBuilder $query): void
    {
        $query->where('id', $this->id === 1 ? 3 : 4, '>=')->orderBy('id','ASC');
    }
}

class TextKeyMysqlEntity extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public string $id;
    #[Property] public int $value;
    public function tableName(): string { return TransactionEntity::$table; }
}

final class SecondaryAutoIncrementMysqlEntity extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public string $id;

    #[Property]
    #[AutoIncrement]
    public int $seq;

    #[Property]
    public int $value;

    public function tableName(): string { return TransactionEntity::$table; }
}

class ConvertedKeyMysqlEntity extends AbstractEntity
{
    #[Property(convertObject: ConvertedKey::class)]
    #[PrimaryKey]
    public ?ConvertedKey $id;
    #[Property] public int $value;
    public function tableName(): string { return TransactionEntity::$table; }
    #[Relate(TextKeyMysqlEntity::class, 'id', type: RelationType::One, cacheResult: true)]
    public function record() { return $this->relateOne(); }
    #[Relate(TextKeyMysqlEntity::class, 'id', type: RelationType::Many, cacheResult: true)]
    public function records() { return $this->relateMany(); }
}

class EncodingMysqlEntity extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public int $id;
    #[Property(convertObject: EncodingMysqlList::class)] public ?EncodingMysqlList $items;
    public function tableName(): string { return TransactionEntity::$table; }
}

class EncodingMysqlList extends ConvertList
{
    public static int $encodes = 0;
    public function toValue(): string { self::$encodes++; return parent::toValue(); }
}

class CursorMysqlEntity extends DeclaredMysqlEntity
{
    #[Property] public int $order;
}

class ScopedMysqlEntity extends AbstractEntity
{
    private ?WeakReference $scopedQuery = null;
    #[Property]
    #[PrimaryKey]
    public int $id;
    #[Property] public int $value;
    public function tableName(): string { return TransactionEntity::$table; }
    public function queryLimit(): Query
    {
        $query = parent::queryLimit();
        if ($this->scopedQuery?->get() !== $query) {
            $this->scopedQuery = WeakReference::create($query);
            $query->where('active',1);
        }
        return $query;
    }
    #[Relate(self::class,'value',type:RelationType::Many,configure:'configureChildren')]
    public function children() { return $this->relateMany(); }
    protected function configureChildren(QueryBuilder $query): void { $query->orderBy('id','ASC'); }
}
