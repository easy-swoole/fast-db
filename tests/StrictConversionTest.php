<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Convert\ConvertList;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class StrictConversionTest extends TestCase
{
    public static function invalidInputs(): iterable
    {
        foreach (['profile', 'items'] as $field) {
            foreach (['{bad', '', "\xff", str_repeat('[', 513) . str_repeat(']', 513)] as $index => $input) {
                yield $field . ' malformed ' . $index => [$field, $input, JsonException::class];
            }
            foreach (['null', 'false', '0', '"text"', false, 0, new stdClass()] as $index => $input) {
                yield $field . ' unsupported ' . $index => [$field, $input, InvalidArgumentException::class];
            }
        }
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsNotSilentlyReplaced(string $field, mixed $input, string $exception): void
    {
        $this->expectException($exception);
        new StrictJsonEntity([$field => $input]);
    }

    public function testNullAndValidEmptyContainersKeepTheirDefaults(): void
    {
        foreach ([[], '{}', '[]'] as $input) {
            $entity = new StrictJsonEntity(['profile' => $input, 'items' => $input]);
            $this->assertSame('default', $entity->profile->name);
            $this->assertSame([], $entity->items->toArray());
        }
        $nonNull = new NonNullStrictJsonEntity(['profile' => null, 'items' => null]);
        $this->assertSame('default', $nonNull->profile->name);
        $this->assertSame([], $nonNull->items->toArray());

        $loaded = new StrictJsonEntity(['profile' => '{"name":"loaded"}', 'items' => '{"key":1}']);
        $this->assertSame('loaded', $loaded->profile->name);
        $this->assertSame(['key' => 1], $loaded->items->toArray());
    }

    public function testBusinessSubclassCanExplicitlyRecoverFromMalformedJson(): void
    {
        $this->assertInstanceOf(TolerantJsonList::class, TolerantJsonList::toObject('{bad'));
        $this->assertSame([], TolerantJsonList::toObject('{bad')->toArray());
        $this->assertSame([1], TolerantJsonList::toObject('[1]')->toArray());
        $this->assertInstanceOf(TolerantJsonBean::class, TolerantJsonBean::toObject('{bad'));
        $this->assertSame('default', TolerantJsonBean::toObject('{bad')->name);
        $this->assertSame('loaded', TolerantJsonBean::toObject('{"name":"loaded"}')->name);
    }

    public function testJsonOnlyFallbackDoesNotHideUnsupportedData(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TolerantJsonList::toObject('false');
    }

    public function testJsonOnlyFallbackDoesNotHideBeanInitializationErrors(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('business initialization failed');
        FailingTolerantJsonBean::toObject('{}');
    }

    public static function convertedFields(): array { return [['items'], ['profile']]; }

    #[DataProvider('convertedFields')]
    public function testEntityAssignmentPropagatesParsingFailureAndKeepsExistingValue(string $field): void
    {
        $entity = new StrictJsonEntity(['items' => '[1]', 'profile' => '{"name":"loaded"}']);
        $before = $entity->{$field};
        try { $entity->setData([$field => '{bad']); $this->fail('Expected JSON parse error'); }
        catch (JsonException) {}
        $this->assertSame($before, $entity->{$field});
        $this->assertFalse($entity->hasChange());
        $entity->setData([$field => null]);
        $this->assertNull($entity->{$field});
    }
}

class StrictJsonBean extends SplBean
{
    public string $name = 'default';
}

class TolerantJsonList extends ConvertList
{
    public static function toObject(mixed $data): static
    {
        try { return parent::toObject($data); }
        catch (JsonException) { return new static([]); }
    }
}

class TolerantJsonBean extends StrictJsonBean implements ConvertBeanInterface
{
    public static function toObject(mixed $data): static
    {
        if ($data instanceof static) {
            return $data;
        }
        if ($data === null) {
            return new static([]);
        }
        if (is_string($data)) {
            try {
                $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return new static([]);
            }
        }
        if (!is_array($data)) {
            throw new InvalidArgumentException('TolerantJsonBean expects an array or JSON decoding to an array');
        }
        return new static($data);
    }

    public function toValue(): string
    {
        return $this->__toString();
    }
}

class FailingTolerantJsonBean extends TolerantJsonBean
{
    protected function initialize(): void { throw new LogicException('business initialization failed'); }
}

class StrictJsonEntity extends AbstractEntity
{
    #[Property(convertObject: ConvertList::class)] public ?ConvertList $items;
    #[Property(convertObject: StrictJsonBean::class)] public ?StrictJsonBean $profile;
    public function tableName(): string { return 'strict_json_entity'; }
}

class NonNullStrictJsonEntity extends AbstractEntity
{
    #[Property(convertObject: ConvertList::class)] public ConvertList $items;
    #[Property(convertObject: StrictJsonBean::class)] public StrictJsonBean $profile;
    public function tableName(): string { return 'non_null_strict_json_entity'; }
}
