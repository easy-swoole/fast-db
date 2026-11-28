<?php

namespace EasySwoole\FastDb\Attributes;

use Attribute;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\Spl\AbstractInterface\ConvertBeanInterface;
use EasySwoole\Spl\SplBean;
use ReflectionClass;
use UnitEnum;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Property
{
    public readonly string $name;
    public readonly bool $allowNull;
    public readonly bool $convertByInterface;
    private mixed $defaultValue;

    public function __construct(
        mixed $defaultValue = null,
        public readonly ?string $convertObject = null,
    ){
        $this->defaultValue = $defaultValue;
        $convertByInterface = false;
        if($this->convertObject){
            $ref = new ReflectionClass($this->convertObject);
            if ($ref->isAbstract()) {
                throw new RuntimeError("{$this->convertObject} cannot be abstract");
            }
            if ($ref->implementsInterface(ConvertBeanInterface::class)) {
                $convertByInterface = true;
            } elseif (!$ref->isSubclassOf(SplBean::class)) {
                $msg = "{$this->convertObject} must extend " . SplBean::class . ' or implement ' . ConvertBeanInterface::class;
                throw new RuntimeError($msg);
            }
        }
        $this->convertByInterface = $convertByInterface;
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
