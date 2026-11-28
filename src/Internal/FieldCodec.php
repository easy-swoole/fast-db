<?php

namespace EasySwoole\FastDb\Internal;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use InvalidArgumentException;

/** 集中字段转换；数据库值生成不应用隐藏字段等输出筛选规则。 */
final class FieldCodec
{
    public static function assign(Property $property, mixed $value): mixed
    {
        return $property->convertObject ? self::convertObject($property, $value) : $value;
    }

    private static function convertObject(Property $property, mixed $value): ?object
    {
        if ($value === null && $property->allowNull) { return null; }
        $class = $property->convertObject;
        if ($value instanceof $class) { return $value; }
        if ($property->convertByInterface) { return $class::toObject($value); }
        return self::convertSplBean($class, $value);
    }

    /** @param class-string<SplBean> $class */
    private static function convertSplBean(string $class, mixed $value): SplBean
    {
        if ($value === null) {
            return new $class(null);
        }
        if (is_string($value)) {
            $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException("{$class} expects an array or JSON decoding to an array");
        }
        return new $class($value);
    }

    public static function compare(mixed $value): mixed
    {
        if ($value instanceof ConvertBeanInterface) {
            return $value->toValue();
        }
        if ($value instanceof SplBean) {
            return $value->__toString();
        }
        return $value;
    }

    public static function values(AbstractEntity $entity, array $properties, bool $filterNull): array
    {
        $result = [];
        foreach ($properties as $property) {
            $value = $entity->{$property->name} ?? null;
            if ($filterNull && $value === null) { continue; }
            $result[$property->name] = self::compare($value);
        }
        return $result;
    }
}
