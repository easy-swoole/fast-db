<?php

namespace EasySwoole\FastDb\AbstractInterface;

use EasySwoole\FastDb\Attributes\Hook\Call;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Attributes\Relate;
use EasySwoole\FastDb\Attributes\RelationType;
use EasySwoole\FastDb\Beans\EntityReflection;
use EasySwoole\FastDb\Beans\ListResult;
use EasySwoole\FastDb\Beans\Query;
use EasySwoole\FastDb\Exception\RuntimeError;
use EasySwoole\FastDb\FastDb;
use EasySwoole\FastDb\Internal\BatchWriter;
use EasySwoole\FastDb\Internal\EntityState;
use EasySwoole\FastDb\Internal\FieldCodec;
use EasySwoole\FastDb\Internal\FieldSelection;
use EasySwoole\FastDb\Internal\RelationLoader;
use EasySwoole\FastDb\Internal\RelationPlan;
use EasySwoole\FastDb\Internal\RelationPreloader;
use EasySwoole\FastDb\Mysql\QueryResult;
use EasySwoole\FastDb\Utility\ReflectionCache;
use EasySwoole\Mysqli\QueryBuilder;
use EasySwoole\Mysqli\QueryBuilder\Pagination;
use EasySwoole\Mysqli\QueryBuilder\SelectPlanner;
use EasySwoole\Mysqli\QueryBuilder\TableReference;
use InvalidArgumentException;
use JsonSerializable;

abstract class AbstractEntity implements JsonSerializable
{
    // 字段的比较基准；转换对象保存 toValue() 的结果，普通字段保存赋值后的值。
    // update() 据此识别变化，也能识别对象内部属性被修改的情况。
    private EntityState $entityState;

    // 当前实体积累的查询条件和字段限制，执行后通常由 reset() 清理。
    private ?Query $queryBuilder = null;

    // 从加载查询继承的配置只用于序列化，后续查询和回调清理不会改变它。
    /** @var array{fields: ?array, hideFields: array}|array{} */
    private array $inheritedOutput = [];

    // 实体级查询回调，与 FastDb 的全局 onQuery 回调独立。
    private mixed $onQuery = null;

    // 缓存仅属于当前实体实例；键包含连接、关联类型、执行 SQL、参数和返回形式。
    private ?RelationLoader $relationLoader = null;

    /** 外部数据变化后，可主动清空当前实体的全部关联缓存。 */
    public function clearRelationCache(): static
    {
        $this->relationLoader?->clear();
        return $this;
    }

    private function primeRelation(string $cacheKey, mixed $data): void
    {
        ($this->relationLoader ??= new RelationLoader())->prime($cacheKey, $data);
    }

    abstract function tableName():string;

    function __construct(array|null $data = null)
    {
        $this->init($data);
        if(!empty($data)){
            // 构造数据同时作为比较基准，避免从数据库加载的字段被误判为待更新。
            $this->setData($data,true);
        }
    }

    /** 克隆实体时独立保存变更状态和查询选项，不共享可变的内部管理对象。 */
    public function __clone()
    {
        $this->entityState = clone $this->entityState;
        $this->relationLoader = $this->relationLoader === null ? null : clone $this->relationLoader;
        $this->queryBuilder = $this->queryBuilder?->forEntity($this);
    }

    /**
     * 按 Property 定义批量赋值，忽略未声明为数据库字段的键。
     * $mergeCompare 为 true 时同步比较基准；正常修改数据时保持 false，供 update() 检测变化。
     */
    function setData(array $data,bool $mergeCompare = false):static
    {
        $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
        $allProperties = $entityRef->allProperties();
        foreach ($data as $key => $val){
            if(!isset($allProperties[$key])){
                continue;
            }
            /** @var Property $property */
            $property = $allProperties[$key];
            $this->{$key} = FieldCodec::assign($property, $val);
            if ($mergeCompare) {
                $this->entityState->baseline[$key] = FieldCodec::compare($this->{$key});
                $this->entityState->providedFields[$key] = $val !== null;
            } else {
                // 普通赋值可以补关联键，原主键的写入基准仍由 mergeCompare 明确建立。
                $this->entityState->providedFields[$key] ??= false;
            }
        }
        return $this;
    }

    /** 部分投影仍可读取，但默认值不能成为数据库行的更新或删除依据。 */
    private static function hydrateEntity(string $class, array $row, ?AbstractEntity $entity = null): AbstractEntity
    {
        if ($entity === null) {
            $entity = new $class($row);
        } else {
            $entity->setData($row, true);
        }
        // 查询行决定已加载的字段，初始化默认值不能补齐投影中省略的键。
        $properties = ReflectionCache::getInstance()->parseEntity($class)->allProperties();
        $providedFields = [];
        foreach ($row as $field => $value) {
            if (isset($properties[$field])) {
                $providedFields[$field] = $value !== null;
            }
        }
        $entity->entityState->hydrated = true;
        $entity->entityState->providedFields = $providedFields;
        return $entity;
    }

    /** 判断全部或指定映射字段是否相对比较基准发生变化。 */
    public function hasChange(?string $field = null): bool
    {
        return $this->entityState->hasChange($this, $field);
    }

    /** 返回全部变化字段的当前属性值，Bean 等转换对象保持原实例，不消费查询配置或接受新基准。 */
    public function getChanges(): array
    {
        return $this->entityState->getChanges($this);
    }

    function all( bool $selectForUpdate = false ):ListResult
    {
        try { return $this->selectRows($this->queryLimit(), $selectForUpdate)['result']; }
        finally { $this->resetQueryOptions(); }
    }

    function chunk(callable $func,int $chunkSize = 10)
    {
        try {
            if ($chunkSize < 1) {
                throw new InvalidArgumentException('Chunk size must be greater than zero');
            }
            $selection = $this->queryLimit();
            // 固定入口处的查询条件，避免每页重复应用子类配置或使用回调改过的实体属性。
            $queryTemplate = clone $selection;
            $tableName = $connectionName = null;
            for ($pageNumber = 1; ; $pageNumber++) {
                // 内部翻页只更新 LIMIT，保留入口处的总数统计选项。
                $selection->__getQueryBuilder()->limit(Pagination::offset($chunkSize, $pageNumber), $chunkSize);
                $this->queryBuilder = $selection;
                $page = $this->selectRows($selection, tableName: $tableName, connectionName: $connectionName);
                // 回调可以切库或修改实体，后续页继续使用首个查询的数据源。
                $tableName ??= $page['table'];
                $connectionName ??= $page['connection'];
                $this->resetQueryOptions();
                foreach ($page['result']->list() as $item) {
                    if ($func($item) === false) { return; }
                }
                if ($page['rowCount'] < $chunkSize) { return; }
                // 下一页查询前释放本页结果，避免两页实体同时留在内存。
                unset($page, $item);
                $selection = clone $queryTemplate;
            }
        } finally {
            // 成功、失败或提前返回均消费本次查询配置，实体数据及比较基准不受影响。
            $this->resetQueryOptions();
        }
    }

    /**
     * 按稳定唯一字段 ASC 分块，默认使用自增字段；每条回调返回 false 时停止。
     * 返回已交付回调的记录数，包含返回 false 的那条记录。
     */
    public function chunkById(callable $func, int $chunkSize = 10, ?string $column = null): int
    {
        try {
            if ($chunkSize < 1) {
                throw new InvalidArgumentException('Chunk size must be greater than zero');
            }
            $reflection = ReflectionCache::getInstance()->parseEntity(static::class);
            $column ??= $reflection->getAutoIncrementProperty()?->name;
            if ($column === null) {
                throw new RuntimeError('chunkById requires a cursor column, an AutoIncrement field or a primary key');
            }
            $cursorColumn = TableReference::column($column);
            // SQL 使用完整列引用，结果行使用其中最后一段的原始字段名。
            preg_match('/(?:^|\.)`((?:[^`]|``)*)`\z/', $cursorColumn, $cursorParts);
            $cursorField = str_replace('``', '`', $cursorParts[1]);
            if (!isset($reflection->allProperties()[$cursorField])) {
                throw new RuntimeError('chunkById cursor column must refer to a mapped field: ' . $column);
            }
            $template = clone $this->queryLimit();
            $lastId = null;
            $delivered = 0;
            $tableName = $connectionName = null;
            while (true) {
                $selection = clone $template;
                // 原条件先成组，避免 OR 绕过本页的游标边界。
                $builder = $selection->__getQueryBuilder()->groupExistingWhere();
                if ($lastId !== null) { $builder->where($cursorColumn, $lastId, '>'); }
                $builder->reorder()->orderByRaw($cursorColumn . ' ASC')->limit($chunkSize);
                $this->queryBuilder = $selection;
                $page = $this->selectRows($selection, tableName: $tableName, connectionName: $connectionName,
                    cursorField: $cursorField);
                $tableName ??= $page['table'];
                $connectionName ??= $page['connection'];
                $this->resetQueryOptions();
                foreach ($page['result']->list() as $item) {
                    $delivered++;
                    if ($func($item) === false) { return $delivered; }
                }
                if ($page['rowCount'] < $chunkSize) { return $delivered; }
                $lastId = $page['nextId'];
                unset($page, $item);
            }
        } finally {
            $this->resetQueryOptions();
        }
    }

    /** 将实体字段转为输出值，同时应用隐藏字段和字段白名单。 */
    function toArray(bool $filterNull = false):array
    {
        $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
        $properties = $entityRef->allProperties();
        // 序列化只读取已有的输出配置，避免触发用于构建查询的逻辑。
        if ($this->queryBuilder !== null) {
            $properties = $this->queryBuilder->filterProperties($properties, true, inheritedOutput: $this->inheritedOutput);
        } elseif ($this->inheritedOutput !== []) {
            $properties = FieldSelection::filterProperties($properties,
                $this->inheritedOutput['fields'], $this->inheritedOutput['hideFields']);
        }
        return FieldCodec::values($this, $properties, $filterNull);
    }

    public function count(string|null $field = '*', string|null $group = null): int|array
    {
        try {
            $selection = $this->queryLimit();
            $fields = $selection->getFields()['fields'] ?? null;
            $query = $selection->__getQueryBuilder();
            $hasFields = $fields !== null;

            if ($hasFields) {
                $expressions = [];
                foreach ($fields as $fieldName) {
                    $expressions[] = SelectPlanner::aggregateExpression('COUNT', $fieldName, $fieldName, false);
                }
            } else {
                $expressions = [SelectPlanner::aggregateExpression('COUNT', $field ?? '*', 'count', false)];
            }

            $row = $this->selectAggregateRow($query, $expressions, $group);
            return $hasFields ? $row : ($row === [] ? 0 : $row['count']);
        } finally {
            // 成功、失败或提前返回均消费本次查询配置，实体数据及比较基准不受影响。
            $this->resetQueryOptions();
        }
    }

    public function sum(string|array $cols, string|null $group = null, bool $force = true): int|array|float|string
    {
        return $this->aggregate('SUM', $cols, $group, $force);
    }

    public function avg(string|array $cols, string|null $group = null, bool $force = true): int|array|float|string
    {
        return $this->aggregate('AVG', $cols, $group, $force);
    }

    public function max(string|array $cols, string|null $group = null, bool $force = true): int|array|float|string
    {
        return $this->aggregate('MAX', $cols, $group, $force);
    }

    public function min(string|array $cols, string|null $group = null, bool $force = true): int|array|float|string
    {
        return $this->aggregate('MIN', $cols, $group, $force);
    }

    function queryLimit():Query
    {
        if(!$this->queryBuilder){
            $this->queryBuilder = new Query($this);
        }
        return $this->queryBuilder;
    }

    function delete()
    {
        try {
            $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
            $hook = $entityRef->getOnDelete();
            if ($hook !== null && $this->callHook($hook) === false) {
                return false;
            }
            $query = $this->queryLimit()->__getQueryBuilder();
            $tableName = $this->tableName();
            [$primaryKeyName, $primaryKey] = $this->requirePrimaryKey($entityRef, 'delete');
            $query->groupExistingWhere()->where($primaryKeyName, $primaryKey)->delete($tableName);
            return FastDb::getInstance()->query($query, onQuery: $this->onQuery)->getAffectedRows() >= 1;
        } finally {
            // 成功、失败或提前返回均消费本次查询配置，实体数据及比较基准不受影响。
            $this->resetQueryOptions();
        }
    }

    /** 直接按条件删除，不执行实体的 OnDelete 钩子。 */
    public static function fastDelete(
        array|callable|string|int $deleteLimit,
        string|null $tableName = null,
        callable|null $onQuery = null
    ):int|null|string
    {

        if ($tableName === null) {
            $tableName = (new static())->tableName();
        }
        $query = self::fastWriteQuery($deleteLimit, 'delete record');
        $query->delete($tableName);
        return FastDb::getInstance()->query($query, onQuery: $onQuery)->getAffectedRows();
    }

    function update()
    {
        try {
            $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
            $hook = $entityRef->getOnUpdate();
            if ($hook !== null && $this->callHook($hook) === false) {
                return false;
            }
            $selection = $this->queryLimit();
            $query = $selection->__getQueryBuilder();
            $tableName = $this->tableName();
            if (in_array('IGNORE', $query->getQueryOptions(), true)) {
                throw new InvalidArgumentException('Entity update() does not support IGNORE; use QueryBuilder directly');
            }
            $properties = $selection->filterProperties($entityRef->allProperties(), builder: $query);
            [$primaryKeyName, $primaryKey] = $this->requirePrimaryKey($entityRef, 'update');
            $data = $this->entityState->changes($this, $properties, $primaryKeyName);
            if ($data === []) { return true; }
            // 将已有条件整体分组，保证调用方的 OR 也受原主键约束。
            $query->groupExistingWhere()->where($primaryKeyName, $primaryKey)->update($tableName, $data);
            $result = FastDb::getInstance()->query($query, onQuery: $this->onQuery);
            if ($result->getAffectedRows() <= 0) { return false; }
            $data[$primaryKeyName] = $primaryKey;
            $this->entityState->accept($data);
            return true;
        } finally {
            $this->resetQueryOptions();
        }
    }

    /** 直接写入给定数据，不执行实体的字段转换、变更检测或 OnUpdate 钩子。 */
    public static function fastUpdate(
        array|callable|string|int $updateLimit,
        array $data,
        string|null $tableName = null,
        callable|null $onQuery = null
    ):bool|int|string
    {
        if ($tableName === null) {
            $tableName = (new static())->tableName();
        }
        $query = self::fastWriteQuery($updateLimit, 'update record');
        $query->update($tableName,$data);
        return FastDb::getInstance()->query($query, onQuery: $onQuery)->getAffectedRows();
    }

    /** 直接分批新增，返回数据库报告的影响行数汇总。 */
    public static function fastInsertAll(iterable $rows, ?string $tableName = null, ?callable $onQuery = null,
        int $batchSize = 500): int|string
    {
        return self::writeBatch($rows, null, $tableName, $onQuery, $batchSize);
    }

    /** 按数据库主键或唯一索引冲突分批插入或更新，不执行实体转换及钩子。 */
    public static function fastUpsert(iterable $rows, array $updateColumns, ?string $tableName = null,
        ?callable $onQuery = null, int $batchSize = 500): int|string
    {
        return self::writeBatch($rows, $updateColumns, $tableName, $onQuery, $batchSize);
    }

    function insert(array|null $updateDuplicateCols = null)
    {
        try {
            $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
            $primaryKey = $entityRef->getPrimaryKey();
            if ($primaryKey !== null && $this->entityState->hydrated
                && empty($this->entityState->providedFields[$primaryKey])) {
                throw new RuntimeError('can not insert entity without primary key value');
            }
            $hook = $entityRef->getOnInsert();
            if ($hook !== null && $this->callHook($hook) === false) {
                return false;
            }
            // 省略值为 null 的属性，让数据库使用默认值。
            $selection = $this->queryLimit();
            $query = $selection->__getQueryBuilder();
            $tableName = $this->tableName();
            if (in_array('IGNORE', $query->getQueryOptions(), true)) {
                throw new InvalidArgumentException('Entity insert() does not support IGNORE; use QueryBuilder directly');
            }
            if ($updateDuplicateCols !== null) {
                if ($query->getDuplicateColumns() !== null) {
                    throw new InvalidArgumentException('Configure duplicate updates through insert() or onDuplicate()');
                }
                $query->onDuplicate($updateDuplicateCols);
            }
            $properties = $selection->filterProperties($entityRef->allProperties(), builder: $query);
            $data = FieldCodec::values($this, $properties, true);
            $compareValues = $data;
            // 构建 SQL 会清理选项，提前读取包括 func() 设置在内的冲突更新列。
            $duplicateColumns = $query->getDuplicateColumns();
            $query->insert($tableName, $data);
            if ($duplicateColumns) {
                // 构建器验证更新列后，只保留两个分支都写入实体值的字段。
                // 显式更新值可能覆盖实体值，因此对应字段保留原基准。
                $confirmed = [];
                foreach ($duplicateColumns as $key => $column) {
                    if (is_int($key) && array_key_exists($column, $compareValues)) {
                        $confirmed[$column] = $compareValues[$column];
                    }
                }
                $compareValues = $confirmed;
            }
            $autoIncrement = $entityRef->getAutoIncrementProperty();
            if ($autoIncrement !== null && array_key_exists($autoIncrement->name, $data)) {
                // 显式写入自增字段时保留调用方给出的值。
                $autoIncrement = null;
            }
            $result = FastDb::getInstance()->query($query, onQuery: $this->onQuery);
            if ($result->getResult() !== true || (!$duplicateColumns && $result->getAffectedRows() === 0)) {
                return false;
            }
            $insertId = $result->getInsertId();
            if ($autoIncrement !== null && $insertId >= 1) {
                $field = $autoIncrement->name;
                $this->{$field} = FieldCodec::assign($autoIncrement, $insertId);
                $compareValues[$field] = FieldCodec::compare($this->{$field});
            }
            $this->entityState->accept($compareValues);
            foreach ($compareValues as $field => $value) {
                $this->entityState->providedFields[$field] = $value !== null;
            }
            return true;
        } finally {
            // 插入结束后只保留本次显式隐藏配置。
            $this->resetInsertQueryOptions();
        }
    }

    public static function findRecord(
        callable|array|string|int $queryLimit,
        string|null $tableName = null,
        bool $selectForUpdate = false,
        callable|null $onQuery = null
    ): ?static
    {
        if ($tableName === null) {
            $tableName = (new static())->tableName();
        }
        $query = new QueryBuilder();
        self::applyQueryLimit($query, $queryLimit, 'find record');
        // 仅在未指定 LIMIT 时默认取一条，显式 LIMIT 中的偏移量由构造器原样保留。
        $rowCount = $query->getLimitRowCount();
        if ($rowCount === null) {
            $query->limit(1);
        } elseif ($rowCount > 1) {
            throw new InvalidArgumentException('findRecord() supports a LIMIT of at most one row');
        }
        if ($selectForUpdate) {
            $query->selectForUpdate();
        }
        $query->get($tableName);
        $result = FastDb::getInstance()->query($query, onQuery: $onQuery);
        return self::hydrateRows($result->getResult(), $result->getConnectionName())[0] ?? null;
    }

    public static function findAll(
        array|callable|string|null $queryLimit = null,
        string|null $tableName = null,
        bool $returnAsArray = false,
        bool $selectForUpdate = false,
        callable|null $onQuery = null
    ):mixed
    {
        if ($tableName === null) {
            $tableName = (new static())->tableName();
        }
        $query = new QueryBuilder();
        self::applyQueryLimit($query, $queryLimit, 'find all record');
        if($selectForUpdate){
            $query->selectForUpdate();
        }

        $query->get($tableName);
        $result = FastDb::getInstance()->query($query, onQuery: $onQuery);
        return $returnAsArray ? $result->getResult()
            : self::hydrateRows($result->getResult(), $result->getConnectionName());
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    protected function callHook(Call $callback):mixed
    {
        if (is_string($callback->callback)) {
            return $this->{$callback->callback}();
        }
        return ($callback->callback)($this);
    }

    /** @internal 直接读取关联声明并调用配置方法，不执行业务 getter。 */
    public function __relationPlan(string $method): RelationPlan
    {
        $relate = ReflectionCache::getInstance()->parseRelation(static::class, $method);
        $originalQuery = $this->queryBuilder;
        // 子类可能在 queryLimit() 中追加条件，预加载只允许修改临时配置。
        $this->queryBuilder = $originalQuery === null ? null : clone $originalQuery;
        try {
            $query = $this->queryLimit();
        } finally {
            $this->queryBuilder = $originalQuery;
        }
        return $this->prepareRelation($relate, $query);
    }

    protected function relateOne(Relate|null $relate = null,string|null $tableName = null):null|array|AbstractEntity
    {
        return $this->loadRelation(RelationType::One, $relate, $tableName);
    }

    protected function relateMany(Relate|null $relate = null,string|null $tableName = null)
    {
        return $this->loadRelation(RelationType::Many, $relate, $tableName);
    }

    function setOnQuery(?callable $call):static
    {
        $this->onQuery = $call;
        return $this;
    }

    // 内部实现按初始化、结果组装、写入与关联处理的顺序集中放置。

    private function init(?array $data = null)
    {
        $this->entityState = new EntityState();
        $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
        $hook = $entityRef->getOnInitialize();
        $hasData = !empty($data);
        // 通过缓存的属性元数据初始化字段，并建立默认值的比较基准。
        foreach ($entityRef->allProperties() as $property) {
            $name = $property->name;
            // 无 OnInitialize 钩子且构造数据已提供该字段时，交由 setData() 一次完成赋值与基准建立，避免双倍转换。
            if ($hasData && $hook === null && array_key_exists($name, $data)) {
                continue;
            }
            $defaultValue = $property->getDefaultValue();
            // 非空无默认值的 BackedEnum 无法由 null 构造，保持未初始化等待赋值（与非空标量一致）。
            if ($defaultValue === null && !$property->allowNull
                && ($property->convertMode === Property::CONVERT_BACKED_ENUM_INT
                    || $property->convertMode === Property::CONVERT_BACKED_ENUM_STRING)) {
                $this->entityState->baseline[$name] = null;
                continue;
            }
            $value = FieldCodec::assign($property, $defaultValue);
            if ($value !== null || $property->allowNull) {
                $this->{$name} = $value;
            }
            // 类型属性可能在赋值时转换默认值，按实际属性值建立比较基准。
            $this->entityState->baseline[$name] = FieldCodec::compare($this->{$name} ?? null);
        }
        if ($hook !== null) {
            $this->callHook($hook);
        }
    }

    /**
     * 列表与两种分块共用查询和结果组装，分块入口负责保存首次查询的数据源。
     * @return array{result: ListResult, table: string, connection: string, rowCount: int, nextId: mixed}
     */
    private function selectRows(Query $selection, bool $selectForUpdate = false, ?string $tableName = null,
        ?string $connectionName = null, ?string $cursorField = null): array
    {
        $query = $selection->__getQueryBuilder();
        $fields = $selection->getFields();
        $returnAsArray = $fields['returnAsArray'] ?? false;
        if ($selectForUpdate) { $query->selectForUpdate(); }
        $tableName ??= $this->tableName();
        $query->get($tableName, null, $fields['fields'] ?? null);
        $relations = $selection->getRelations();
        $hideFields = $selection->getHideFields() ?? [];
        $persistFieldLimit = !$returnAsArray && $selection->isPersistFieldLimit();
        $withTotalCount = in_array('SQL_CALC_FOUND_ROWS', $query->getLastQueryOptions(), true);
        $db = FastDb::getInstance();
        $result = $db->query($query, onQuery: $this->onQuery, connection: $connectionName);
        $parentQueryConnection = $result->getConnectionName();
        $total = null;
        if ($withTotalCount) {
            // FOUND_ROWS() 读取当前会话的统计，在回填实体和查询关联前执行。
            $count = $db->rawQuery('SELECT FOUND_ROWS() as count', connection: $parentQueryConnection);
            $total = (int) $count->getResultOne()['count'];
        }
        $rows = $result->getResult();
        // 翻页依据在回填前从原始行读取，字段隐藏和实体转换只影响交付的数据。
        $rowCount = count($rows);
        $nextId = null;
        if ($cursorField !== null && $rowCount > 0) {
            $nextId = $rows[array_key_last($rows)][$cursorField]
                ?? throw new RuntimeError('chunkById requires a non-null cursor value for column: ' . $cursorField);
        }
        // SQL 结果列已经按投影及别名命名，序列化只匹配这些实际列名。
        $inheritedOutput = $persistFieldLimit && $rows !== []
            ? ['fields' => array_keys($rows[array_key_first($rows)]), 'hideFields' => $hideFields] : [];
        $list = self::hydrateRows($rows, $parentQueryConnection, $returnAsArray, $hideFields, $inheritedOutput);
        if ($relations !== []) {
            $list = (new RelationPreloader())->load(static::class, $list, $rows, $relations, $returnAsArray,
                $parentQueryConnection, $hideFields,
                fn (QueryBuilder $builder, string $connection) => $db->query($builder, connection: $connection, onQuery: $this->onQuery),
                self::hydrateEntity(...),
                static fn (AbstractEntity $parent, string $cacheKey, mixed $data) => $parent->primeRelation($cacheKey, $data));
        }
        return [
            'result' => new ListResult($list, $total),
            'table' => $tableName,
            'connection' => $parentQueryConnection,
            'rowCount' => $rowCount,
            'nextId' => $nextId,
        ];
    }

    /** 查询与分块共用字段隐藏和实体回填，使用 SQL 实际执行的连接。 */
    private static function hydrateRows(array $rows, string $queryConnection, bool $returnAsArray = false,
        array $hideFields = [], array $inheritedOutput = []): array
    {
        if ($returnAsArray && $hideFields === []) { return $rows; }
        if ($rows === []) { return []; }

        $list = [];
        $db = $returnAsArray ? null : FastDb::getInstance();
        // 回填使用查询连接，避免实体初始化或属性转换器中的选库影响调用方。
        $connectionToRestore = $db?->selectConnection();
        $needsPerRowReset = false;
        if ($db !== null) {
            $entityRef = ReflectionCache::getInstance()->parseEntity(static::class);
            $needsPerRowReset = $entityRef->getOnInitialize() !== null;
            if (!$needsPerRowReset) {
                foreach ($entityRef->allProperties() as $property) {
                    if ($property->convertMode === Property::CONVERT_INTERFACE
                        || $property->convertMode === Property::CONVERT_SPL_BEAN) {
                        $needsPerRowReset = true;
                        break;
                    }
                }
            }
            $db->selectConnection($queryConnection);
        }
        try {
            foreach ($rows as $item) {
                foreach ($hideFields as $field) {
                    unset($item[$field]);
                }
                if ($returnAsArray) {
                    $list[] = $item;
                    continue;
                }

                // 仅当存在初始化钩子或自定义对象转换器时才可能切库，逐行重置为查询连接。
                if ($needsPerRowReset) {
                    $db->selectConnection($queryConnection);
                }
                $entity = self::hydrateEntity(static::class, $item);
                $entity->inheritedOutput = $inheritedOutput;
                $list[] = $entity;
            }
        } finally {
            if ($db !== null) {
                $db->selectConnection($connectionToRestore);
            }
        }
        return $list;
    }

    private function aggregate(string $aggregate, string|array $cols, string|null $group = null, bool $force = false): int|array|float|string
    {
        try {
            $cols = is_array($cols) ? $cols : [$cols];
            if ($cols === []) {
                throw new InvalidArgumentException('Aggregate requires at least one column');
            }
            $multiFields = count($cols) > 1;

            // 复用驱动的字段引用和别名规则，支持限定列名及保留字字段。
            $fields = [];
            foreach ($cols as $column) {
                $fields[] = SelectPlanner::aggregateExpression($aggregate, $column, $column, false);
            }
            $query = $this->queryLimit()->__getQueryBuilder();
            $ret = $this->selectAggregateRow($query, $fields, $group);
            if ($ret === []) {
                return $multiFields ? [] : 0;
            }
            if ($multiFields) {
                if ($force) {
                    foreach ($ret as &$row) {
                        $row = (float) $row;
                    }
                    unset($row);
                }
                return $ret;
            } else {
                $ret = $ret[array_key_first($ret)] ?? 0;
                if ($force) {
                    return (float) $ret;
                }
                return $ret;
            }
        } finally {
            // 成功、失败或提前返回均消费本次查询配置，实体数据及比较基准不受影响。
            $this->resetQueryOptions();
        }
    }

    private function selectAggregateRow(QueryBuilder $query, array $fields, ?string $group): array
    {
        if ($group !== null) {
            $query->groupBy($group);
        }
        $query->get($this->tableName(), 1, $fields);
        return FastDb::getInstance()->query($query, onQuery: $this->onQuery)->getResult()[0] ?? [];
    }

    private static function fastWriteQuery(array|callable|string|int $limit, string $operation): QueryBuilder
    {
        if ($limit === '') {
            throw new InvalidArgumentException('Fast writes require a non-empty primary key');
        }
        $query = new QueryBuilder();
        self::applyQueryLimit($query, $limit, $operation);
        if (!$query->hasWhere()) {
            throw new InvalidArgumentException('Fast writes require a WHERE condition');
        }
        return $query;
    }

    /** 标量是主键，数组是条件；数组或字符串形式的回调由调用方显式转换。 */
    private static function applyQueryLimit(QueryBuilder $query, array|callable|string|int|null $limit,
        string $operation): void
    {
        if (is_string($limit) || is_int($limit)) {
            $key = ReflectionCache::getInstance()->parseEntity(static::class)->getPrimaryKey();
            if ($key === null) { throw new RuntimeError('entity can not ' . $operation . ' without primary key define'); }
            $query->where($key, $limit);
        } elseif (is_array($limit)) {
            foreach ($limit as $column => $value) {
                if (!is_string($column)) {
                    throw new InvalidArgumentException('Query conditions require column names as array keys');
                }
                if (is_array($value)) {
                    if (!array_is_list($value) || count($value) < 2 || count($value) > 3) {
                        throw new InvalidArgumentException('Array conditions require [value, operator, optional conjunction]');
                    }
                    $query->where($column, ...$value);
                } else {
                    $query->where($column, $value);
                }
            }
        } elseif ($limit !== null) {
            $limit($query);
        }
    }

    private static function writeBatch(iterable $rows, ?array $updates, ?string $tableName,
        ?callable $onQuery, int $batchSize): int|string
    {
        $db = FastDb::getInstance();
        $entryConnection = $db->selectConnection();
        return BatchWriter::write($rows, $updates, $batchSize,
            static function () use ($db, $entryConnection, $tableName): array {
                if ($tableName !== null) { return [$tableName, $entryConnection]; }
                $visible = $db->selectConnection();
                $db->selectConnection($entryConnection);
                try {
                    $table = (new static())->tableName();
                    return [$table, $db->selectConnection()];
                } finally { $db->selectConnection($visible); }
            },
            static fn (QueryBuilder $query, string $connection) => $db->query($query, onQuery: $onQuery, connection: $connection)->getAffectedRows());
    }

    private function resetQueryOptions():void
    {
        // 只清理查询状态，不清空实体属性、比较基准或查询回调。
        $this->queryBuilder = null;
    }

    private function resetInsertQueryOptions(): void
    {
        $hideFields = $this->queryBuilder?->getHideFields();
        $this->queryBuilder = $hideFields === null ? null : (new Query($this))->hideFields($hideFields);
    }

    /**
     * 校验实例写入使用的原主键。
     * @return array{string, mixed}
     */
    private function requirePrimaryKey(EntityReflection $entityRef, string $operation): array
    {
        $key = $entityRef->getPrimaryKey()
            ?? throw new RuntimeError("can not {$operation} entity without primary key set");
        // 未赋值、null 和空字符串视为缺失，整数 0 和字符串 '0' 都是有效主键。
        if (($this->entityState->hydrated && empty($this->entityState->providedFields[$key]))
            || !isset($this->{$key}) || $this->{$key} === '') {
            throw new RuntimeError("can not {$operation} entity without primary key value");
        }
        return [$key, $this->entityState->primaryKey($this, $key)];
    }

    /** 按需加载和预加载都在确定目标表和连接后转换父键。 */
    private function prepareRelation(Relate $relate, Query $query, ?string $tableName = null): RelationPlan
    {
        $parentField = $relate->selfProperty;
        if (!array_key_exists($parentField, $this->entityState->providedFields)
            || (!isset($this->{$parentField}) && !array_key_exists($parentField, get_object_vars($this)))) {
            throw new RuntimeError('Relation requires a loaded or explicitly assigned parent field: ' . $parentField);
        }
        if ($relate->returnAsArray) { $query->returnAsArray(); }
        $builder = $query->__getQueryBuilder();
        if ($relate->configure !== null) {
            $this->{$relate->configure}($builder);
        }
        $fields = $query->getFields();
        $returnAsArray = $fields['returnAsArray'] ?? false;
        $needsTarget = $relate->type === RelationType::One && !$returnAsArray;
        $target = null;
        if ($needsTarget || $tableName === null) {
            $target = new $relate->targetEntity();
            $tableName ??= $target->tableName();
        }
        $connectionName = FastDb::getInstance()->selectConnection();
        $parentValue = FieldCodec::compare($this->{$parentField});
        // 一对一实体直接填充已构造的目标实例。
        return new RelationPlan($relate, $tableName, $builder, $fields['fields'] ?? null,
            $returnAsArray, $connectionName, $parentValue,
            $needsTarget ? $target : null);
    }

    private function loadRelation(RelationType $expectedType, ?Relate $relate, ?string $tableName): mixed
    {
        try {
            $metadata = ReflectionCache::getInstance();
            if ($relate === null) {
                // 跳过 loadRelation() 和 relateOne()/relateMany()，读取业务 getter 的注解。
                $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                $relate = $metadata->parseRelation(static::class, $trace[2]['function']);
            } else {
                $relate = $metadata->resolveRelation(static::class, $relate);
            }
            // 声明与调用入口必须一致，在配置、缓存读取和 SQL 执行前拦截。
            if ($relate->type !== $expectedType) {
                throw new RuntimeError('Declared relation type does not match its getter');
            }
            $plan = $this->prepareRelation($relate, $this->queryLimit(), $tableName);
            $this->relationLoader ??= new RelationLoader();
            return $this->relationLoader->load($plan, function (QueryBuilder $query) use ($plan): QueryResult {
                $result = FastDb::getInstance()->query($query, onQuery: $this->onQuery, connection: $plan->connectionName);
                // SQL 已执行，当前查询配置在回填结果前就可以释放。
                $this->resetQueryOptions();
                return $result;
            }, self::hydrateEntity(...));
        } finally {
            $this->resetQueryOptions();
        }
    }
}
