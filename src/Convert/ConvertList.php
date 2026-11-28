<?php

namespace EasySwoole\FastDb\Convert;

use ArrayIterator;
use BackedEnum;
use Countable;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Internal\FieldCodec;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use ReflectionClass;
use ReflectionEnum;
use Traversable;

/**
 * @implements IteratorAggregate<int|string, mixed>
 */
class ConvertList implements ConvertBeanInterface, JsonSerializable, IteratorAggregate, Countable
{
    /** @var array<string, int> 缓存已校验的元素类转换模式（Property::CONVERT_*）。 */
    private static array $itemTypeCache = [];

    protected array $list = [];

    public function __construct(array $list)
    {
        $class = static::itemClass();
        $mode = $class !== null ? self::resolveItemClass($class) : Property::CONVERT_NONE;
        foreach ($list as $key => $item) {
            $this->list[$key] = $this->convertItem($item, $class, $mode);
        }
    }

    /** 返回元素的类型（SplBean 子类、BackedEnum 或 ConvertBeanInterface 实现类）；null 保持普通列表行为。 */
    protected static function itemClass(): ?string
    {
        return null;
    }

    private static function resolveItemClass(string $class): int
    {
        if (!isset(self::$itemTypeCache[$class])) {
            $ref = new ReflectionClass($class);
            if ($ref->implementsInterface(ConvertBeanInterface::class)) {
                if (!$ref->isEnum() && $ref->isAbstract()) {
                    throw new InvalidArgumentException("ConvertList itemClass {$class} cannot be abstract");
                }
                self::$itemTypeCache[$class] = Property::CONVERT_INTERFACE;
            } elseif ($ref->implementsInterface(BackedEnum::class)) {
                $backingType = (new ReflectionEnum($class))->getBackingType()?->getName();
                self::$itemTypeCache[$class] = $backingType === 'int'
                    ? Property::CONVERT_BACKED_ENUM_INT
                    : Property::CONVERT_BACKED_ENUM_STRING;
            } elseif ($ref->isSubclassOf(SplBean::class)) {
                if ($ref->isAbstract()) {
                    throw new InvalidArgumentException("ConvertList itemClass {$class} cannot be abstract");
                }
                self::$itemTypeCache[$class] = Property::CONVERT_SPL_BEAN;
            } else {
                throw new InvalidArgumentException(
                    'ConvertList itemClass must extend ' . SplBean::class
                    . ', be a ' . BackedEnum::class
                    . ', or implement ' . ConvertBeanInterface::class
                );
            }
        }
        return self::$itemTypeCache[$class];
    }

    /** 初始化和追加共用转换，已是目标类型实例时保留原实例。 */
    private function convertItem(mixed $item, ?string $class, int $mode): mixed
    {
        if ($class === null || $item instanceof $class) {
            return $item;
        }
        if ($mode === Property::CONVERT_INTERFACE) {
            return $class::toObject($item);
        }
        if ($mode === Property::CONVERT_BACKED_ENUM_INT) {
            return FieldCodec::convertBackedEnum($class, true, $item);
        }
        if ($mode === Property::CONVERT_BACKED_ENUM_STRING) {
            return FieldCodec::convertBackedEnum($class, false, $item);
        }
        if (is_string($item)) {
            $decoded = json_decode($item, true);
            if (is_array($decoded)) {
                $item = $decoded;
            }
        }
        if (!is_array($item)) {
            throw new InvalidArgumentException('ConvertList Bean items must be arrays or instances of ' . $class);
        }
        return new $class($item);
    }

    public static function toObject(mixed $data): static
    {
        if ($data instanceof static) {
            return $data;
        }
        // null 表示默认空列表；其他输入必须明确符合转换格式。
        if ($data === null) {
            return new static([]);
        }
        if (is_string($data)) {
            $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        }
        if (!is_array($data)) {
            throw new InvalidArgumentException('ConvertList expects an array or JSON decoding to an array');
        }
        return new static($data);
    }

    public function jsonSerialize(): array
    {
        $items = static::itemClass() === null ? $this->list : array_values($this->list);
        foreach ($items as $key => $item) {
            if ($item instanceof JsonSerializable) {
                $items[$key] = $item->jsonSerialize();
            } elseif ($item instanceof ConvertBeanInterface) {
                $items[$key] = $item->toValue();
            } elseif ($item instanceof BackedEnum) {
                $items[$key] = $item->value;
            }
        }
        return $items;
    }

    public function toValue(): string
    {
        return json_encode(
            $this->jsonSerialize(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    public function toArray(): array
    {
        return $this->list;
    }

    public function first(): mixed
    {
        $key = array_key_first($this->list);
        return $key === null ? null : $this->list[$key];
    }

    public function has(mixed $item, bool $strict = false): bool
    {
        return in_array($item, $this->list, $strict);
    }

    public function length(): int
    {
        return count($this->list);
    }

    public function count(): int
    {
        return count($this->list);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->list);
    }

    public function remove(mixed $item, bool $strict = false): void
    {
        foreach ($this->list as $key => $val) {
            if ($strict ? $val === $item : $val == $item) {
                unset($this->list[$key]);
            }
        }
    }

    public function append(mixed $item): void
    {
        if ($item !== null) {
            $class = static::itemClass();
            $mode = $class !== null ? self::resolveItemClass($class) : Property::CONVERT_NONE;
            $this->list[] = $this->convertItem($item, $class, $mode);
        }
    }
}
