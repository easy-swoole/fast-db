<?php

namespace EasySwoole\FastDb\Internal;

use BackedEnum;
use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;

/** 集中字段转换；数据库值生成不应用隐藏字段等输出筛选规则。 */
final class FieldCodec
{
    /** @var array<string, int> 缓存已校验的转换类模式（Property::CONVERT_*）。 */
    private static array $convertModeCache = [];

    /** 解析并缓存字段或列表元素类的转换模式；支持 ConvertBeanInterface、BackedEnum 和 SplBean。 */
    public static function resolveConvertMode(string $class, bool $throwRuntimeError = false): int
    {
        if (isset(self::$convertModeCache[$class])) {
            return self::$convertModeCache[$class];
        }
        $ref = new ReflectionClass($class);
        if ($ref->implementsInterface(ConvertBeanInterface::class)) {
            if (!$ref->isEnum() && $ref->isAbstract()) {
                self::throwInvalidConvertClass("{$class} cannot be abstract", $throwRuntimeError);
            }
            return self::$convertModeCache[$class] = Property::CONVERT_INTERFACE;
        }
        if ($ref->implementsInterface(BackedEnum::class)) {
            $backingType = (new ReflectionEnum($class))->getBackingType()?->getName();
            return self::$convertModeCache[$class] = $backingType === 'int'
                ? Property::CONVERT_BACKED_ENUM_INT
                : Property::CONVERT_BACKED_ENUM_STRING;
        }
        if ($ref->isSubclassOf(SplBean::class)) {
            if ($ref->isAbstract()) {
                self::throwInvalidConvertClass("{$class} cannot be abstract", $throwRuntimeError);
            }
            return self::$convertModeCache[$class] = Property::CONVERT_SPL_BEAN;
        }
        self::throwInvalidConvertClass(
            "{$class} must extend " . SplBean::class
            . ', be a ' . BackedEnum::class
            . ', or implement ' . ConvertBeanInterface::class,
            $throwRuntimeError
        );
    }

    private static function throwInvalidConvertClass(string $message, bool $throwRuntimeError): never
    {
        throw $throwRuntimeError ? new RuntimeError($message) : new InvalidArgumentException($message);
    }

    public static function assign(Property $property, mixed $value): mixed
    {
        return $property->convertObject ? self::convertObject($property, $value) : $value;
    }

    private static function convertObject(Property $property, mixed $value): ?object
    {
        if ($value === null && $property->allowNull) { return null; }
        $class = $property->convertObject;
        if ($value instanceof $class) { return $value; }
        return match ($property->convertMode) {
            Property::CONVERT_INTERFACE => $class::toObject($value),
            Property::CONVERT_SPL_BEAN => self::convertSplBean($class, $value),
            Property::CONVERT_BACKED_ENUM_INT => self::convertBackedEnum($class, true, $value),
            Property::CONVERT_BACKED_ENUM_STRING => self::convertBackedEnum($class, false, $value),
            default => $value,
        };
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

    /** @param class-string<BackedEnum> $class */
    public static function convertBackedEnum(string $class, bool $isIntBacking, mixed $value): BackedEnum
    {
        if ($isIntBacking) {
            if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
                $value = (int)$value;
            }
            if (!is_int($value)) {
                throw new InvalidArgumentException("{$class} expects an integer backing value");
            }
        } elseif (!is_string($value)) {
            throw new InvalidArgumentException("{$class} expects a string backing value");
        }

        $case = $class::tryFrom($value);
        if ($case === null) {
            throw new InvalidArgumentException("Invalid value for {$class}: " . var_export($value, true));
        }
        return $case;
    }

    public static function compare(mixed $value): mixed
    {
        if ($value instanceof ConvertBeanInterface) {
            return $value->toValue();
        }
        if ($value instanceof SplBean) {
            return $value->__toString();
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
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
