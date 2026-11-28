<?php

namespace EasySwoole\FastDb\Convert;

use ArrayIterator;
use Countable;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use ReflectionClass;
use Traversable;

/**
 * @implements IteratorAggregate<int|string, mixed>
 */
class ConvertList implements ConvertBeanInterface, JsonSerializable, IteratorAggregate, Countable
{
    /** @var array<string, bool> 缓存已校验的元素类是否通过 ConvertBeanInterface 转换（true）或直接构造 SplBean（false）。 */
    private static array $itemTypeCache = [];

    protected array $list = [];

    public function __construct(array $list)
    {
        $class = static::itemClass();
        $convertByInterface = $class !== null ? self::resolveItemClass($class) : false;
        foreach ($list as $key => $item) {
            $this->list[$key] = $this->convertItem($item, $class, $convertByInterface);
        }
    }

    /** 返回元素的类型（SplBean 子类或 ConvertBeanInterface 实现类）；null 保持普通列表行为。 */
    protected static function itemClass(): ?string
    {
        return null;
    }

    private static function resolveItemClass(string $class): bool
    {
        if (!isset(self::$itemTypeCache[$class])) {
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                throw new InvalidArgumentException("ConvertList itemClass {$class} cannot be abstract");
            }
            if ($ref->implementsInterface(ConvertBeanInterface::class)) {
                self::$itemTypeCache[$class] = true;
            } elseif ($ref->isSubclassOf(SplBean::class)) {
                self::$itemTypeCache[$class] = false;
            } else {
                throw new InvalidArgumentException(
                    'ConvertList itemClass must extend ' . SplBean::class . ' or implement ' . ConvertBeanInterface::class
                );
            }
        }
        return self::$itemTypeCache[$class];
    }

    /** 初始化和追加共用转换，已是目标类型实例时保留原实例。 */
    private function convertItem(mixed $item, ?string $class, bool $convertByInterface): mixed
    {
        if ($class === null || $item instanceof $class) {
            return $item;
        }
        if ($convertByInterface) {
            return $class::toObject($item);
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
            if ($item instanceof SplBean) {
                $items[$key] = $item->jsonSerialize();
            } elseif ($item instanceof ConvertBeanInterface) {
                $items[$key] = $item->toValue();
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
            $convertByInterface = $class !== null ? self::resolveItemClass($class) : false;
            $this->list[] = $this->convertItem($item, $class, $convertByInterface);
        }
    }
}
