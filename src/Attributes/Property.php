<?php

namespace EasySwoole\FastDb\Attributes;

use Attribute;
use BackedEnum;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use ReflectionClass;
use ReflectionEnum;
use UnitEnum;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Property
{
    public const CONVERT_NONE = 0;
    public const CONVERT_INTERFACE = 1;
    public const CONVERT_SPL_BEAN = 2;
    public const CONVERT_BACKED_ENUM_STRING = 3;
    public const CONVERT_BACKED_ENUM_INT = 4;

    public readonly string $name;
    public readonly bool $allowNull;
    public readonly int $convertMode;
    private mixed $defaultValue;

    public function __construct(
        mixed $defaultValue = null,
        public readonly ?string $convertObject = null,
    ){
        $this->defaultValue = $defaultValue;
        $convertMode = self::CONVERT_NONE;
        if($this->convertObject){
            $ref = new ReflectionClass($this->convertObject);
            if ($ref->implementsInterface(ConvertBeanInterface::class)) {
                if (!$ref->isEnum() && $ref->isAbstract()) {
                    throw new RuntimeError("{$this->convertObject} cannot be abstract");
                }
                $convertMode = self::CONVERT_INTERFACE;
            } elseif ($ref->implementsInterface(BackedEnum::class)) {
                $backingType = (new ReflectionEnum($this->convertObject))->getBackingType()?->getName();
                $convertMode = $backingType === 'int'
                    ? self::CONVERT_BACKED_ENUM_INT
                    : self::CONVERT_BACKED_ENUM_STRING;
            } elseif ($ref->isSubclassOf(SplBean::class)) {
                if ($ref->isAbstract()) {
                    throw new RuntimeError("{$this->convertObject} cannot be abstract");
                }
                $convertMode = self::CONVERT_SPL_BEAN;
            } else {
                $msg = "{$this->convertObject} must extend " . SplBean::class
                    . ', be a ' . BackedEnum::class
                    . ', or implement ' . ConvertBeanInterface::class;
                throw new RuntimeError($msg);
            }
        }
        $this->convertMode = $convertMode;
    }

    /** @internal 反射只在缓存前补齐一次字段信息。 */
    public function __setMapping(string $name, bool $allowNull, mixed $declaredDefault): void
    {
        $this->name = $name;
        $this->allowNull = $allowNull;
        $this->defaultValue = $declaredDefault ?? $this->defaultValue;
    }

    public function getDefaultValue(): mixed
    {
        return self::copyDefaultValue($this->defaultValue);
    }

    private static function copyDefaultValue(mixed $value): mixed
    {
        // 数组里的对象也需要单独复制；对象内部的复制深度由其 __clone() 决定。
        if (is_array($value)) {
            return array_map(self::copyDefaultValue(...), $value);
        }
        return is_object($value) && !($value instanceof UnitEnum) ? clone $value : $value;
    }
}
