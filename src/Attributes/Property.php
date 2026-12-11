<?php

namespace EasySwoole\FastDb\Attributes;

use Attribute;
use EasySwoole\FastDb\Internal\FieldCodec;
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
        $this->convertMode = $this->convertObject
            ? FieldCodec::resolveConvertMode($this->convertObject, true)
            : self::CONVERT_NONE;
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
        $value = $this->defaultValue;
        if (!is_object($value) && !is_array($value)) {
            return $value;
        }
        return self::copyDefaultValue($value);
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
