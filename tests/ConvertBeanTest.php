<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Convert\ConvertList;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\Spl\Attribute\ConvertBean;
use EasySwoole\Spl\Attribute\ConvertBeanList;
use EasySwoole\Spl\SplBean;
use PHPUnit\Framework\TestCase;

final class ConvertBeanTest extends TestCase
{
    public function testArrayDataRestoresRequiredNestedBean(): void
    {
        $data = ['name' => 'Alice', 'address' => ['city' => 'Xiamen'], 'tags' => [['label' => 'vip']]];
        $entity = new NestedUserEntity(['profile' => $data]);

        $this->assertInstanceOf(RequiredNestedUserBean::class, $entity->profile);
        $this->assertInstanceOf(RequiredNestedAddressBean::class, $entity->profile->address);
        $this->assertSame('Alice', $entity->profile->name);
        $this->assertSame('Xiamen', $entity->profile->address->city);
        $this->assertCount(1, $entity->profile->tags);
        $this->assertSame('vip', $entity->profile->tags[0]->label);
        $this->assertSame($data, json_decode($entity->toArray()['profile'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testJsonDataRestoresRequiredNestedBean(): void
    {
        $data = ['name' => 'Bob', 'address' => ['city' => 'Shanghai'], 'tags' => []];
        $entity = new NestedUserEntity(['profile' => json_encode($data, JSON_THROW_ON_ERROR)]);

        $this->assertInstanceOf(RequiredNestedAddressBean::class, $entity->profile->address);
        $this->assertSame('Bob', $entity->profile->name);
        $this->assertSame('Shanghai', $entity->profile->address->city);
        $this->assertSame($data, json_decode($entity->toArray()['profile'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testTypedListInitializationRestoresRequiredNestedBeans(): void
    {
        $data = [
            ['name' => 'Alice', 'address' => ['city' => 'Xiamen'], 'tags' => []],
            ['name' => 'Bob', 'address' => ['city' => 'Shanghai'], 'tags' => []],
        ];
        $list = RequiredNestedUserList::toObject(json_encode($data, JSON_THROW_ON_ERROR));

        $this->assertSame(2, $list->length());
        $this->assertInstanceOf(RequiredNestedUserBean::class, $list->first());
        $this->assertSame('Xiamen', $list->first()->address->city);
        $this->assertSame('Shanghai', $list->toArray()[1]->address->city);
        $this->assertSame($data, json_decode($list->toValue(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testTypedListAppendRestoresRequiredNestedBean(): void
    {
        $data = ['name' => 'Alice', 'address' => ['city' => 'Xiamen'], 'tags' => []];
        $list = new RequiredNestedUserList([]);
        $list->append($data);

        $this->assertSame(1, $list->length());
        $this->assertInstanceOf(RequiredNestedUserBean::class, $list->first());
        $this->assertSame('Xiamen', $list->first()->address->city);
        $this->assertSame([$data], json_decode($list->toValue(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testInitializeSeesRestoredData(): void
    {
        $entity = new ObserverEntity(['observer' => ['name' => 'loaded before initialize']]);

        $this->assertSame('loaded before initialize', $entity->observer->name);
        $this->assertSame('loaded before initialize', $entity->observer->nameSeenDuringInitialize);
    }
}

class RequiredNestedAddressBean extends SplBean
{
    public string $city;
}

class TagItemBean extends SplBean
{
    public string $label = '';
}

class RequiredNestedUserBean extends SplBean
{
    public string $name = '';

    #[ConvertBean(RequiredNestedAddressBean::class)]
    public RequiredNestedAddressBean $address;

    /** @var list<TagItemBean> */
    #[ConvertBeanList(TagItemBean::class)]
    public array $tags;
}

class RequiredNestedUserList extends ConvertList
{
    protected static function itemClass(): ?string
    {
        return RequiredNestedUserBean::class;
    }
}

class InitializationObserverBean extends SplBean
{
    public ?string $name = null;

    public ?string $nameSeenDuringInitialize = null;

    protected function initialize(): void
    {
        $this->nameSeenDuringInitialize = $this->name;
    }
}

class NestedUserEntity extends AbstractEntity
{
    #[Property(convertObject: RequiredNestedUserBean::class)]
    public ?RequiredNestedUserBean $profile;

    public function tableName(): string { return 'nested_user_entity'; }
}

class ObserverEntity extends AbstractEntity
{
    #[Property(convertObject: InitializationObserverBean::class)]
    public ?InitializationObserverBean $observer;

    public function tableName(): string { return 'observer_entity'; }
}
