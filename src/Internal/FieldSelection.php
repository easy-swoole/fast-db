<?php

namespace EasySwoole\FastDb\Internal;

use EasySwoole\Mysqli\QueryBuilder;

/** 字段选择规则：写入应用白名单，输出另外应用隐藏字段。 */
final class FieldSelection
{
    public ?array $fields = null;
    public ?array $hideFields = null;
    public bool $persistFieldLimit = false;

    /** 在字段转换前确定参与本次操作的属性，避免执行被排除字段的转换器。 */
    public static function filterProperties(array $properties, ?array $fields, array $hideFields = []): array
    {
        if ($fields !== null) { $properties = array_intersect_key($properties, array_flip($fields)); }
        if ($hideFields !== []) { $properties = array_diff_key($properties, array_flip($hideFields)); }
        return $properties;
    }

    /** 在转换前按底层构建器的写入白名单筛选字段。 */
    public static function filterWriteFields(array $values, QueryBuilder $builder): array
    {
        $fields = $builder->getField();
        if ($fields === null) {
            return $values;
        }
        return array_filter($values, static fn ($field) => in_array($field, $fields, true), ARRAY_FILTER_USE_KEY);
    }
}
