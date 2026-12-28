<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper;

use BackedEnum;
use BadMethodCallException;
use Closure;
use DateTimeInterface;
use Generator;
use Illuminate\Contracts\Filesystem\Factory as StorageFactory;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\Eloquent\Attributes\Scope as ScopeAttribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Disk;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\Attributes\Rules;
use JacobJoergensen\LaravelPaper\Attributes\Timestamps;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Contracts\DriverContract;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\Contracts\ScopeContract;
use JacobJoergensen\LaravelPaper\Contracts\StorageAdapterContract;
use JacobJoergensen\LaravelPaper\Drivers\DriverRegistry;
use JacobJoergensen\LaravelPaper\Exceptions\ContentPathNotFoundException;
use JacobJoergensen\LaravelPaper\Exceptions\FileParseException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidModelException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidSlugException;
use JacobJoergensen\LaravelPaper\Exceptions\PaperException;
use JacobJoergensen\LaravelPaper\Relations\BelongsToManyPaper;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;
use JacobJoergensen\LaravelPaper\Relations\PaperRelation;
use JacobJoergensen\LaravelPaper\Rules\PaperUniqueRule;
use JacobJoergensen\LaravelPaper\StorageAdapters\BestEffortWriter;
use JacobJoergensen\LaravelPaper\StorageAdapters\DiskAdapter;
use JacobJoergensen\LaravelPaper\StorageAdapters\LocalAdapter;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * @template TModel of Model&PaperModel
 *
 * @phpstan-type Where array{type: string, boolean: string, column?: string, second?: string, operator?: string, value?: DateTimeInterface|scalar|null, values?: array<int, DateTimeInterface|scalar|null>, caseSensitive?: bool, wheres?: list<array{type: string, boolean: string}>, not?: bool, relation?: string, count?: int, constraint?: ?Closure, lookup?: array<int|string, int>}
 *
 * @phpstan-import-type ManifestEntry from PaperManifest
 * @phpstan-import-type ManifestFile from PaperManifest
 */
final class PaperQueryBuilder
{
    private const array OPERATORS = ['=', '==', '===', '!=', '<>', '!==', '>', '>=', '<', '<=', 'like', 'not like'];

    private const array EQUALITY_OPERATORS = ['=', '==', '===', '!=', '<>', '!=='];

    private const array NULL_KEEPING_CASTS = [
        'int', 'integer', 'real', 'float', 'double', 'decimal', 'string', 'bool', 'boolean',
        'date', 'datetime', 'custom_datetime', 'immutable_date', 'immutable_datetime',
        'immutable_custom_datetime', 'timestamp',
    ];

    private const string WINDOWS_RESERVED_NAME = '/^(CON|PRN|AUX|NUL|COM[1-9¹²³]|LPT[1-9¹²³]) *(\.|$)/iu';

    /**
     * @var list<Where>
     */
    private array $wheres = [];

    /**
     * @var array<string, list<Where>>
     */
    private array $scopeWheres = [];

    /**
     * @var array<string, callable(Model): list<mixed>>
     */
    private array $valueResolvers = [];

    /**
     * @var array<int, array{column: string, direction: string}>
     */
    private array $orders = [];

    /**
     * @var array<string, array<int, array{column: string, direction: string}>>
     */
    private array $scopeOrders = [];

    private ?int $limitValue = null;

    private int $offsetValue = 0;

    private bool $randomOrder = false;

    /**
     * @var array<string, true>
     */
    private array $scopeRandomOrders = [];

    /**
     * @var array<string, ?Closure>
     */
    private array $with = [];

    /**
     * @var array<string, array{relation: string, constraint: ?Closure, function: 'count'|'exists'|'max'|'sum', column: ?string}>
     */
    private array $aggregates = [];

    /**
     * @var ?TModel
     */
    private ?Model $model = null;

    private bool $updatedAtResolved = false;

    private ?string $updatedAtColumn = null;

    /**
     * @var array<class-string<PaperModel>, array{driver: DriverContract, adapter: StorageAdapterContract, usesDisk: bool, nested: bool, timestamps: bool, declaredContentPath: string}>
     */
    private static array $resolved = [];

    /**
     * @var array<class-string<PaperModel>, StorageAdapterContract>
     */
    private static array $fakes = [];

    /**
     * @internal
     *
     * @param  class-string<TModel>  $modelClass
     */
    public function __construct(
        private readonly ContentSource $source,
        private readonly PaperManifest $manifest,
        private readonly string $modelClass,
    ) {}

    /**
     * @internal
     *
     * @template TTarget of Model&PaperModel
     *
     * @param  class-string<TTarget>  $modelClass
     * @return self<TTarget>
     */
    public static function forModel(string $modelClass): self
    {
        $builder = new self(self::sourceFor($modelClass), app(PaperManifest::class), $modelClass);

        $builder->applyGlobalScopes();

        return $builder;
    }

    private function applyGlobalScopes(): void
    {
        $model = $this->model();

        /**
         * @var array<string, Closure|ScopeContract<TModel>> $scopes
         */
        $scopes = $model->getGlobalScopes();

        foreach ($scopes as $identifier => $scope) {
            if ($scope instanceof Closure) {
                $scope($this);
            } else {
                $scope->apply($this, $model);
            }

            $added = array_splice($this->wheres, 0);

            if ($added !== []) {
                $this->scopeWheres[$identifier] = $added;
            }

            $ordered = array_splice($this->orders, 0);

            if ($ordered !== []) {
                $this->scopeOrders[$identifier] = $ordered;
            }

            if ($this->randomOrder) {
                $this->scopeRandomOrders[$identifier] = true;
                $this->randomOrder = false;
            }
        }
    }

    /**
     * @param  ScopeContract<TModel>|string  $scope
     */
    public function withoutGlobalScope(ScopeContract|string $scope): static
    {
        $identifier = is_string($scope) ? $scope : $scope::class;

        unset(
            $this->scopeWheres[$identifier],
            $this->scopeOrders[$identifier],
            $this->scopeRandomOrders[$identifier],
        );

        return $this;
    }

    /**
     * @param  ?array<int, ScopeContract<TModel>|string>  $scopes
     */
    public function withoutGlobalScopes(?array $scopes = null): static
    {
        if ($scopes === null) {
            $this->scopeWheres = [];
            $this->scopeOrders = [];
            $this->scopeRandomOrders = [];

            return $this;
        }

        foreach ($scopes as $scope) {
            $this->withoutGlobalScope($scope);
        }

        return $this;
    }

    /**
     * @internal
     */
    public function useWritePdo(): static
    {
        return $this;
    }

    /**
     * @internal
     *
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function sourceFor(string $modelClass): ContentSource
    {
        $resolved = self::resolveFor($modelClass);

        $declared = new $modelClass()->getContentPath();
        $path = rtrim($declared, '/\\');
        $isAbsolute = preg_match('~^([A-Za-z]:)?[/\\\\]~', $path) === 1;
        $contentPath = $resolved['usesDisk'] || $isAbsolute ? $path : base_path($path);

        return new ContentSource($resolved['adapter'], $resolved['driver'], $contentPath, $resolved['nested']);
    }

    /**
     * @param  class-string<PaperModel>  $modelClass
     * @return array{driver: DriverContract, adapter: StorageAdapterContract, usesDisk: bool, nested: bool, timestamps: bool, declaredContentPath: string}
     */
    private static function resolveFor(string $modelClass): array
    {
        if (! isset(self::$resolved[$modelClass])) {
            if (
                ! is_subclass_of($modelClass, PaperModel::class)
                || ! in_array(Paper::class, class_uses_recursive($modelClass), true)
            ) {
                throw InvalidModelException::missingContract($modelClass);
            }

            $driver = self::attributeFor($modelClass, Driver::class) ?? new Driver('markdown');
            $contentPath = self::attributeFor($modelClass, ContentPath::class) ?? new ContentPath('content');
            $diskName = self::attributeFor($modelClass, Disk::class)?->name;

            if ($diskName === null) {
                $adapter = new LocalAdapter(app(Filesystem::class), storage_path('framework/cache/paper'));
            } else {
                $disk = app(StorageFactory::class)->disk($diskName);
                $adapter = new DiskAdapter($disk, $diskName);
            }

            self::$resolved[$modelClass] = [
                'driver' => app(DriverRegistry::class)->resolve($driver->name),
                'adapter' => $adapter,
                'usesDisk' => $diskName !== null,
                'nested' => $contentPath->nested,
                'timestamps' => self::attributeFor($modelClass, Timestamps::class) !== null,
                'declaredContentPath' => $contentPath->path,
            ];
        }

        $resolved = self::$resolved[$modelClass];

        if (isset(self::$fakes[$modelClass])) {
            $resolved['adapter'] = self::$fakes[$modelClass];
        }

        return $resolved;
    }

    /**
     * @internal
     *
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function usesTimestamps(string $modelClass): bool
    {
        return self::resolveFor($modelClass)['timestamps'];
    }

    /**
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function driverFor(string $modelClass): DriverContract
    {
        return self::resolveFor($modelClass)['driver'];
    }

    /**
     * @internal
     *
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function declaredContentPath(string $modelClass): string
    {
        return self::resolveFor($modelClass)['declaredContentPath'];
    }

    /**
     * @template TAttribute of object
     *
     * @param  class-string<PaperModel>  $modelClass
     * @param  class-string<TAttribute>  $attribute
     * @return ?TAttribute
     */
    private static function attributeFor(string $modelClass, string $attribute): ?object
    {
        $reflection = new ReflectionClass($modelClass);

        do {
            $declared = $reflection->getAttributes($attribute)[0] ?? null;

            if ($declared !== null) {
                return $declared->newInstance();
            }
        } while ($reflection = $reflection->getParentClass());

        return null;
    }

    /**
     * @internal
     *
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function forgetCache(string $modelClass): void
    {
        unset(self::$resolved[$modelClass]);
    }

    /**
     * @internal
     *
     * @param  class-string<PaperModel>  $modelClass
     */
    public static function fake(string $modelClass, StorageAdapterContract $adapter): void
    {
        self::$fakes[$modelClass] = $adapter;
    }

    /**
     * @internal
     */
    public static function forgetFakes(): void
    {
        self::$fakes = [];
    }

    /**
     * @return TModel
     */
    private function model(): Model
    {
        return $this->model ??= new $this->modelClass;
    }

    /**
     * @internal
     *
     * @template TRelation of PaperRelation<Model&PaperModel> = PaperRelation<Model&PaperModel>
     *
     * @param  class-string<TRelation>  $type
     * @return TRelation
     */
    public static function relationFor(Model $model, string $name, string $type = PaperRelation::class): PaperRelation
    {
        if (! method_exists($model, $name)) {
            throw new BadMethodCallException(sprintf('Relation %s::%s does not exist.', $model::class, $name));
        }

        $relation = $model->{$name}();

        if (! $relation instanceof $type) {
            throw new BadMethodCallException(
                sprintf('Relation %s::%s must return %s.', $model::class, $name, $type)
            );
        }

        return $relation;
    }

    /**
     * @internal
     */
    public static function guardSlug(string $slug): void
    {
        if (! self::validSlug($slug)) {
            throw InvalidSlugException::forSlug($slug);
        }
    }

    private static function validSlug(string $slug): bool
    {
        $segments = explode('/', $slug);

        $malformed = $slug === ''
            || str_contains($slug, '\\')
            || str_contains($slug, "\0")
            || str_starts_with($slug, '/')
            || str_ends_with($slug, '/')
            || str_contains($slug, '//')
            || array_any($segments, fn (string $segment): bool => str_starts_with($segment, '.'));

        return ! $malformed;
    }

    /**
     * @internal
     */
    public static function guardWritableSlug(string $slug, bool $nested): void
    {
        self::guardSlug($slug);

        if (! $nested && str_contains($slug, '/')) {
            throw InvalidSlugException::requiresNesting($slug);
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        $segments = explode('/', $slug);
        $reserved = fn (string $segment): bool => preg_match(self::WINDOWS_RESERVED_NAME, $segment) === 1;
        $trailing = fn (string $segment): bool => str_ends_with($segment, '.') || str_ends_with($segment, ' ');

        $unsupported = preg_match('/[<>:"|?*\x01-\x1F]/', $slug) === 1
            || array_any($segments, $reserved)
            || array_any($segments, $trailing);

        if ($unsupported) {
            throw InvalidSlugException::forWindows($slug);
        }
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $columns
     * @return array<string, float|int>
     */
    public static function incrementAmounts(array $columns, string $method): array
    {
        $amounts = [];

        foreach ($columns as $column => $amount) {
            if (! is_numeric($amount)) {
                throw new InvalidArgumentException("Non-numeric value passed as $method amount for column: '$column'.");
            }

            if (! is_string($column)) {
                throw new InvalidArgumentException("Non-associative array passed to {$method}Each method.");
            }

            $amounts[$column] = $amount + 0;
        }

        return $amounts;
    }

    /**
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function increment(string $column, mixed $amount = 1, array $extra = []): int
    {
        return $this->incrementEach([$column => $amount], $extra);
    }

    /**
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function decrement(string $column, mixed $amount = 1, array $extra = []): int
    {
        return $this->decrementEach([$column => $amount], $extra);
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): int
    {
        $amounts = self::incrementAmounts($columns, 'increment');

        $write = fn (PaperModel $model): bool => $model->incrementEach($amounts, $extra) !== false;

        return $this->writeEach($write);
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): int
    {
        $amounts = self::incrementAmounts($columns, 'decrement');

        $write = fn (PaperModel $model): bool => $model->decrementEach($amounts, $extra) !== false;

        return $this->writeEach($write);
    }

    /**
     * @param  Closure(TModel): bool  $write
     */
    private function writeEach(Closure $write): int
    {
        return $this->manifest->deferring(function () use ($write): int {
            $written = 0;

            foreach ($this->getModels() as $model) {
                if ($write($model)) {
                    $written++;
                }
            }

            return $written;
        });
    }

    /**
     * @return ?TModel
     */
    public function find(string $slug): ?Model
    {
        $model = $this->locate([$slug])[0] ?? null;

        if ($model !== null) {
            $this->eagerLoadRelations([$model]);
            $this->fireRetrieved($model);
        }

        return $model;
    }

    /**
     * @return TModel
     */
    public function findOrFail(string $slug): Model
    {
        $model = $this->find($slug);

        if ($model === null) {
            throw new ModelNotFoundException()->setModel($this->modelClass, [$slug]);
        }

        return $model;
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TModel|TValue
     */
    public function findOr(string $slug, Closure $callback): mixed
    {
        return $this->find($slug) ?? $callback();
    }

    /**
     * @param  array<int, ?scalar>|Arrayable<int, ?scalar>  $ids
     * @return Collection<int, TModel>
     */
    public function findMany(array|Arrayable $ids): Collection
    {
        $ids = $ids instanceof Arrayable ? $ids->toArray() : $ids;
        $present = array_filter($ids, fn (mixed $id): bool => $id !== null);
        $slugs = array_unique(array_map(strval(...), $present));
        $models = $this->locate(array_values($slugs));

        $collection = $this->model()->newCollection($models);

        $this->loadResults($models);

        return $collection;
    }

    /**
     * @param  list<string>  $slugs
     * @return list<TModel>
     */
    private function locate(array $slugs): array
    {
        foreach ($slugs as $slug) {
            self::guardSlug($slug);
        }

        $entries = $this->readManifest(fn (): array => $this->manifest->recordsFor($this->source, $slugs));

        $models = array_map($this->hydrate(...), array_values($entries));

        if ($this->allWheres() === []) {
            return $models;
        }

        return array_values(array_filter($models, $this->matchesWheres(...)));
    }

    /**
     * @param  (Closure(static): mixed)|string|array<array-key, mixed>  $column
     */
    public function where(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
        string $boolean = 'and',
    ): static {
        if (is_array($column)) {
            return $this->addArrayOfWheres($column, $boolean);
        }

        if ($column instanceof Closure) {
            return $this->whereGroup($column, $boolean);
        }

        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        if ($value === null) {
            return in_array($operator, ['!=', '<>', '!=='], true)
                ? $this->whereNotNull($column, $boolean)
                : $this->whereNull($column, $boolean);
        }

        $this->wheres[] = [
            'type' => 'basic',
            'column' => $column,
            'operator' => $operator,
            'value' => $this->whereValue($value),
            'boolean' => $boolean,
        ];

        return $this;
    }

    /**
     * @param  array<array-key, mixed>  $conditions
     */
    private function addArrayOfWheres(array $conditions, string $boolean): static
    {
        if ($conditions === []) {
            return $this;
        }

        return $this->whereGroup(function (self $query) use ($conditions): void {
            foreach ($conditions as $key => $value) {
                if (is_string($key)) {
                    $query->where($key, '=', $this->whereValue($value));

                    continue;
                }

                $malformed = ! is_array($value)
                    || ! is_string($value[0] ?? null)
                    || count($value) < 2
                    || count($value) > 3;

                if ($malformed) {
                    throw new InvalidArgumentException('Each array condition must be [column, value] or [column, operator, value].');
                }

                $column = $value[0];

                if (count($value) === 2) {
                    $query->where($column, '=', $this->whereValue($value[1]));

                    continue;
                }

                $query->where($column, $this->whereValue($value[1]), $this->whereValue($value[2]));
            }
        }, $boolean);
    }

    private function whereValue(mixed $value): null|bool|Carbon|float|int|string
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if ($value !== null && ! is_scalar($value)) {
            throw new InvalidArgumentException(
                sprintf('A where value must be scalar or null, %s given.', get_debug_type($value))
            );
        }

        return $value;
    }

    /**
     * @template TValue
     *
     * @param  TValue  $operator
     * @param  TValue  $value
     * @return array{string, TValue}
     */
    private function resolveOperator(mixed $operator, mixed $value, bool $valueOnly): array
    {
        if ($valueOnly) {
            return ['=', $operator];
        }

        if ($operator === null && $value === null) {
            return ['=', $value];
        }

        if (! is_string($operator)) {
            throw new InvalidArgumentException(
                sprintf('A where operator must be a string, %s given.', get_debug_type($operator))
            );
        }

        $operator = strtolower($operator);

        $this->guardOperator($operator);

        if ($value === null && ! in_array($operator, self::EQUALITY_OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf('Operator %s cannot be used with a null value.', $operator));
        }

        return [$operator, $value];
    }

    private function guardOperator(string $operator): void
    {
        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported where operator: %s.', $operator));
        }
    }

    /**
     * @param  (Closure(static): mixed)|string|array<array-key, mixed>  $column
     */
    public function orWhere(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * @param  (Closure(static): mixed)|string|array<array-key, mixed>  $column
     */
    public function whereNot(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
        string $boolean = 'and',
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        $condition = fn (self $query): self => $query->where($column, $operator, $value);

        return $this->whereGroup($condition, $boolean, not: true);
    }

    /**
     * @param  (Closure(static): mixed)|string|array<array-key, mixed>  $column
     */
    public function orWhereNot(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->whereNot($column, $operator, $value, 'or');
    }

    private function whereGroup(callable $callback, string $boolean, bool $not = false): static
    {
        $nested = new self($this->source, $this->manifest, $this->modelClass);
        $callback($nested);

        if ($nested->wheres === []) {
            return $this;
        }

        $this->wheres[] = [
            'type' => 'group',
            'wheres' => $nested->wheres,
            'boolean' => $boolean,
            'not' => $not,
        ];

        return $this;
    }

    public function whereDate(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('date', $column, $operator, $value, $boolean);
    }

    public function orWhereDate(string $column, mixed $operator, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('date', $column, $operator, $value, 'or');
    }

    public function whereYear(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('year', $column, $operator, $value, $boolean);
    }

    public function orWhereYear(string $column, mixed $operator, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('year', $column, $operator, $value, 'or');
    }

    public function whereMonth(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('month', $column, $operator, $value, $boolean);
    }

    public function orWhereMonth(string $column, mixed $operator, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('month', $column, $operator, $value, 'or');
    }

    public function whereDay(string $column, mixed $operator, mixed $value = null, string $boolean = 'and'): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('day', $column, $operator, $value, $boolean);
    }

    public function orWhereDay(string $column, mixed $operator, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->addDateWhere('day', $column, $operator, $value, 'or');
    }

    private function addDateWhere(string $type, string $column, string $operator, mixed $value, string $boolean): static
    {
        if ($value instanceof DateTimeInterface) {
            $carbon = Carbon::instance($value);
            $value = match ($type) {
                'date' => $carbon->format('Y-m-d'),
                'year' => $carbon->year,
                'month' => $carbon->month,
                default => $carbon->day,
            };
        }

        $this->wheres[] = [
            'type' => $type,
            'column' => $column,
            'operator' => $operator,
            'value' => $this->whereValue($value),
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function has(
        string $relation,
        string $operator = '>=',
        int $count = 1,
        string $boolean = 'and',
        ?Closure $constraint = null,
    ): static {
        return $this->addHasWhere($relation, $constraint, $operator, $count, $boolean);
    }

    public function orHas(string $relation, string $operator = '>=', int $count = 1): static
    {
        return $this->addHasWhere($relation, null, $operator, $count, 'or');
    }

    public function doesntHave(string $relation, string $boolean = 'and', ?Closure $constraint = null): static
    {
        return $this->addHasWhere($relation, $constraint, '<', 1, $boolean);
    }

    public function orDoesntHave(string $relation): static
    {
        return $this->addHasWhere($relation, null, '<', 1, 'or');
    }

    public function whereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
        string $boolean = 'and',
    ): static {
        return $this->addHasWhere($relation, $constraint, $operator, $count, $boolean);
    }

    public function withWhereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
    ): static {
        $this->whereHas($relation, $constraint, $operator, $count);

        return $constraint === null ? $this->with($relation) : $this->with($relation, $constraint);
    }

    public function orWhereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
    ): static {
        return $this->addHasWhere($relation, $constraint, $operator, $count, 'or');
    }

    public function whereDoesntHave(string $relation, ?Closure $constraint = null, string $boolean = 'and'): static
    {
        return $this->addHasWhere($relation, $constraint, '<', 1, $boolean);
    }

    public function orWhereDoesntHave(string $relation, ?Closure $constraint = null): static
    {
        return $this->addHasWhere($relation, $constraint, '<', 1, 'or');
    }

    /**
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function whereRelation(
        string $relation,
        string $column,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 3);

        $constraint = fn (self $query): mixed => $query->where($column, $operator, $value);

        return $this->addHasWhere($relation, $constraint, '>=', 1, $boolean);
    }

    /**
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function orWhereRelation(
        string $relation,
        string $column,
        mixed $operator = null,
        mixed $value = null,
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 3);

        return $this->whereRelation($relation, $column, $operator, $value, 'or');
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     */
    public function whereBelongsTo(
        Collection|Model $related,
        ?string $relationshipName = null,
        string $boolean = 'and',
    ): static {
        $keys = self::relatedKeys($related, 'whereBelongsTo');
        $relatedModel = $related instanceof Model ? $related : $related->firstOrFail();
        $relationshipName ??= Str::camel(class_basename($relatedModel));
        $relation = self::relationFor($this->model(), $relationshipName, BelongsToPaper::class);

        return $this->whereIn($relation->foreignKey, $keys, $boolean);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     */
    public function orWhereBelongsTo(Collection|Model $related, ?string $relationshipName = null): static
    {
        return $this->whereBelongsTo($related, $relationshipName, 'or');
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     */
    public function whereAttachedTo(
        Collection|Model $related,
        ?string $relationshipName = null,
        string $boolean = 'and',
    ): static {
        $keys = self::relatedKeys($related, 'whereAttachedTo');
        $relatedModel = $related instanceof Model ? $related : $related->firstOrFail();
        $relationshipName ??= Str::plural(Str::camel(class_basename($relatedModel)));
        $relation = self::relationFor($this->model(), $relationshipName, BelongsToManyPaper::class);
        $column = $relation->foreignKey;

        return $this->where(function (self $query) use ($column, $keys): void {
            $query->whereNotNull($column)->whereContainsAny($column, $keys);
        }, boolean: $boolean);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     */
    public function orWhereAttachedTo(Collection|Model $related, ?string $relationshipName = null): static
    {
        return $this->whereAttachedTo($related, $relationshipName, 'or');
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     * @return non-empty-list<int|string>
     */
    private static function relatedKeys(Collection|Model $related, string $method): array
    {
        $models = $related instanceof Model ? [$related] : $related->all();

        foreach ($models as $model) {
            if ($model instanceof PaperModel) {
                $model->guardPaperSource();
            }
        }

        $keys = array_map(fn (Model $model): mixed => $model->getKey(), $models);
        $slugs = array_filter($keys, fn (mixed $key): bool => is_string($key) || is_int($key));

        if ($slugs === [] || $slugs !== $keys) {
            throw new InvalidArgumentException(sprintf('%s needs one or more models, each with a slug.', $method));
        }

        return array_values($slugs);
    }

    private function addHasWhere(
        string $relation,
        ?Closure $constraint,
        string $operator,
        int $count,
        string $boolean,
    ): static {
        $this->guardOperator($operator);

        $model = $this->model();

        foreach (explode('.', $relation) as $name) {
            $relatedClass = self::relationFor($model, $name)->relatedClass;
            $model = new $relatedClass;
        }

        if (str_contains($relation, '.')) {
            [$outer, $inner] = explode('.', $relation, 2);
            $doesntHave = $operator === '<' && $count === 1;

            $nested = $doesntHave
                ? fn (self $query): self => $query->has($inner, '>=', 1, 'and', $constraint)
                : fn (self $query): self => $query->has($inner, $operator, $count, 'and', $constraint);

            return $this->addHasWhere($outer, $nested, $doesntHave ? '<' : '>=', 1, $boolean);
        }

        $this->wheres[] = [
            'type' => 'has',
            'relation' => $relation,
            'constraint' => $constraint,
            'operator' => $operator,
            'count' => $count,
            'boolean' => $boolean,
        ];

        return $this;
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     */
    public function whereIn(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $values = array_map($this->whereValue(...), $values);

        $where = [
            'type' => $not ? 'notIn' : 'in',
            'column' => $column,
            'values' => $values,
            'boolean' => $boolean,
        ];

        $strings = array_filter($values, is_string(...));

        if (count($strings) === count($values)) {
            $where['lookup'] = array_flip($strings);
        }

        $this->wheres[] = $where;

        return $this;
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     */
    public function orWhereIn(string $column, array $values): static
    {
        return $this->whereIn($column, $values, 'or');
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     */
    public function whereNotIn(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     */
    public function orWhereNotIn(string $column, array $values): static
    {
        return $this->whereNotIn($column, $values, 'or');
    }

    public function whereContains(string $column, bool|float|int|string $value, string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'type' => 'contains',
            'column' => $column,
            'value' => $value,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function orWhereContains(string $column, bool|float|int|string $value): static
    {
        return $this->whereContains($column, $value, 'or');
    }

    /**
     * @internal
     *
     * @param  list<int|string>  $values
     */
    public function whereContainsAny(string $column, array $values): static
    {
        $this->wheres[] = [
            'type' => 'containsAny',
            'column' => $column,
            'lookup' => array_flip($values),
            'boolean' => 'and',
        ];

        return $this;
    }

    public function whereLike(
        string $column,
        string $value,
        bool $caseSensitive = false,
        string $boolean = 'and',
        bool $not = false,
    ): static {
        $this->wheres[] = [
            'type' => $not ? 'notLike' : 'like',
            'column' => $column,
            'value' => $value,
            'caseSensitive' => $caseSensitive,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function orWhereLike(string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereLike($column, $value, $caseSensitive, 'or');
    }

    public function whereNotLike(
        string $column,
        string $value,
        bool $caseSensitive = false,
        string $boolean = 'and',
    ): static {
        return $this->whereLike($column, $value, $caseSensitive, $boolean, true);
    }

    public function orWhereNotLike(string $column, string $value, bool $caseSensitive = false): static
    {
        return $this->whereNotLike($column, $value, $caseSensitive, 'or');
    }

    public function whereRegexp(string $column, string $pattern, string $boolean = 'and'): static
    {
        return $this->addRegexpWhere('regexp', $column, $pattern, $boolean);
    }

    public function orWhereRegexp(string $column, string $pattern): static
    {
        return $this->addRegexpWhere('regexp', $column, $pattern, 'or');
    }

    public function whereNotRegexp(string $column, string $pattern, string $boolean = 'and'): static
    {
        return $this->addRegexpWhere('notRegexp', $column, $pattern, $boolean);
    }

    public function orWhereNotRegexp(string $column, string $pattern): static
    {
        return $this->addRegexpWhere('notRegexp', $column, $pattern, 'or');
    }

    private function addRegexpWhere(string $type, string $column, string $pattern, string $boolean): static
    {
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException(sprintf('Invalid regular expression: %s.', $pattern));
        }

        $this->wheres[] = [
            'type' => $type,
            'column' => $column,
            'value' => $pattern,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function whereColumn(
        string $first,
        string $operator,
        ?string $second = null,
        string $boolean = 'and',
    ): static {
        if ($second === null) {
            $second = $operator;
            $operator = '=';
        }

        $operator = strtolower($operator);

        $this->guardOperator($operator);

        if ($this->columnSafe($first) !== $this->columnSafe($second)) {
            throw new InvalidArgumentException(sprintf(
                "whereColumn('%s', '%s'): columns must have the same cast status; one is transformed on hydration and the other is not.",
                $first,
                $second,
            ));
        }

        $this->wheres[] = [
            'type' => 'column',
            'column' => $first,
            'second' => $second,
            'operator' => $operator,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function orWhereColumn(string $first, string $operator, ?string $second = null): static
    {
        return $this->whereColumn($first, $operator, $second, 'or');
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function whereAny(
        array $columns,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->where(function (self $query) use ($columns, $operator, $value): void {
            foreach ($columns as $column) {
                $query->orWhere($column, $operator, $value);
            }
        }, boolean: $boolean);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function orWhereAny(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->whereAny($columns, $operator, $value, 'or');
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function whereAll(
        array $columns,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->where(function (self $query) use ($columns, $operator, $value): void {
            foreach ($columns as $column) {
                $query->where($column, $operator, $value);
            }
        }, boolean: $boolean);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function orWhereAll(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->whereAll($columns, $operator, $value, 'or');
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function whereNone(
        array $columns,
        mixed $operator = null,
        mixed $value = null,
        string $boolean = 'and',
    ): static {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        $any = fn (self $query): self => $query->whereAny($columns, $operator, $value);

        return $this->whereNot($any, boolean: $boolean);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public function orWhereNone(array $columns, mixed $operator = null, mixed $value = null): static
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->whereNone($columns, $operator, $value, 'or');
    }

    public function whereNull(string $column, string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'type' => 'null',
            'column' => $column,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function orWhereNull(string $column): static
    {
        return $this->whereNull($column, 'or');
    }

    public function whereNotNull(string $column, string $boolean = 'and'): static
    {
        $this->wheres[] = [
            'type' => 'notNull',
            'column' => $column,
            'boolean' => $boolean,
        ];

        return $this;
    }

    public function orWhereNotNull(string $column): static
    {
        return $this->whereNotNull($column, 'or');
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function guardBounds(array $values): void
    {
        if (count($values) !== 2) {
            throw new InvalidArgumentException(
                sprintf('A between range must have exactly two values, %d given.', count($values))
            );
        }
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     */
    public function whereBetween(string $column, array $values, string $boolean = 'and', bool $not = false): static
    {
        $this->guardBounds($values);

        $this->wheres[] = [
            'type' => $not ? 'notBetween' : 'between',
            'column' => $column,
            'values' => array_map($this->whereValue(...), $values),
            'boolean' => $boolean,
        ];

        return $this;
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     */
    public function orWhereBetween(string $column, array $values): static
    {
        return $this->whereBetween($column, $values, 'or');
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     */
    public function whereNotBetween(string $column, array $values, string $boolean = 'and'): static
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     */
    public function orWhereNotBetween(string $column, array $values): static
    {
        return $this->whereNotBetween($column, $values, 'or');
    }

    public function orderBy(string $column, string $direction = 'asc'): static
    {
        $direction = strtolower($direction);

        if ($direction !== 'asc' && $direction !== 'desc') {
            throw new InvalidArgumentException('Order direction must be "asc" or "desc".');
        }

        $this->orders[] = [
            'column' => $column,
            'direction' => $direction,
        ];

        return $this;
    }

    public function orderByDesc(string $column): static
    {
        return $this->orderBy($column, 'desc');
    }

    public function reorder(?string $column = null, string $direction = 'asc'): static
    {
        $this->orders = [];
        $this->randomOrder = false;

        return $column === null ? $this : $this->orderBy($column, $direction);
    }

    public function reorderDesc(string $column): static
    {
        return $this->reorder($column, 'desc');
    }

    public function latest(?string $column = null): static
    {
        return $this->orderBy($column ?? $this->createdAtColumn(), 'desc');
    }

    public function oldest(?string $column = null): static
    {
        return $this->orderBy($column ?? $this->createdAtColumn());
    }

    private function createdAtColumn(): string
    {
        return $this->model()->getCreatedAtColumn() ?? 'created_at';
    }

    public function inRandomOrder(): static
    {
        $this->randomOrder = true;

        return $this;
    }

    public function limit(int $value): static
    {
        if ($value < 0) {
            throw new InvalidArgumentException('A limit cannot be negative.');
        }

        $this->limitValue = $value;

        return $this;
    }

    public function take(int $value): static
    {
        return $this->limit($value);
    }

    public function offset(int $value): static
    {
        if ($value < 0) {
            throw new InvalidArgumentException('An offset cannot be negative.');
        }

        $this->offsetValue = $value;

        return $this;
    }

    public function skip(int $value): static
    {
        return $this->offset($value);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function with(array|string $relations, Closure|string ...$more): static
    {
        if (is_string($relations)) {
            $relations = ($more[0] ?? null) instanceof Closure
                ? [$relations => $more[0]]
                : [$relations, ...$more];
        }

        foreach ($this->constrainedRelations($relations, 'eager load') as $name => $constraint) {
            $this->with[$name] = $constraint;
        }

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function withCount(array|string $relations, string ...$more): static
    {
        $relations = is_string($relations) ? [$relations, ...$more] : $relations;

        return $this->addAggregates($relations, 'count');
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function withExists(array|string $relations): static
    {
        $relations = is_string($relations) ? [$relations] : $relations;

        return $this->addAggregates($relations, 'exists');
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relation
     */
    public function withSum(array|string $relation, string $column): static
    {
        return $this->addAggregates((array) $relation, 'sum', $column);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relation
     */
    public function withMax(array|string $relation, string $column): static
    {
        return $this->addAggregates((array) $relation, 'max', $column);
    }

    /**
     * @param  array<int|string, string|Closure>  $relations
     * @param  'count'|'exists'|'max'|'sum'  $function
     */
    private function addAggregates(array $relations, string $function, ?string $column = null): static
    {
        $suffix = preg_replace('/[^[:alnum:]_]/u', '', strtolower($column ?? ''));

        foreach ($this->constrainedRelations($relations, "$function aggregate") as $name => $constraint) {
            $segments = explode(' ', $name);
            $relation = $name;
            $alias = Str::snake("$name $function $suffix");

            if (count($segments) === 3 && strtolower($segments[1]) === 'as') {
                [$relation, , $alias] = $segments;
            }

            self::relationFor($this->model(), $relation);

            $this->aggregates[$alias] = [
                'relation' => $relation,
                'constraint' => $constraint,
                'function' => $function,
                'column' => $column,
            ];
        }

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>  $relations
     * @return array<string, ?Closure>
     */
    private function constrainedRelations(array $relations, string $purpose): array
    {
        $constrained = [];

        foreach ($relations as $name => $constraint) {
            if (is_int($name)) {
                [$name, $constraint] = [$constraint, null];
            }

            if (! is_string($name)) {
                throw new InvalidArgumentException(
                    sprintf('Each %s must be a relation name, on its own or keyed to a closure.', $purpose)
                );
            }

            if ($constraint !== null && ! $constraint instanceof Closure) {
                throw new InvalidArgumentException(sprintf('The %s constraint for %s must be a closure.', $purpose, $name));
            }

            $constrained[$name] = $constraint;
        }

        return $constrained;
    }

    /**
     * @return ?TModel
     */
    public function first(): ?Model
    {
        if ($this->allOrders() === []) {
            return $this->lazy(1)->first();
        }

        return $this->limit(1)->get()->first();
    }

    /**
     * @param  (Closure(static): mixed)|string|array<array-key, mixed>  $column
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return ?TModel
     */
    public function firstWhere(array|Closure|string $column, mixed $operator = null, mixed $value = null): ?Model
    {
        [$operator, $value] = $this->resolveOperator($operator, $value, func_num_args() === 2);

        return $this->where($column, $operator, $value)->first();
    }

    public function value(string $column): mixed
    {
        $model = $this->first();

        return $model === null ? null : $this->attribute($model, $column);
    }

    /**
     * @return TModel
     */
    public function firstOrFail(): Model
    {
        $model = $this->first();

        if ($model === null) {
            throw new ModelNotFoundException()->setModel($this->modelClass);
        }

        return $model;
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TModel|TValue
     */
    public function firstOr(Closure $callback): mixed
    {
        return $this->first() ?? $callback();
    }

    /**
     * @return TModel
     */
    public function sole(): Model
    {
        /**
         * @var list<TModel> $items
         */
        $items = $this->lazy(2)->take(2)->all();

        if ($items === []) {
            throw new ModelNotFoundException()->setModel($this->modelClass);
        }

        if (isset($items[1])) {
            throw new MultipleRecordsFoundException(2);
        }

        return $items[0];
    }

    public function count(): int
    {
        if ($this->allWheres() === []) {
            return count($this->scanSlugs());
        }

        if ($this->pushDown()) {
            return $this->records()->filter(fn (array $record): bool => $this->recordMatches($record))->count();
        }

        return iterator_count($this->matchingModels());
    }

    public function exists(): bool
    {
        if ($this->allWheres() === []) {
            return $this->limitValue !== 0 && count($this->scanSlugs()) > $this->offsetValue;
        }

        if (! $this->pushDown()) {
            return $this->yieldUnordered()->valid();
        }

        if ($this->limitValue === 0) {
            return false;
        }

        $matched = 0;

        foreach ($this->records() as $record) {
            if ($this->recordMatches($record) && ++$matched > $this->offsetValue) {
                return true;
            }
        }

        return false;
    }

    public function doesntExist(): bool
    {
        return ! $this->exists();
    }

    public function min(string $column): mixed
    {
        return self::firstInOrder($this->columnValues($column), 'asc');
    }

    public function max(string $column): mixed
    {
        return self::firstInOrder($this->columnValues($column), 'desc');
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function firstInOrder(array $values, string $direction): mixed
    {
        $present = collect($values)->whereNotNull();

        if (! self::hasText($values)) {
            return $direction === 'desc' ? $present->max() : $present->min();
        }

        $sign = $direction === 'desc' ? -1 : 1;

        return $present->reduce(
            fn (mixed $first, mixed $value): mixed => $first === null || self::compareText($value, $first) * $sign < 0
                ? $value
                : $first,
        );
    }

    public function sum(string $column): float|int
    {
        $total = 0;

        foreach ($this->columnValues($column) as $value) {
            if (is_numeric($value)) {
                $total += $value;
            }
        }

        return $total;
    }

    public function avg(string $column): null|float|int
    {
        $numeric = array_filter($this->columnValues($column), is_numeric(...));

        return collect($numeric)->avg();
    }

    public function average(string $column): null|float|int
    {
        return $this->avg($column);
    }

    /**
     * @return Collection<array-key, int>
     */
    public function countBy(string $column): Collection
    {
        return collect($this->columnValues($column))
            ->flatten(1)
            ->reject(fn (mixed $value): bool => ! is_scalar($value))
            ->countBy();
    }

    /**
     * @internal
     *
     * @return array{checked: int, failures: list<array{path: ?string, error: string}>}
     */
    public function validateFiles(bool $relations = false): array
    {
        $source = $this->source;

        $listing = $this->readManifest(
            fn (): array => $source->adapter->listing($source->path, $source->driver->extensions(), $source->nested)
        );

        $files = $this->manifest->index($source, $listing);
        $failures = $this->ignoredFiles($listing, $files);
        $reader = BestEffortWriter::of($source->adapter);
        $rules = self::attributeFor($this->modelClass, Rules::class)->rules ?? [];
        $validation = app(ValidationFactory::class);
        $storage = $source->adapter->cacheKey($source->path);
        $references = [];

        if ($relations) {
            foreach ($this->model()->paperRelations() as $relation) {
                if (! $relation instanceof BelongsToPaper && ! $relation instanceof BelongsToManyPaper) {
                    continue;
                }

                try {
                    $related = self::forModel($relation->relatedClass)->withoutGlobalScopes();
                    $slugs = $related->pluck('slug');
                } catch (PaperException $e) {
                    $error = sprintf('Cannot check %s: %s', $relation->foreignKey, $e->getMessage());
                    $failures[] = ['path' => null, 'error' => $error];

                    continue;
                }

                $references[] = ['relation' => $relation, 'existing' => $slugs->flip()];
            }
        }

        foreach ($files as $slug => $info) {
            $slug = (string) $slug;

            try {
                $read = $reader->readVersioned($info['path']);

                if ($read === null) {
                    throw FileParseException::unreadable($info['path']);
                }

                $data = $source->driver->parse($read['contents']);

                foreach ($rules as $field => $fieldRules) {
                    foreach (Arr::wrap($fieldRules) as $rule) {
                        if (! $rule instanceof PaperUniqueRule) {
                            continue;
                        }

                        $target = self::sourceFor($rule->model);

                        if ($target->adapter->cacheKey($target->path) === $storage) {
                            $rule->ignore($slug);
                        }
                    }

                    try {
                        $validator = $validation->make(['slug' => $slug] + $data, [$field => $fieldRules]);

                        foreach ($validator->errors()->all() as $error) {
                            $failures[] = ['path' => $info['path'], 'error' => $error];
                        }
                    } catch (PaperException $e) {
                        $error = sprintf('Cannot check %s: %s', $field, $e->getMessage());
                        $failures[] = ['path' => null, 'error' => $error];
                        unset($rules[$field]);
                    }
                }

                $model = $this->hydrate([
                    'slug' => $slug,
                    'mtime' => $info['mtime'],
                    'ext' => $info['ext'],
                    'data' => $data,
                    'version' => $read['version'],
                ]);
                $model->toArray();

                foreach ($references as ['relation' => $relation, 'existing' => $existing]) {
                    foreach ($relation->referencedKeys($model) as $key) {
                        if (! $existing->has($key)) {
                            $error = sprintf(
                                '%s references missing %s "%s"',
                                $relation->foreignKey,
                                class_basename($relation->relatedClass),
                                $key,
                            );

                            $failures[] = ['path' => $info['path'], 'error' => $error];
                        }
                    }
                }
            } catch (Throwable $e) {
                $failures[] = ['path' => $info['path'], 'error' => $e->getMessage()];
            }
        }

        return ['checked' => count($files), 'failures' => $failures];
    }

    /**
     * @param  array<string, int>  $listing
     * @param  array<string, ManifestFile>  $files
     * @return list<array{path: string, error: string}>
     */
    private function ignoredFiles(array $listing, array $files): array
    {
        $read = [];

        foreach ($files as $info) {
            $read[$this->stem($info['path'])] = $info['path'];
        }

        $ignored = [];

        foreach (array_keys($listing) as $path) {
            $claimed = $read[$this->stem($path)] ?? null;

            if ($claimed === $path) {
                continue;
            }

            $ignored[] = [
                'path' => $path,
                'error' => sprintf('Never read, %s claims the same slug.', $claimed ?? $path),
            ];
        }

        return $ignored;
    }

    private function stem(string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return substr($path, 0, -(strlen($extension) + 1));
    }

    public function delete(): int
    {
        return $this->writeEach(fn (Model&PaperModel $model): bool => $model->delete() === true);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        return $this->writeEach(fn (Model&PaperModel $model): bool => $model->forceFill($values)->save());
    }

    /**
     * @return Collection<int, mixed>
     */
    public function pluck(string $column, ?string $key = null): Collection
    {
        $records = $key === null && $this->columnSafe($column) ? $this->parseFreeRecords() : null;

        if ($records !== null) {
            return $this->applyLimits($records)->map(fn (array $record): mixed => $this->recordValue($record, $column));
        }

        $value = fn (Model $model): mixed => $this->attribute($model, $column);
        $keyBy = $key === null ? null : fn (Model $model): mixed => $this->attribute($model, $key);

        return $this->getModels()->pluck($value, $keyBy);
    }

    /**
     * @return list<Where>
     */
    private function allWheres(): array
    {
        if ($this->scopeWheres === []) {
            return $this->wheres;
        }

        return array_merge($this->wheres, ...array_values($this->scopeWheres));
    }

    /**
     * @return array<int, array{column: string, direction: string}>
     */
    private function allOrders(): array
    {
        if ($this->scopeOrders === []) {
            return $this->orders;
        }

        return array_merge($this->orders, ...array_values($this->scopeOrders));
    }

    private function guardPage(int $perPage, int $page): void
    {
        if ($perPage < 1) {
            throw new InvalidArgumentException('The page size should be at least 1.');
        }

        if ($page < 1) {
            throw new InvalidArgumentException('The page number should be at least 1.');
        }
    }

    /**
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(int $perPage = 15, ?int $page = null): LengthAwarePaginator
    {
        $page ??= Paginator::resolveCurrentPage();

        $this->guardPage($perPage, $page);

        return $this->withoutLimitAndOffset(function () use ($perPage, $page): LengthAwarePaginator {
            $records = $this->parseFreeRecords();

            if ($records !== null) {
                $total = $records->count();
                $items = $records->slice(($page - 1) * $perPage)
                    ->take($perPage)
                    ->map(fn (array $record) => $this->hydrate($record))
                    ->values();
            } else {
                $all = $this->getModels();
                $total = $all->count();
                $items = $all->slice(($page - 1) * $perPage)->take($perPage)->values();
            }

            $this->loadResults($items->all());

            return new LengthAwarePaginator($items, $total, $perPage, $page, [
                'path' => Paginator::resolveCurrentPath(),
            ]);
        });
    }

    /**
     * @return Paginator<int, TModel>
     */
    public function simplePaginate(int $perPage = 15, ?int $page = null): Paginator
    {
        $page ??= Paginator::resolveCurrentPage();

        $this->guardPage($perPage, $page);

        return $this->withoutLimitAndOffset(function () use ($perPage, $page): Paginator {
            $offset = ($page - 1) * $perPage;
            $records = $this->parseFreeRecords();

            $items = $records !== null
                ? $records->slice($offset)
                    ->take($perPage + 1)
                    ->map(fn (array $record) => $this->hydrate($record))
                    ->values()
                : new LazyCollection($this->yieldModels(...))->skip($offset)
                    ->take($perPage + 1)
                    ->collect();

            $this->loadResults($items->all());

            return new Paginator($items, $perPage, $page, [
                'path' => Paginator::resolveCurrentPath(),
            ]);
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function withoutLimitAndOffset(Closure $callback): mixed
    {
        $originalLimit = $this->limitValue;
        $originalOffset = $this->offsetValue;

        try {
            $this->limitValue = null;
            $this->offsetValue = 0;

            return $callback();
        } finally {
            $this->limitValue = $originalLimit;
            $this->offsetValue = $originalOffset;
        }
    }

    /**
     * @return Collection<int, TModel>
     */
    public function get(): Collection
    {
        $models = $this->getModels();

        $this->loadResults($models->all());

        return $models;
    }

    /**
     * @return Collection<int, TModel>
     */
    private function getModels(): Collection
    {
        $records = $this->parseFreeRecords();

        $results = $records === null
            ? $this->applyOrdersAndLimits(new Collection($this->matchingModels()))
            : $this->applyLimits($records)->map($this->hydrate(...));

        return $this->model()->newCollection($results->all());
    }

    /**
     * @return Generator<int, TModel>
     */
    private function matchingModels(): Generator
    {
        $pushDown = $this->pushDown();

        foreach ($this->records() as $record) {
            if ($pushDown) {
                if ($this->recordMatches($record)) {
                    yield $this->hydrate($record);
                }

                continue;
            }

            $model = $this->hydrate($record);

            if ($this->matchesWheres($model)) {
                yield $model;
            }
        }
    }

    private function pushDown(): bool
    {
        $wheres = $this->allWheres();

        return $wheres !== []
            && ! $this->hasRelationWhere($wheres)
            && array_all($this->whereColumns($wheres), $this->columnSafe(...));
    }

    /**
     * @param  list<Where>  $wheres
     */
    private function hasRelationWhere(array $wheres): bool
    {
        foreach ($wheres as $where) {
            if ($where['type'] === 'has' || $this->hasRelationWhere($where['wheres'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    private function columnSafe(string $column): bool
    {
        $model = $this->model();
        $root = explode('.', $column, 2)[0];

        return $this->storedAsIs($root)
            && ! $this->hasCastOrMutator($model, $column)
            && ! $this->hasCastOrMutator($model, $root);
    }

    private function storedAsIs(string $column): bool
    {
        return $column !== $this->updatedAtColumn()
            && $column !== $this->source->driver->bodyColumn()
            && ! array_key_exists($column, $this->aggregates)
            && ! method_exists($this->model(), $column);
    }

    private function hasCastOrMutator(Model $model, string $column): bool
    {
        return $model->hasCast($column)
            || in_array($column, $model->getDates(), true)
            || $model->hasGetMutator($column)
            || $model->hasAttributeGetMutator($column);
    }

    /**
     * @param  list<Where>  $wheres
     * @return list<string>
     */
    private function whereColumns(array $wheres): array
    {
        $model = $this->model();
        $columns = [];

        foreach ($wheres as $where) {
            if ($where['type'] === 'group') {
                $columns = [...$columns, ...$this->whereColumns($where['wheres'] ?? [])];
            } elseif (isset($where['column'])) {
                $column = $where['column'];
                $nullCheck = in_array($where['type'], ['null', 'notNull'], true);
                $cast = $model->getCasts()[$column] ?? null;
                $castType = is_string($cast) ? explode(':', $cast, 2)[0] : null;

                $keepsNull = in_array($castType, self::NULL_KEEPING_CASTS, true)
                    && ! $model->hasGetMutator($column)
                    && ! $model->hasAttributeGetMutator($column)
                    && $this->storedAsIs($column);

                if ($nullCheck && $keepsNull) {
                    continue;
                }

                $columns[] = $column;

                if (isset($where['second'])) {
                    $columns[] = $where['second'];
                }
            }
        }

        return $columns;
    }

    /**
     * @return list<mixed>
     */
    private function columnValues(string $column): array
    {
        return array_column($this->columnRows([$column]), 0);
    }

    /**
     * @internal
     *
     * @param  list<string>  $columns
     * @return list<list<mixed>>
     */
    public function columnRows(array $columns): array
    {
        $rows = [];

        if (array_all($columns, $this->columnSafe(...)) && ($this->allWheres() === [] || $this->pushDown())) {
            foreach ($this->records() as $record) {
                if ($this->recordMatches($record)) {
                    $rows[] = array_map(fn (string $column): mixed => $this->recordValue($record, $column), $columns);
                }
            }

            return $rows;
        }

        foreach ($this->matchingModels() as $model) {
            $row = [];

            foreach ($columns as $column) {
                $row[] = $this->storedValue($model, $column);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return LazyCollection<int, TModel>
     */
    public function lazy(int $chunkSize = 1000): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('The chunk size should be at least 1.');
        }

        return new LazyCollection(function () use ($chunkSize): Generator {
            if ($this->with === []) {
                $preventsLazyLoading = Model::preventsLazyLoading();
                $first = null;

                foreach ($this->yieldModels() as $model) {
                    if ($first === null) {
                        $first = $model;
                    } elseif ($preventsLazyLoading) {
                        $first->preventsLazyLoading = true;
                        $model->preventsLazyLoading = true;
                    }

                    $this->fireRetrieved($model);

                    yield $model;
                }

                return;
            }

            foreach ($this->chunkModels($chunkSize) as $models) {
                $this->loadResults($models);

                foreach ($models as $model) {
                    yield $model;
                }
            }
        });
    }

    /**
     * @return Generator<int, list<TModel>>
     */
    private function chunkModels(int $size): Generator
    {
        $buffer = [];

        foreach ($this->yieldModels() as $model) {
            $buffer[] = $model;

            if (count($buffer) === $size) {
                yield $buffer;

                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield $buffer;
        }
    }

    /**
     * @param  callable(Collection<int, TModel>, int): mixed  $callback
     */
    public function chunk(int $count, callable $callback): bool
    {
        $page = 1;

        foreach ($this->lazy($count)->chunk($count) as $chunk) {
            $models = $this->model()->newCollection($chunk->all());

            if ($callback($models, $page) === false) {
                return false;
            }

            $page++;
        }

        return true;
    }

    /**
     * @param  callable(TModel, array-key): mixed  $callback
     */
    public function each(callable $callback, int $count = 1000): bool
    {
        return $this->chunk($count, function (Collection $models) use ($callback): bool {
            foreach ($models as $key => $model) {
                if ($callback($model, $key) === false) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * @param  (callable(static, mixed): mixed)|null  $callback
     * @param  (callable(static, mixed): mixed)|null  $default
     */
    public function when(mixed $value, ?callable $callback = null, ?callable $default = null): static
    {
        $active = $value ? $callback : $default;

        if ($active !== null) {
            $active($this, $value);
        }

        return $this;
    }

    /**
     * @param  (callable(static, mixed): mixed)|null  $callback
     * @param  (callable(static, mixed): mixed)|null  $default
     */
    public function unless(mixed $value, ?callable $callback = null, ?callable $default = null): static
    {
        $active = $value ? $default : $callback;

        if ($active !== null) {
            $active($this, $value);
        }

        return $this;
    }

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): static
    {
        $scope = $this->resolveScope($method);

        if ($scope === null) {
            throw new BadMethodCallException(
                sprintf('Method %s::%s does not exist.', self::class, $method)
            );
        }

        $before = count($this->wheres);

        $scope->invoke($this->model(), $this, ...$parameters);

        $existing = array_slice($this->wheres, 0, $before);
        $added = array_slice($this->wheres, $before);

        if ($added === []) {
            return $this;
        }

        $this->wheres = [];

        foreach ([$existing, $added] as $slice) {
            $hasOr = array_any($slice, fn (array $where): bool => $where['boolean'] === 'or');

            if ($hasOr) {
                $this->wheres[] = ['type' => 'group', 'wheres' => $slice, 'boolean' => $slice[0]['boolean']];
            } else {
                array_push($this->wheres, ...$slice);
            }
        }

        return $this;
    }

    private function resolveScope(string $method): ?ReflectionMethod
    {
        $prefixed = 'scope'.ucfirst($method);

        if (method_exists($this->modelClass, $prefixed)) {
            return new ReflectionMethod($this->modelClass, $prefixed);
        }

        if (! method_exists($this->modelClass, $method)) {
            return null;
        }

        $reflection = new ReflectionMethod($this->modelClass, $method);

        if ($reflection->getAttributes(ScopeAttribute::class) === []) {
            return null;
        }

        return $reflection;
    }

    /**
     * @return Generator<int, TModel, mixed, void>
     */
    private function yieldModels(): Generator
    {
        if ($this->allOrders() !== [] || $this->ordersRandomly()) {
            yield from $this->getModels();

            return;
        }

        yield from $this->yieldUnordered();
    }

    /**
     * @param  Collection<int, TModel>  $models
     * @return Collection<int, TModel>
     */
    private function applyOrdersAndLimits(Collection $models): Collection
    {
        foreach (array_reverse($this->allOrders()) as $order) {
            $models = self::sortByValue(
                $models,
                fn (Model $model): mixed => $this->storedValue($model, $order['column']),
                $order['direction'],
            );
        }

        if ($this->ordersRandomly()) {
            $models = $models->shuffle();
        }

        return $this->applyLimits($models);
    }

    /**
     * @internal
     *
     * @template TItem
     *
     * @param  Collection<int, TItem>  $items
     * @param  Closure(TItem): mixed  $value
     * @return Collection<int, TItem>
     */
    public static function sortByValue(Collection $items, Closure $value, string $direction): Collection
    {
        $values = $items->map($value)->all();

        if (! self::hasText($values)) {
            return $items->sortBy(
                fn (mixed $item, int $key): array => [$values[$key] !== null, $values[$key]],
                SORT_REGULAR,
                $direction === 'desc',
            );
        }

        $descending = fn (mixed $left, mixed $right): int => self::compareText($right, $left);

        uasort($values, $direction === 'desc' ? $descending : self::compareText(...));

        return collect(array_keys($values))->map(fn (int $key): mixed => $items[$key]);
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private static function hasText(array $values): bool
    {
        return array_any($values, fn (mixed $value): bool => is_string($value) && ! is_numeric($value));
    }

    private static function compareText(mixed $left, mixed $right): int
    {
        $isText = is_string($left) && is_string($right) && ! is_numeric($left) && ! is_numeric($right);

        if ($isText) {
            return strnatcasecmp($left, $right) ?: strcmp($left, $right);
        }

        return [self::textRank($left), $left] <=> [self::textRank($right), $right];
    }

    private static function textRank(mixed $value): int
    {
        return match (true) {
            $value === null => 0,
            $value === '' => 1,
            is_bool($value) => 2,
            is_numeric($value) => 3,
            is_string($value) => 4,
            default => 5,
        };
    }

    /**
     * @template TItem
     *
     * @param  Collection<int, TItem>  $items
     * @return Collection<int, TItem>
     */
    private function applyLimits(Collection $items): Collection
    {
        if ($this->offsetValue > 0) {
            $items = $items->slice($this->offsetValue);
        }

        if ($this->limitValue !== null) {
            $items = $items->take($this->limitValue);
        }

        return $items->values();
    }

    private function updatedAtColumn(): ?string
    {
        if (! $this->updatedAtResolved) {
            $model = $this->model();
            $this->updatedAtColumn = $model->usesTimestamps() ? $model->getUpdatedAtColumn() : null;
            $this->updatedAtResolved = true;
        }

        return $this->updatedAtColumn;
    }

    private function ordersRandomly(): bool
    {
        return $this->randomOrder || $this->scopeRandomOrders !== [];
    }

    /**
     * @return ?Collection<int, ManifestEntry>
     */
    private function parseFreeRecords(): ?Collection
    {
        $filtered = $this->allWheres() !== [];

        if ($this->ordersRandomly() || ($filtered && ! $this->pushDown())) {
            return null;
        }

        $updatedAt = $this->updatedAtColumn();
        $orders = $this->allOrders();

        $ordered = array_all(
            $orders,
            fn (array $order): bool => in_array($order['column'], ['slug', $updatedAt], true)
                || $this->columnSafe($order['column']),
        );

        if (! $ordered) {
            return null;
        }

        $records = $this->records();

        if ($filtered) {
            $records = $records->filter($this->recordMatches(...));
        }

        if ($orders === []) {
            return $records->values();
        }

        if ($updatedAt !== null && array_any($orders, fn (array $order): bool => $order['column'] === $updatedAt)) {
            if ($records->contains(fn (array $record): bool => array_key_exists($updatedAt, $record['data']))) {
                return null;
            }
        }

        foreach (array_reverse($orders) as $order) {
            $records = self::sortByValue(
                $records,
                fn (array $record): mixed => $order['column'] === $updatedAt
                    ? $record['mtime']
                    : $this->recordValue($record, $order['column']),
                $order['direction'],
            );
        }

        return $records->values();
    }

    /**
     * @return Generator<int, TModel>
     */
    private function yieldUnordered(): Generator
    {
        $yielded = 0;
        $skipped = 0;

        foreach ($this->matchingModels() as $model) {
            if ($skipped < $this->offsetValue) {
                $skipped++;

                continue;
            }

            if ($this->limitValue !== null && $yielded >= $this->limitValue) {
                return;
            }

            yield $model;
            $yielded++;
        }
    }

    /**
     * @return Collection<int, ManifestEntry>
     */
    private function records(): Collection
    {
        $pinned = $this->pinnedSlugs();

        $read = $pinned === null
            ? fn (): array => $this->manifest->records($this->source)
            : fn (): array => $this->manifest->recordsFor($this->source, $pinned);

        $entries = $this->readManifest($read);

        if ($pinned !== null) {
            ksort($entries, SORT_STRING);
        }

        return collect(array_values($entries));
    }

    /**
     * @return ?list<string>
     */
    private function pinnedSlugs(): ?array
    {
        if (! $this->columnSafe('slug')) {
            return null;
        }

        $pinned = null;

        foreach ([$this->wheres, ...array_values($this->scopeWheres)] as $wheres) {
            $alternatives = array_slice($wheres, 1);

            if (array_any($alternatives, fn (array $where): bool => $where['boolean'] === 'or')) {
                continue;
            }

            foreach ($wheres as $where) {
                if (($where['column'] ?? null) !== 'slug') {
                    continue;
                }

                $value = $where['value'] ?? null;
                $values = $where['values'] ?? [];
                $strings = array_filter($values, is_string(...));
                $equals = in_array($where['operator'] ?? null, ['=', '==='], true);

                $slugs = match (true) {
                    $where['type'] === 'basic' && $equals && is_string($value) => [$value],
                    $where['type'] === 'in' && count($strings) === count($values) => array_values($strings),
                    default => null,
                };

                if ($slugs !== null) {
                    $pinned = $pinned === null ? $slugs : array_intersect($pinned, $slugs);
                }
            }
        }

        if ($pinned === null) {
            return null;
        }

        $valid = array_filter(array_unique($pinned), self::validSlug(...));

        return array_values($valid);
    }

    /**
     * @return list<string>
     */
    private function scanSlugs(): array
    {
        return $this->readManifest(fn (): array => $this->manifest->slugs($this->source));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    private function readManifest(Closure $read): mixed
    {
        try {
            return $read();
        } catch (ContentPathNotFoundException) {
            throw ContentPathNotFoundException::forPath($this->source->path, $this->modelClass);
        }
    }

    private function fireRetrieved(Model $model): void
    {
        (function (): void {
            $this->fireModelEvent('retrieved', false);
        })->call($model);
    }

    /**
     * @param  array{slug: string, mtime: int, ext: string, data: array<string, mixed>, version: string}  $record
     * @return TModel
     */
    private function hydrate(array $record): Model
    {
        $data = $record['data'];
        $data['slug'] = $record['slug'];

        $column = $this->updatedAtColumn();

        if ($column !== null && $record['mtime'] > 0 && ! array_key_exists($column, $data)) {
            $data[$column] = $record['mtime'];
        }

        $model = $this->modelClass::fromRecord(
            $data,
            $record['version'],
            $record['ext'],
            $this->source->path,
        );

        $this->aggregateRelations([$model]);

        return $model;
    }

    /**
     * @internal
     *
     * @param  array<int, Model&PaperModel>  $models
     */
    public function aggregateRelations(array $models): void
    {
        foreach ($this->aggregates as $alias => $aggregate) {
            foreach ($models as $model) {
                $values = $this->relationValues(
                    $model,
                    $aggregate['relation'],
                    $aggregate['column'],
                    $aggregate['constraint'],
                );

                $result = match ($aggregate['function']) {
                    'count' => count($values),
                    'exists' => $values !== [],
                    'max' => self::firstInOrder($values, 'desc'),
                    'sum' => array_reduce(
                        $values,
                        fn (null|float|int $total, mixed $value): null|float|int => is_numeric($value)
                            ? $total + $value
                            : $total,
                    ),
                };

                $model->setPaperAggregate($alias, $result);
            }
        }
    }

    /**
     * @return list<mixed>
     */
    private function relationValues(Model $model, string $relation, ?string $column, ?Closure $constraint): array
    {
        $scope = $constraint === null ? 'r' : 'c'.spl_object_id($constraint);
        $key = "$scope:$relation:$column";

        if (! isset($this->valueResolvers[$key])) {
            if ($constraint !== null) {
                $message = sprintf(
                    'The relation constraint for %s sets a limit or offset, which would apply across every parent at once.',
                    $relation,
                );

                $constraint = self::withoutLimit($constraint, $message);
            }

            $this->valueResolvers[$key] = self::relationFor($model, $relation)->valueResolver($column, $constraint);
        }

        return $this->valueResolvers[$key]($model);
    }

    /**
     * @internal
     */
    public static function withoutLimit(Closure $constraint, string $message): Closure
    {
        return function (self $query) use ($constraint, $message): void {
            $constraint($query);

            if ($query->limitValue !== null || $query->offsetValue !== 0) {
                throw new InvalidArgumentException($message);
            }
        };
    }

    /**
     * @param  array<int, Model>  $models
     */
    private function loadResults(array $models): void
    {
        if (count($models) > 1 && Model::preventsLazyLoading()) {
            foreach ($models as $model) {
                $model->preventsLazyLoading = true;
            }
        }

        $this->eagerLoadRelations($models);

        foreach ($models as $model) {
            $this->fireRetrieved($model);
        }
    }

    /**
     * @internal
     *
     * @param  array<int, Model>  $models
     */
    public function eagerLoadRelations(array $models): void
    {
        if ($this->with === [] || $models === []) {
            return;
        }

        $parents = collect($models);
        $first = $parents->first();

        if ($first === null) {
            return;
        }

        $roots = [];

        foreach ($this->with as $path => $constraint) {
            $segments = explode('.', $path, 2);
            $root = $segments[0];
            $rest = $segments[1] ?? null;

            $roots[$root] ??= ['constraint' => null, 'nested' => []];

            if ($rest === null) {
                $roots[$root]['constraint'] = $constraint;
            } elseif ($constraint === null) {
                $roots[$root]['nested'][] = $rest;
            } else {
                $roots[$root]['nested'][$rest] = $constraint;
            }
        }

        foreach ($roots as $name => ['constraint' => $constraint, 'nested' => $nested]) {
            $relation = self::relationFor($first, $name);

            if ($nested !== []) {
                $own = $constraint;

                $constraint = function (self $query) use ($own, $nested): void {
                    if ($own !== null) {
                        $own($query);
                    }

                    $query->with($nested);
                };
            }

            if ($constraint !== null && count($models) > 1) {
                $message = sprintf(
                    'The eager load constraint for %s sets a limit or offset, which would apply across every parent at once. Load it per model instead.',
                    $name,
                );

                $constraint = self::withoutLimit($constraint, $message);
            }

            $relation->eagerLoad($parents, $name, $constraint);
        }
    }

    private function matchesWheres(Model $model): bool
    {
        $resolve = fn (string $column): mixed => $this->storedValue($model, $column);

        return $this->matchesScopes($resolve, $model) && $this->matches($resolve, $this->wheres, $model) === true;
    }

    /**
     * @param  ManifestEntry  $record
     */
    private function recordMatches(array $record): bool
    {
        $resolve = fn (string $column): mixed => $this->recordValue($record, $column);

        return $this->matchesScopes($resolve, null) && $this->matches($resolve, $this->wheres, null) === true;
    }

    /**
     * @param  Closure(string): mixed  $resolve
     */
    private function matchesScopes(Closure $resolve, ?Model $model): bool
    {
        foreach ($this->scopeWheres as $wheres) {
            if ($this->matches($resolve, $wheres, $model) !== true) {
                return false;
            }
        }

        return true;
    }

    private function attribute(Model $model, string $column): mixed
    {
        $attributes = $model->getAttributes();

        if (array_key_exists($column, $attributes)) {
            return $model->getAttribute($column);
        }

        [$key] = explode('.', $column, 2);

        $callsMethod = method_exists($model, $key)
            && ! array_key_exists($key, $attributes)
            && ! $this->hasCastOrMutator($model, $key);

        if ($callsMethod) {
            return null;
        }

        return str_contains($column, '.') ? data_get($model, $column) : $model->getAttribute($column);
    }

    private function storedValue(Model $model, string $column): mixed
    {
        $value = $this->attribute($model, $column);

        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * @param  ManifestEntry  $record
     */
    private function recordValue(array $record, string $column): mixed
    {
        if ($column === 'slug') {
            return $record['slug'];
        }

        $data = $record['data'];

        if (array_key_exists($column, $data)) {
            return $data[$column];
        }

        $nested = str_contains($column, '.') && ! str_starts_with($column, 'slug.');

        return $nested ? data_get($data, $column) : null;
    }

    /**
     * @param  Closure(string): mixed  $resolve
     * @param  list<Where>  $wheres
     */
    private function matches(Closure $resolve, array $wheres, ?Model $model): ?bool
    {
        if ($wheres === []) {
            return true;
        }

        $result = false;
        $group = true;

        foreach ($wheres as $index => $where) {
            if ($index > 0 && $where['boolean'] === 'or') {
                $result = self::either($result, $group);
                $group = true;
            }

            if ($group === false) {
                continue;
            }

            $condition = $this->evaluateWhere($resolve, $where, $model);

            $group = match (true) {
                $condition === false => false,
                $group === null || $condition === null => null,
                default => true,
            };
        }

        return self::either($result, $group);
    }

    private static function either(?bool $left, ?bool $right): ?bool
    {
        return match (true) {
            $left === true || $right === true => true,
            $left === null || $right === null => null,
            default => false,
        };
    }

    /**
     * @param  Closure(string): mixed  $resolve
     * @param  Where  $where
     */
    private function evaluateWhere(Closure $resolve, array $where, ?Model $model): ?bool
    {
        if ($where['type'] === 'group') {
            $matched = $this->matches($resolve, $where['wheres'] ?? [], $model);

            if (! ($where['not'] ?? false) || $matched === null) {
                return $matched;
            }

            return ! $matched;
        }

        if ($where['type'] === 'has') {
            if ($model === null) {
                return false;
            }

            $values = $this->relationValues($model, $where['relation'] ?? '', null, $where['constraint'] ?? null);

            return $this->evaluateCondition(count($values), $where['operator'] ?? '>=', $where['count'] ?? 1);
        }

        $column = $where['column'] ?? '';
        $value = $resolve($column);
        $operator = $where['operator'] ?? '=';
        $expected = $where['value'] ?? null;
        $values = $where['values'] ?? [];
        $lookup = $where['lookup'] ?? [];
        $pattern = is_string($expected) ? $expected : '';
        $caseSensitive = $where['caseSensitive'] ?? false;

        if (in_array($where['type'], ['in', 'notIn'], true) && $values === []) {
            return $where['type'] === 'notIn';
        }

        $nullSafe = in_array($where['type'], ['null', 'notNull'], true)
            || in_array($operator, ['==', '===', '!=='], true);

        if ($value === null && ! $nullSafe) {
            return null;
        }

        $isPattern = in_array($where['type'], ['like', 'notLike', 'regexp', 'notRegexp'], true)
            || in_array($operator, ['like', 'not like'], true);

        if ($isPattern && (is_int($value) || is_float($value))) {
            $value = (string) $value;
        }

        if ($isPattern && ! is_string($value)) {
            return null;
        }

        if ($where['type'] === 'column') {
            $second = $resolve($where['second'] ?? '');

            return $second === null && ! $nullSafe ? null : $this->evaluateCondition($value, $operator, $second);
        }

        return match ($where['type']) {
            'in' => $this->evaluateIn($value, $values, $lookup),
            'notIn' => ! $this->evaluateIn($value, $values, $lookup),
            'contains' => is_array($value)
                ? array_any($value, fn (mixed $item): bool => $this->evaluateCondition($item, '=', $expected))
                : null,
            'containsAny' => is_array($value)
                ? array_any(
                    $value,
                    fn (mixed $item): bool => (is_string($item) || is_int($item)) && isset($lookup[$item]),
                )
                : null,
            'like' => is_string($value) && $this->evaluateLike($value, $pattern, $caseSensitive),
            'notLike' => is_string($value) && ! $this->evaluateLike($value, $pattern, $caseSensitive),
            'regexp' => is_string($value) && preg_match($pattern, $value) === 1,
            'notRegexp' => is_string($value) && preg_match($pattern, $value) === 0,
            'null' => $value === null,
            'notNull' => $value !== null,
            'between' => $this->evaluateBetween($value, $values, false),
            'notBetween' => $this->evaluateBetween($value, $values, true),
            'date', 'year', 'month', 'day' => $this->evaluateDate($value, $where['type'], $operator, $expected),
            default => $this->evaluateCondition($value, $operator, $expected),
        };
    }

    private function evaluateDate(mixed $value, string $part, string $operator, mixed $expected): ?bool
    {
        $date = $this->toDate($value);

        if ($date === null) {
            return null;
        }

        if ($part === 'date') {
            $bound = $this->toDate($expected);

            if ($bound === null) {
                return null;
            }

            return $this->evaluateCondition($date->format('Y-m-d'), $operator, $bound->format('Y-m-d'));
        }

        $actual = match ($part) {
            'year' => $date->year,
            'month' => $date->month,
            default => $date->day,
        };

        return $this->evaluateCondition($actual, $operator, $expected);
    }

    private function toDate(mixed $value, string $timezone = 'UTC'): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_int($value)) {
            return Carbon::createFromTimestamp($value, 'UTC');
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value, $timezone);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function toMoment(mixed $value): mixed
    {
        $isDate = is_int($value)
            || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1);

        return $isDate ? $this->toDate($value, date_default_timezone_get()) ?? $value : $value;
    }

    private function evaluateCondition(mixed $actual, string $operator, mixed $expected): bool
    {
        if ($actual instanceof DateTimeInterface || $expected instanceof DateTimeInterface) {
            $actual = $this->toMoment($actual);
            $expected = $this->toMoment($expected);
        }

        if ($expected instanceof DateTimeInterface && ! $actual instanceof DateTimeInterface) {
            $expected = $expected->format('Y-m-d H:i:s');
        }

        $bothPresent = $actual !== null && $expected !== null;

        $equal = match (true) {
            is_string($actual) && is_string($expected) => $actual === $expected,
            is_bool($actual) => (int) $actual == $expected,
            is_bool($expected) => $actual == (int) $expected,
            default => $actual == $expected,
        };

        return match ($operator) {
            '=' => $bothPresent && $equal,
            '==' => $actual == $expected,
            '===' => $actual === $expected,
            '!=', '<>' => $bothPresent && ! $equal,
            '!==' => $actual !== $expected,
            '>' => $bothPresent && $actual > $expected,
            '>=' => $bothPresent && $actual >= $expected,
            '<' => $bothPresent && $actual < $expected,
            '<=' => $bothPresent && $actual <= $expected,
            'like' => is_string($actual) && is_string($expected) && $this->evaluateLike($actual, $expected),
            'not like' => is_string($actual) && is_string($expected) && ! $this->evaluateLike($actual, $expected),
            default => false,
        };
    }

    private function evaluateLike(string $actual, string $pattern, bool $caseSensitive = false): bool
    {
        $modifiers = $caseSensitive ? 'su' : 'siu';
        $regex = '/^'.str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')).'$/'.$modifiers;

        return (bool) preg_match($regex, $actual);
    }

    /**
     * @param  array<array-key, DateTimeInterface|scalar|null>  $values
     * @param  array<int|string, int>  $lookup
     */
    private function evaluateIn(mixed $value, array $values, array $lookup): bool
    {
        if ($lookup !== [] && is_string($value)) {
            return isset($lookup[$value]);
        }

        return array_any($values, fn (mixed $candidate): bool => $this->evaluateCondition($value, '=', $candidate));
    }

    /**
     * @param  array<int, DateTimeInterface|scalar|null>  $values
     */
    private function evaluateBetween(mixed $value, array $values, bool $not): ?bool
    {
        $from = reset($values);
        $to = end($values);

        $outside = self::either(
            $from === null ? null : $this->evaluateCondition($value, '<', $from),
            $to === null ? null : $this->evaluateCondition($value, '>', $to),
        );

        return $not || $outside === null ? $outside : ! $outside;
    }
}
