<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Convert\ConvertList;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackedEnumConversionTest extends TestCase
{
    public function testIntAndStringBackedEnumsConvertAndTrackChanges(): void
    {
        $entity = new EnumEntity([
            'status' => '1',
            'role' => 'admin',
            'fallback' => 999,
        ]);

        $this->assertSame(NativeIntStatus::Enabled, $entity->status);
        $this->assertSame(NativeStringRole::Admin, $entity->role);
        $this->assertSame(CustomFallbackStatus::Disabled, $entity->fallback);

        $this->assertSame([
            'status' => 1,
            'role' => 'admin',
            'fallback' => 0,
            'roles' => null,
        ], $entity->toArray());
        $this->assertFalse($entity->hasChange());

        $entity->status = NativeIntStatus::Disabled;
        $entity->role = NativeStringRole::Guest;
        $this->assertTrue($entity->hasChange('status'));
        $this->assertTrue($entity->hasChange('role'));
        $this->assertSame(NativeIntStatus::Disabled, $entity->getChanges()['status']);

        $entity->setData(['status' => null, 'role' => null]);
        $this->assertNull($entity->status);
        $this->assertNull($entity->role);
    }

    public function testInvalidBackedEnumValueThrowsInvalidArgumentException(): void
    {
        foreach ([
            ['status' => 99],
            ['status' => 'not-an-int'],
            ['role' => 'unknown'],
            ['role' => 123],
        ] as $input) {
            try {
                new EnumEntity($input);
                $this->fail('Expected invalid BackedEnum value to throw');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testConvertListSupportsBackedEnumItems(): void
    {
        $entity = new EnumEntity(['roles' => '["admin","guest"]']);
        $this->assertCount(2, $entity->roles);
        $this->assertSame(NativeStringRole::Admin, $entity->roles->first());
        $this->assertSame('["admin","guest"]', $entity->toArray()['roles']);

        $entity->roles->append(NativeStringRole::Editor);
        $this->assertTrue($entity->hasChange('roles'));
        $this->assertSame('["admin","guest","editor"]', $entity->roles->toValue());
        $this->assertSame('["admin","guest","editor"]', json_encode($entity->roles, JSON_THROW_ON_ERROR));
    }

    public function testNonNullBackedEnumAndRequiredNestedBeanCanBeConstructed(): void
    {
        $entity = new NonNullEnumEntity(['status' => 1, 'role' => 'editor']);
        $this->assertSame(NativeIntStatus::Enabled, $entity->status);
        $this->assertSame(NativeStringRole::Editor, $entity->role);
        $this->assertFalse($entity->hasChange());

        // 未传值时保持未初始化，不提前抛异常
        $empty = new NonNullEnumEntity();
        $this->assertSame(['status' => null, 'role' => null], $empty->toArray());
        $empty->setData(['status' => 0, 'role' => 'guest']);
        $this->assertSame(NativeIntStatus::Disabled, $empty->status);
        $this->assertTrue($empty->hasChange('status'));
    }
}

class NonNullEnumEntity extends AbstractEntity
{
    #[Property(convertObject: NativeIntStatus::class)]
    public NativeIntStatus $status;

    #[Property(convertObject: NativeStringRole::class)]
    public NativeStringRole $role;

    public function tableName(): string { return 'non_null_enum_entity'; }
}

enum NativeIntStatus: int
{
    case Disabled = 0;
    case Enabled = 1;
}

enum NativeStringRole: string
{
    case Admin = 'admin';
    case Editor = 'editor';
    case Guest = 'guest';
}

enum CustomFallbackStatus: int implements ConvertBeanInterface
{
    case Disabled = 0;
    case Enabled = 1;

    public static function toObject(mixed $data): object
    {
        return self::tryFrom((int)$data) ?? self::Disabled;
    }

    public function toValue(): int
    {
        return $this->value;
    }
}

class RoleEnumList extends ConvertList
{
    protected static function itemClass(): ?string
    {
        return NativeStringRole::class;
    }
}

class EnumEntity extends AbstractEntity
{
    #[Property(convertObject: NativeIntStatus::class)]
    public ?NativeIntStatus $status;

    #[Property(convertObject: NativeStringRole::class)]
    public ?NativeStringRole $role;

    #[Property(convertObject: CustomFallbackStatus::class)]
    public ?CustomFallbackStatus $fallback;

    #[Property(convertObject: RoleEnumList::class)]
    public ?RoleEnumList $roles;

    public function tableName(): string { return 'enum_entity'; }
}
