<?php

namespace EasySwoole\FastDb\Beans;

use ArrayAccess;
use ArrayIterator;
use Countable;
use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

class ArrayList  implements IteratorAggregate , JsonSerializable, Countable , ArrayAccess
{
    private array $data = [];

    function __construct(array $data)
    {
        $this->data = $data;
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->data);
    }

    function list():array
    {
        return $this->data;
    }

    function first():array|AbstractEntity|null
    {
        $key = array_key_first($this->data);
        return $key === null ? null : $this->data[$key];
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    public function count(): int
    {
        return count($this->data);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        if(isset($this->data[$offset])){
            return $this->data[$offset];
        }
        return null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if($offset === null){
            $this->data[] = $value;
        }else{
            $this->data[$offset] = $value;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[$offset]);
    }


    function toArray(): array
    {
        return $this->data;
    }

    function remove(int|AbstractEntity $indexOrEntity): void
    {
        if (is_int($indexOrEntity)) {
            array_splice($this->data, $indexOrEntity, 1);
            return;
        }
        // 按位置删除会保留其余字符串键，稀疏数字键也不能直接当作位置。
        $position = 0;
        foreach ($this->data as $item) {
            if ($item === $indexOrEntity) {
                array_splice($this->data, $position, 1);
                return;
            }
            $position++;
        }
    }
}
