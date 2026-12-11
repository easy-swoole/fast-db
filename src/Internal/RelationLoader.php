<?php

namespace EasySwoole\FastDb\Internal;

use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\Relate;
use EasySwoole\FastDb\Attributes\RelationType;
use EasySwoole\FastDb\Beans\ListResult;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Utility\ReflectionCache;
use EasySwoole\Mysqli\QueryBuilder;

/** @internal 负责按需关联的查询组装、缓存和结果转换，不持有父实体或执行回调。 */
final class RelationLoader
{
    private array $cache = [];
    private array $preloaded = [];

    public function clear(): void { $this->cache = $this->preloaded = []; }

    /** 显式预取独立于按需缓存，null 同样是有效结果。 */
    public function prime(string $cacheKey, mixed $data): void
    {
        $this->preloaded[$cacheKey] = $data;
    }

    /** 两种关联共用构建、缓存查找和写回流程，结果组装分别处理。 */
    public function load(RelationPlan $plan, callable $execute, callable $hydrate): mixed
    {
        $relate = $plan->relate;
        $query = $plan->builder;
        $returnAsArray = $plan->returnAsArray;
        $plan->checkPagination();
        $plan->buildLookup($query);
        $key = $relate->cacheResult || $this->preloaded !== []
            ? self::cacheKey($relate, $query, $returnAsArray, $plan->connectionName) : null;
        if ($key !== null && array_key_exists($key, $this->preloaded)) {
            return $this->preloaded[$key];
        }
        if ($relate->cacheResult && array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $result = $execute($query);
        $rows = $result->getResult();
        $db = !$returnAsArray && $rows !== [] ? FastDb::getInstance() : null;
        $connectionToRestore = $db?->selectConnection();
        try {
            $data = self::materialize($relate, $rows, $returnAsArray, $result->getConnectionName(), $hydrate, $plan->target);
        } finally {
            if ($db !== null) { $db->selectConnection($connectionToRestore); }
        }
        if ($relate->type === RelationType::Many) { $data = new ListResult($data); }
        if ($relate->cacheResult) { $this->cache[$key] = $data; }
        return $data;
    }

    /** 按需加载与预加载共用基数检查；调用方负责恢复选库并组装列表返回值。 */
    public static function materialize(Relate $relate, array $rows, bool $returnAsArray, string $connectionName,
        callable $hydrate, ?AbstractEntity $target): AbstractEntity|array|null
    {
        $single = $relate->type === RelationType::One;
        if ($single && count($rows) > 1) {
            throw new RuntimeError('more than one record hit is no allow in relateOne method');
        }
        if ($returnAsArray || $rows === []) { return $single ? ($rows[0] ?? null) : $rows; }

        $db = FastDb::getInstance();
        $properties = ReflectionCache::getInstance()->parseEntity($relate->targetEntity)->allProperties();
        $result = [];
        foreach ($rows as $row) {
            // 上一条记录的构造器可能切库，每条都从查询连接开始回填。
            $db->selectConnection($connectionName);
            $result[] = $hydrate($relate->targetEntity, $row, $properties, $single ? $target : null);
        }
        return $single ? ($result[0] ?? null) : $result;
    }

    public static function cacheKey(Relate $relate, QueryBuilder $query, bool $returnAsArray, string $connectionName): string
    {
        return hash('sha256', serialize([
            $connectionName, $relate->type, $relate->targetEntity, $returnAsArray,
            $query->getLastPrepareQuery(), $query->getLastBindParams(), $query->getLastQueryOptions(),
        ]));
    }
}
