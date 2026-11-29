<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Convert\ConvertList;
use EasySwoole\FastDb\Attributes\PrimaryKey;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Tests\Model\SexEnum;
use EasySwoole\Mysqli\QueryBuilder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Swoole\Coroutine;

final class NullableConvertTest extends TestCase
{
    public function testEnumDefaultsPreserveTheirCases(): void
    {
        $entity = new EnumDefaultEntity();
        $this->assertSame(SexEnum::MALE, $entity->sex);
        $this->assertSame(SexEnum::FEMAILE, $entity->nullableSex);
        $this->assertSame(['sex' => 1, 'nullableSex' => 2], $entity->toArray());
        $this->assertFalse($entity->hasChange());
    }

    public function testConstructorCanOverrideEnumDefaults(): void
    {
        $entity = new EnumDefaultEntity(['sex' => 2, 'nullableSex' => null]);
        $this->assertSame(SexEnum::FEMAILE, $entity->sex);
        $this->assertNull($entity->nullableSex);
        $entity->setData(['sex' => SexEnum::MALE]);
        $this->assertSame(SexEnum::MALE, $entity->sex);
    }

    public function testSetDataClearsNullableConvertedValue(): void
    {
        $entity = new NullableConvertEntity(['id' => 1, 'tags' => '[1]']);
        $this->assertSame([1], $entity->tags->toArray());
        $this->assertSame($entity, $entity->setData(['tags' => null]));
        $this->assertNull($entity->tags);
        $this->assertNull($entity->toArray()['tags']);
    }

    public function testClearedValueIsWrittenAsSqlNull(): void
    {
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['query', 'getLastAffectRows', 'getLastInsertId'])->getMock();
        $connection->method('getLastAffectRows')->willReturn(1);
        $connection->method('getLastInsertId')->willReturn(0);
        $connection->expects($this->once())->method('query')
            ->with($this->callback(function (QueryBuilder $query): bool {
                $this->assertMatchesRegularExpression('/`tags`\s*=\s*\?/', $query->getLastPrepareQuery());
                $params = $query->getLastBindParams();
                $this->assertArrayHasKey(0, $params);
                $this->assertNull($params[0]);
                return true;
            }))->willReturn(true);
        $db = new FastDb();
        (new ReflectionProperty(FastDb::class, 'currentConnection'))->setValue($db, [Coroutine::getCid() => ['default' => $connection]]);
        $instance = new ReflectionProperty(FastDb::class, 'instance');
        $original = $instance->getValue();
        $instance->setValue(null, $db);
        try {
            $entity = new NullableConvertEntity(['id' => 1, 'tags' => '[1]']);
            $entity->setData(['tags' => null]);
            $this->assertTrue($entity->update());
        } finally {
            $instance->setValue(null, $original);
        }
    }

    public function testMergeCompareAcceptsNullAsUnchangedBaseline(): void
    {
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()->onlyMethods(['query'])->getMock();
        $connection->expects($this->never())->method('query');
        $db = new FastDb();
        (new ReflectionProperty(FastDb::class, 'currentConnection'))->setValue($db, [Coroutine::getCid() => ['default' => $connection]]);
        $instance = new ReflectionProperty(FastDb::class, 'instance');
        $original = $instance->getValue();
        $instance->setValue(null, $db);
        try {
            $entity = new NullableConvertEntity(['id' => 1, 'tags' => '[1]']);
            $entity->setData(['tags' => null], true);
            $this->assertNull($entity->tags);
            $this->assertTrue($entity->update());
        } finally {
            $instance->setValue(null, $original);
        }
    }

    public function testNonNullableValueStillUsesConverter(): void
    {
        $entity = new NullableConvertEntity(['requiredTags' => '[1]']);
        $entity->setData(['requiredTags' => null]);
        $this->assertInstanceOf(ConvertList::class, $entity->requiredTags);
        $this->assertSame([], $entity->requiredTags->toArray());
    }

    public function testUntypedPropertyAllowsNullWithoutInvokingConverter(): void
    {
        $entity = new UntypedConvertEntity(['sex' => null, 'tags' => null]);
        $this->assertNull($entity->sex);
        $this->assertNull($entity->tags);
        $entity->setData(['sex' => 1, 'tags' => '[1,2]']);
        $this->assertSame(SexEnum::MALE, $entity->sex);
        $this->assertSame([1, 2], $entity->tags->toArray());
        $entity->setData(['sex' => null, 'tags' => null]);
        $this->assertNull($entity->sex);
        $this->assertNull($entity->tags);
    }
}

class UntypedConvertEntity extends AbstractEntity
{
    #[Property(convertObject: SexEnum::class)]
    public $sex;

    #[Property(convertObject: ConvertList::class)]
    public $tags;

    public function tableName(): string
    {
        return 'untyped_convert_test';
    }
}

class EnumDefaultEntity extends AbstractEntity
{
    #[Property(convertObject: SexEnum::class)]
    public SexEnum $sex = SexEnum::MALE;

    #[Property(convertObject: SexEnum::class)]
    public ?SexEnum $nullableSex = SexEnum::FEMAILE;

    public function tableName(): string
    {
        return 'enum_default_test';
    }
}

class NullableConvertEntity extends AbstractEntity
{
    #[Property]
    #[PrimaryKey]
    public int $id;

    #[Property(convertObject: ConvertList::class)]
    public ?ConvertList $tags;

    #[Property(convertObject: ConvertList::class)]
    public ConvertList $requiredTags;

    public function tableName(): string
    {
        return 'nullable_convert_test';
    }
}
