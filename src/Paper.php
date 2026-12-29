<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Contracts\ConditionalWriteContract;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\Contracts\ScopeContract;
use JacobJoergensen\LaravelPaper\Contracts\StorageAdapterContract;
use JacobJoergensen\LaravelPaper\Exceptions\DuplicateSlugException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidCollectionException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidModelException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidSlugException;
use JacobJoergensen\LaravelPaper\Exceptions\StaleRecordException;
use JacobJoergensen\LaravelPaper\Exceptions\UnsupportedConcurrencyException;
use JacobJoergensen\LaravelPaper\Exceptions\UnsupportedDatabaseQueryException;
use JacobJoergensen\LaravelPaper\Exceptions\UnsupportedScopeException;
use JacobJoergensen\LaravelPaper\Relations\BelongsToManyPaper;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaper;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaperByList;
use JacobJoergensen\LaravelPaper\Relations\HasOnePaper;
use JacobJoergensen\LaravelPaper\Relations\PaperRelation;
use JacobJoergensen\LaravelPaper\StorageAdapters\BestEffortWriter;
use JacobJoergensen\LaravelPaper\StorageAdapters\ConditionalWriteStatus;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * @mixin Model
 *
 * @phpstan-require-implements PaperModel
 */
trait Paper
{
    protected ?string $paperExtension = null;

    protected ?string $paperPath = null;

    protected ?string $paperVersion = null;

    /**
     * @var array<string, mixed>
     */
    protected array $paperAggregates = [];

    public static function resetPaperState(): void
    {
        PaperQueryBuilder::forgetCache(static::class);
    }

    protected function initializePaper(): void
    {
        if (! $this instanceof PaperModel) {
            throw InvalidModelException::missingContract(static::class);
        }
    }

    /**
     * @param  mixed  $scope
     * @param  mixed  $implementation
     */
    public static function addGlobalScope($scope, $implementation = null): void
    {
        $candidate = $implementation ?? $scope;

        $resolved = match (true) {
            is_string($candidate) && is_subclass_of($candidate, ScopeContract::class) => new $candidate,
            $candidate instanceof Closure, $candidate instanceof ScopeContract => $candidate,
            default => throw UnsupportedScopeException::forScope($candidate),
        };

        $identifier = match (true) {
            is_string($scope) => $scope,
            $resolved instanceof Closure => spl_object_hash($resolved),
            default => $resolved::class,
        };

        /**
         * @var array<class-string, array<string, Closure|ScopeContract<static>>> $scopes
         */
        $scopes = static::getAllGlobalScopes();
        $scopes[static::class][$identifier] = $resolved;

        static::setAllGlobalScopes($scopes);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function query(): PaperQueryBuilder
    {
        return PaperQueryBuilder::forModel(static::class);
    }

    /**
     * @param  ScopeContract<static>|string  $scope
     * @return PaperQueryBuilder<static>
     */
    public static function withoutGlobalScope(ScopeContract|string $scope): PaperQueryBuilder
    {
        return static::query()->withoutGlobalScope($scope);
    }

    /**
     * @param  ?array<int, ScopeContract<static>|string>  $scopes
     * @return PaperQueryBuilder<static>
     */
    public static function withoutGlobalScopes(?array $scopes = null): PaperQueryBuilder
    {
        return static::query()->withoutGlobalScopes($scopes);
    }

    /**
     * @param  array<int, string>|string  $columns
     * @return Collection<int, static>
     */
    public static function all($columns = ['*']): Collection
    {
        if ((array) $columns !== ['*']) {
            throw UnsupportedDatabaseQueryException::forColumns(static::class);
        }

        return static::query()->get();
    }

    /**
     * @param  array<int, string>|string  $columns
     */
    public static function find(mixed $id, $columns = ['*']): ?static
    {
        if ((array) $columns !== ['*']) {
            throw UnsupportedDatabaseQueryException::forColumns(static::class);
        }

        if ($id === null) {
            return null;
        }

        return static::query()->find(self::keyToString($id));
    }

    /**
     * @param  array<int, string>|string  $columns
     */
    public static function findOrFail(mixed $id, $columns = ['*']): static
    {
        $model = static::find($id, $columns);

        if ($model === null) {
            throw new ModelNotFoundException()->setModel(static::class, [self::keyToString($id)]);
        }

        return $model;
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return static|TValue
     */
    public static function findOr(mixed $id, Closure $callback): mixed
    {
        return static::find($id) ?? $callback();
    }

    /**
     * @param  array<int, ?scalar>|Arrayable<int, ?scalar>  $ids
     * @return Collection<int, static>
     */
    public static function findMany(array|Arrayable $ids): Collection
    {
        return static::query()->findMany($ids);
    }

    /**
     * @param  (Closure(PaperQueryBuilder<static>): mixed)|string|array<array-key, mixed>  $column
     * @return PaperQueryBuilder<static>
     */
    public static function where(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->where($column, $operator, $value);
    }

    /**
     * @param  (Closure(PaperQueryBuilder<static>): mixed)|string|array<array-key, mixed>  $column
     * @return PaperQueryBuilder<static>
     */
    public static function orWhere(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhere($column, $operator, $value);
    }

    /**
     * @param  (Closure(PaperQueryBuilder<static>): mixed)|string|array<array-key, mixed>  $column
     * @return PaperQueryBuilder<static>
     */
    public static function whereNot(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereNot($column, $operator, $value);
    }

    /**
     * @param  (Closure(PaperQueryBuilder<static>): mixed)|string|array<array-key, mixed>  $column
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNot(
        array|Closure|string $column,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $operator = null,
        null|BackedEnum|bool|DateTimeInterface|float|int|string $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereNot($column, $operator, $value);
    }

    /**
     * @param  (callable(PaperQueryBuilder<static>, mixed): mixed)|null  $callback
     * @param  (callable(PaperQueryBuilder<static>, mixed): mixed)|null  $default
     * @return PaperQueryBuilder<static>
     */
    public static function when(mixed $value, ?callable $callback = null, ?callable $default = null): PaperQueryBuilder
    {
        return static::query()->when($value, $callback, $default);
    }

    /**
     * @param  (callable(PaperQueryBuilder<static>, mixed): mixed)|null  $callback
     * @param  (callable(PaperQueryBuilder<static>, mixed): mixed)|null  $default
     * @return PaperQueryBuilder<static>
     */
    public static function unless(
        mixed $value,
        ?callable $callback = null,
        ?callable $default = null,
    ): PaperQueryBuilder {
        return static::query()->unless($value, $callback, $default);
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     * @return PaperQueryBuilder<static>
     */
    public static function whereIn(
        string $column,
        array $values,
        string $boolean = 'and',
        bool $not = false,
    ): PaperQueryBuilder {
        return static::query()->whereIn($column, $values, $boolean, $not);
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereIn(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->orWhereIn($column, $values);
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     * @return PaperQueryBuilder<static>
     */
    public static function whereNotIn(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->whereNotIn($column, $values);
    }

    /**
     * @param  array<int, BackedEnum|DateTimeInterface|scalar>  $values
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNotIn(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->orWhereNotIn($column, $values);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     * @return PaperQueryBuilder<static>
     */
    public static function whereBelongsTo(
        Collection|Model $related,
        ?string $relationshipName = null,
    ): PaperQueryBuilder {
        return static::query()->whereBelongsTo($related, $relationshipName);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereBelongsTo(
        Collection|Model $related,
        ?string $relationshipName = null,
    ): PaperQueryBuilder {
        return static::query()->orWhereBelongsTo($related, $relationshipName);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     * @return PaperQueryBuilder<static>
     */
    public static function whereAttachedTo(
        Collection|Model $related,
        ?string $relationshipName = null,
    ): PaperQueryBuilder {
        return static::query()->whereAttachedTo($related, $relationshipName);
    }

    /**
     * @param  Model|Collection<int, Model>  $related
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereAttachedTo(
        Collection|Model $related,
        ?string $relationshipName = null,
    ): PaperQueryBuilder {
        return static::query()->orWhereAttachedTo($related, $relationshipName);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereContains(string $column, bool|float|int|string $value): PaperQueryBuilder
    {
        return static::query()->whereContains($column, $value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereContains(string $column, bool|float|int|string $value): PaperQueryBuilder
    {
        return static::query()->orWhereContains($column, $value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereLike(
        string $column,
        string $value,
        bool $caseSensitive = false,
        string $boolean = 'and',
        bool $not = false,
    ): PaperQueryBuilder {
        return static::query()->whereLike($column, $value, $caseSensitive, $boolean, $not);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereLike(string $column, string $value, bool $caseSensitive = false): PaperQueryBuilder
    {
        return static::query()->orWhereLike($column, $value, $caseSensitive);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereNotLike(string $column, string $value, bool $caseSensitive = false): PaperQueryBuilder
    {
        return static::query()->whereNotLike($column, $value, $caseSensitive);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNotLike(string $column, string $value, bool $caseSensitive = false): PaperQueryBuilder
    {
        return static::query()->orWhereNotLike($column, $value, $caseSensitive);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereColumn(string $first, string $operator, ?string $second = null): PaperQueryBuilder
    {
        return static::query()->whereColumn($first, $operator, $second);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereColumn(string $first, string $operator, ?string $second = null): PaperQueryBuilder
    {
        return static::query()->orWhereColumn($first, $operator, $second);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereRegexp(string $column, string $pattern): PaperQueryBuilder
    {
        return static::query()->whereRegexp($column, $pattern);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereRegexp(string $column, string $pattern): PaperQueryBuilder
    {
        return static::query()->orWhereRegexp($column, $pattern);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereNotRegexp(string $column, string $pattern): PaperQueryBuilder
    {
        return static::query()->whereNotRegexp($column, $pattern);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNotRegexp(string $column, string $pattern): PaperQueryBuilder
    {
        return static::query()->orWhereNotRegexp($column, $pattern);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereDate(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereDate($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereDate(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereDate($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereYear(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereYear($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereYear(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereYear($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereMonth(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereMonth($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereMonth(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereMonth($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereDay(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereDay($column, $operator, $value);
    }

    /**
     * @param  DateTimeInterface|scalar|null  $operator
     * @param  DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereDay(string $column, mixed $operator, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereDay($column, $operator, $value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function has(
        string $relation,
        string $operator = '>=',
        int $count = 1,
        string $boolean = 'and',
        ?Closure $constraint = null,
    ): PaperQueryBuilder {
        return static::query()->has($relation, $operator, $count, $boolean, $constraint);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orHas(string $relation, string $operator = '>=', int $count = 1): PaperQueryBuilder
    {
        return static::query()->orHas($relation, $operator, $count);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function doesntHave(
        string $relation,
        string $boolean = 'and',
        ?Closure $constraint = null,
    ): PaperQueryBuilder {
        return static::query()->doesntHave($relation, $boolean, $constraint);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orDoesntHave(string $relation): PaperQueryBuilder
    {
        return static::query()->orDoesntHave($relation);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
    ): PaperQueryBuilder {
        return static::query()->whereHas($relation, $constraint, $operator, $count);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function withWhereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
    ): PaperQueryBuilder {
        return static::query()->withWhereHas($relation, $constraint, $operator, $count);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereHas(
        string $relation,
        ?Closure $constraint = null,
        string $operator = '>=',
        int $count = 1,
    ): PaperQueryBuilder {
        return static::query()->orWhereHas($relation, $constraint, $operator, $count);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereDoesntHave(string $relation, ?Closure $constraint = null): PaperQueryBuilder
    {
        return static::query()->whereDoesntHave($relation, $constraint);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereDoesntHave(string $relation, ?Closure $constraint = null): PaperQueryBuilder
    {
        return static::query()->orWhereDoesntHave($relation, $constraint);
    }

    /**
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereRelation(
        string $relation,
        string $column,
        mixed $operator = null,
        mixed $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 3 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereRelation($relation, $column, $operator, $value);
    }

    /**
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereRelation(
        string $relation,
        string $column,
        mixed $operator = null,
        mixed $value = null,
    ): PaperQueryBuilder {
        [$operator, $value] = func_num_args() === 3 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereRelation($relation, $column, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereAny(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereAny($columns, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereAny(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereAny($columns, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereAll(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereAll($columns, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereAll(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereAll($columns, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function whereNone(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->whereNone($columns, $operator, $value);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNone(array $columns, mixed $operator = null, mixed $value = null): PaperQueryBuilder
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->orWhereNone($columns, $operator, $value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereNull(string $column): PaperQueryBuilder
    {
        return static::query()->whereNull($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNull(string $column): PaperQueryBuilder
    {
        return static::query()->orWhereNull($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function whereNotNull(string $column): PaperQueryBuilder
    {
        return static::query()->whereNotNull($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNotNull(string $column): PaperQueryBuilder
    {
        return static::query()->orWhereNotNull($column);
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     * @return PaperQueryBuilder<static>
     */
    public static function whereBetween(
        string $column,
        array $values,
        string $boolean = 'and',
        bool $not = false,
    ): PaperQueryBuilder {
        return static::query()->whereBetween($column, $values, $boolean, $not);
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereBetween(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->orWhereBetween($column, $values);
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     * @return PaperQueryBuilder<static>
     */
    public static function whereNotBetween(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->whereNotBetween($column, $values);
    }

    /**
     * @param  array{0: BackedEnum|DateTimeInterface|scalar, 1: BackedEnum|DateTimeInterface|scalar}  $values
     * @return PaperQueryBuilder<static>
     */
    public static function orWhereNotBetween(string $column, array $values): PaperQueryBuilder
    {
        return static::query()->orWhereNotBetween($column, $values);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orderBy(string $column, string $direction = 'asc'): PaperQueryBuilder
    {
        return static::query()->orderBy($column, $direction);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function orderByDesc(string $column): PaperQueryBuilder
    {
        return static::query()->orderByDesc($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function latest(?string $column = null): PaperQueryBuilder
    {
        return static::query()->latest($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function oldest(?string $column = null): PaperQueryBuilder
    {
        return static::query()->oldest($column);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function inRandomOrder(): PaperQueryBuilder
    {
        return static::query()->inRandomOrder();
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function limit(int $value): PaperQueryBuilder
    {
        return static::query()->limit($value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function take(int $value): PaperQueryBuilder
    {
        return static::query()->take($value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function offset(int $value): PaperQueryBuilder
    {
        return static::query()->offset($value);
    }

    /**
     * @return PaperQueryBuilder<static>
     */
    public static function skip(int $value): PaperQueryBuilder
    {
        return static::query()->skip($value);
    }

    /**
     * @param  array<int, string>|string  $columns
     * @return Collection<int, static>
     */
    public static function get(array|string $columns = ['*']): Collection
    {
        return static::query()->get($columns);
    }

    public static function first(): ?static
    {
        return static::query()->first();
    }

    /**
     * @param  (Closure(PaperQueryBuilder<static>): mixed)|string|array<array-key, mixed>  $column
     * @param  BackedEnum|DateTimeInterface|scalar|null  $operator
     * @param  BackedEnum|DateTimeInterface|scalar|null  $value
     */
    public static function firstWhere(
        array|Closure|string $column,
        mixed $operator = null,
        mixed $value = null,
    ): ?static {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operator] : [$operator, $value];

        return static::query()->firstWhere($column, $operator, $value);
    }

    public static function firstOrFail(): static
    {
        return static::query()->firstOrFail();
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return static|TValue
     */
    public static function firstOr(Closure $callback): mixed
    {
        return static::query()->firstOr($callback);
    }

    public static function sole(): static
    {
        return static::query()->sole();
    }

    public static function count(): int
    {
        return static::query()->count();
    }

    public static function min(string $column): mixed
    {
        return static::query()->min($column);
    }

    public static function max(string $column): mixed
    {
        return static::query()->max($column);
    }

    public static function sum(string $column): float|int
    {
        return static::query()->sum($column);
    }

    public static function avg(string $column): null|float|int
    {
        return static::query()->avg($column);
    }

    public static function average(string $column): null|float|int
    {
        return static::query()->average($column);
    }

    /**
     * @return Collection<array-key, int>
     */
    public static function countBy(string $column): Collection
    {
        return static::query()->countBy($column);
    }

    public static function exists(): bool
    {
        return static::query()->exists();
    }

    public static function doesntExist(): bool
    {
        return static::query()->doesntExist();
    }

    /**
     * @return Collection<int, mixed>
     */
    public static function pluck(string $column, ?string $key = null): Collection
    {
        return static::query()->pluck($column, $key);
    }

    /**
     * @return LazyCollection<int, static>
     */
    public static function lazy(int $chunkSize = 1000): LazyCollection
    {
        return static::query()->lazy($chunkSize);
    }

    /**
     * @param  callable(Collection<int, static>, int): mixed  $callback
     */
    public static function chunk(int $count, callable $callback): bool
    {
        return static::query()->chunk($count, $callback);
    }

    /**
     * @param  callable(static, array-key): mixed  $callback
     */
    public static function each(callable $callback, int $count = 1000): bool
    {
        return static::query()->each($callback, $count);
    }

    public static function value(string $column): mixed
    {
        return static::query()->value($column);
    }

    /**
     * @return LengthAwarePaginator<int, static>
     */
    public static function paginate(int $perPage = 15, ?int $page = null): LengthAwarePaginator
    {
        return static::query()->paginate($perPage, $page);
    }

    /**
     * @return Paginator<int, static>
     */
    public static function simplePaginate(int $perPage = 15, ?int $page = null): Paginator
    {
        return static::query()->simplePaginate($perPage, $page);
    }

    /**
     * @param  array<int, static>  $models
     * @return PaperCollection<static>
     */
    public function newCollection(array $models = []): PaperCollection
    {
        $class = $this->resolveCollectionFromAttribute() ?? PaperCollection::class;

        if (! is_a($class, PaperCollection::class, true)) {
            throw InvalidCollectionException::forCollection($class, static::class);
        }

        $collection = new $class($models);

        $autoloads = method_exists(Model::class, 'isAutomaticallyEagerLoadingRelationships')
            && Model::isAutomaticallyEagerLoadingRelationships();

        if ($autoloads) {
            $collection->withRelationshipAutoloading();
        }

        return $collection;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function load($relations, string ...$more): static
    {
        $this->newCollection([$this])->load($relations, ...$more);

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function loadMissing($relations, string ...$more): static
    {
        $this->newCollection([$this])->loadMissing($relations, ...$more);

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function loadCount($relations, string ...$more): static
    {
        $this->newCollection([$this])->loadCount($relations, ...$more);

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     */
    public function loadExists($relations): static
    {
        $this->newCollection([$this])->loadExists($relations);

        return $this;
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     * @return PaperQueryBuilder<static>
     */
    public static function with($relations, Closure|string ...$more): PaperQueryBuilder
    {
        return static::query()->with($relations, ...$more);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     * @return PaperQueryBuilder<static>
     */
    public static function withCount(array|string $relations, string ...$more): PaperQueryBuilder
    {
        return static::query()->withCount($relations, ...$more);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relations
     * @return PaperQueryBuilder<static>
     */
    public static function withExists(array|string $relations): PaperQueryBuilder
    {
        return static::query()->withExists($relations);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relation
     * @return PaperQueryBuilder<static>
     */
    public static function withSum(array|string $relation, string $column): PaperQueryBuilder
    {
        return static::query()->withSum($relation, $column);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $relation
     * @return PaperQueryBuilder<static>
     */
    public static function withMax(array|string $relation, string $column): PaperQueryBuilder
    {
        return static::query()->withMax($relation, $column);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes = []): static
    {
        $model = new static;
        $model->fill($attributes);

        $saved = $model->save();

        if (! $saved && self::keyToString($model->getKey()) === '') {
            throw InvalidSlugException::missing();
        }

        return $model;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    public static function firstOrCreate(array $attributes, array $values = []): static
    {
        $existing = self::firstWhereAttributes($attributes);

        if ($existing !== null) {
            return $existing;
        }

        return static::create(array_merge($attributes, $values));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    public static function firstOrNew(array $attributes, array $values = []): static
    {
        $existing = self::firstWhereAttributes($attributes);

        if ($existing !== null) {
            return $existing;
        }

        $model = new static;
        $model->fill(array_merge($attributes, $values));

        return $model;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $existing = self::firstWhereAttributes($attributes);

        if ($existing !== null) {
            $existing->fill($values);
            $existing->save();

            return $existing;
        }

        return static::create(array_merge($attributes, $values));
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function fromRecord(array $attributes, string $version, string $extension, string $path): static
    {
        $model = new static;
        $model->setRawAttributes(PaperCasts::fromStorage($model, $attributes), true);
        $model->exists = true;
        $model->paperVersion = $version;
        $model->paperExtension = $extension;
        $model->paperPath = $path;

        return $model;
    }

    /**
     * @internal
     */
    public function setPaperAggregate(string $column, mixed $value): void
    {
        $this->paperAggregates[$column] = $value;
    }

    public function getKeyName(): string
    {
        return 'slug';
    }

    public function getContentPath(): string
    {
        return PaperQueryBuilder::declaredContentPath(static::class);
    }

    public function getFilePath(): string
    {
        $slug = self::keyToString($this->getKey());

        return $this->filePathFor($slug, $this->checkedSource());
    }

    private function filePathFor(string $slug, ContentSource $source): string
    {
        if ($slug === '') {
            throw InvalidSlugException::missing();
        }

        PaperQueryBuilder::guardSlug($slug);

        if ($this->paperExtension === null) {
            $manifest = app(PaperManifest::class);
            $record = $this->exists ? $manifest->record($source, $this->storedSlug()) : null;

            $this->paperExtension = $record['ext'] ?? $source->driver->extensions()[0];
        }

        return $source->path.'/'.$slug.'.'.$this->paperExtension;
    }

    /**
     * @param  ?string  $field
     */
    public function resolveRouteBinding(mixed $value, $field = null): ?static
    {
        return static::query()->where($field ?? $this->getRouteKeyName(), self::keyToString($value))->first();
    }

    /**
     * @param  string  $childType
     * @param  ?string  $field
     */
    public function resolveChildRouteBinding($childType, mixed $value, mixed $field): ?Model
    {
        $relationName = Str::plural(Str::camel($childType));
        $relation = PaperQueryBuilder::relationFor($this, $relationName);

        $relatedClass = $relation->relatedClass;
        $childField = is_string($field) ? $field : new $relatedClass()->getRouteKeyName();

        return $relation->query()->where($childField, self::keyToString($value))->first();
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public function usesTimestamps(): bool
    {
        return PaperQueryBuilder::usesTimestamps(static::class);
    }

    /**
     * @param  string  $key
     */
    public function getAttribute($key): mixed
    {
        if (array_key_exists($key, $this->paperAggregates)) {
            $value = $this->paperAggregates[$key];

            return $value instanceof DateTimeInterface ? clone $value : $value;
        }

        if (! array_key_exists($key, $this->attributes)) {
            $this->loadPaperBody($key);
        }

        return parent::getAttribute($key);
    }

    /**
     * @param  int  $flags
     */
    protected function asJson(mixed $value, $flags = 0): mixed
    {
        return parent::asJson($value, $flags | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  string  $method
     */
    protected function getRelationshipFromMethod($method): mixed
    {
        $relation = $this->$method();

        if (! $relation instanceof PaperRelation) {
            return parent::getRelationshipFromMethod($method);
        }

        $results = $relation->getResults();

        $this->setRelation($method, $results);

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesToArray(): array
    {
        $this->loadPaperBody();

        $arrayable = $this->getArrayableItems($this->paperAggregates);
        $visibleAggregates = array_intersect_key($this->paperAggregates, $arrayable);

        foreach ($visibleAggregates as $column => $value) {
            if ($value instanceof DateTimeInterface) {
                $visibleAggregates[$column] = $this->serializeDate($value);
            }
        }

        return [...parent::attributesToArray(), ...$visibleAggregates];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $manifest = app(PaperManifest::class);
        $source = $this->checkedSource();
        $driver = $source->driver;
        $adapter = $source->adapter;

        $isCreating = ! $this->exists;

        if ($this->fireModelEvent('saving') === false) {
            return false;
        }

        if (! $isCreating && ! $this->isDirty()) {
            $this->fireModelEvent('saved', false);

            return true;
        }

        if ($this->fireModelEvent($isCreating ? 'creating' : 'updating') === false) {
            return false;
        }

        $slug = self::keyToString($this->getKey());

        if ($slug === '') {
            return false;
        }

        PaperQueryBuilder::guardWritableSlug($slug, $source->nested);

        $filepath = $this->filePathFor($slug, $source);
        $original = self::keyToString($this->getRawOriginal($this->getKeyName()));

        $this->loadPaperBody();

        $attributes = PaperCasts::toStorage($this, $this->getAttributes());
        $mtimeColumn = null;

        if ($this->usesTimestamps()) {
            $updatedAt = $this->getUpdatedAtColumn();
            $stored = $isCreating ? null : $manifest->record($source, $this->storedSlug());

            if ($updatedAt !== null && ($stored === null || ! array_key_exists($updatedAt, $stored['data']))) {
                unset($attributes[$updatedAt]);
                $mtimeColumn = $updatedAt;
            }
        }

        $content = $driver->serialize($attributes);
        $parsed = $driver->parse($content);

        $manifest->storable($driver, $filepath, $parsed);

        $adapter->ensureDirectoryExists(dirname($filepath));

        $isRenaming = $original !== '' && $original !== $slug;
        $conflicts = [];

        foreach ($driver->extensions() as $extension) {
            $sibling = $source->path.'/'.$slug.'.'.$extension;

            if ($sibling !== $filepath) {
                $conflicts[] = $sibling;
            }
        }

        $result = match (true) {
            $isCreating => self::paperWriter($adapter)->createIfMissing($filepath, $content, $conflicts),
            $isRenaming => self::paperWriter($adapter)->moveIf(
                $this->filePathFor($original, $source),
                $filepath,
                $content,
                $this->writeVersion(),
                $conflicts,
            ),
            default => self::paperWriter($adapter)->replaceIf($filepath, $content, $this->writeVersion()),
        };

        match ($result->status) {
            ConditionalWriteStatus::Taken => throw DuplicateSlugException::forSlug($slug, (string) $result->path),
            ConditionalWriteStatus::Mismatch => throw StaleRecordException::changed($this->storedSlug()),
            ConditionalWriteStatus::Missing => throw StaleRecordException::gone($this->storedSlug()),
            default => null,
        };

        if ($result->status !== ConditionalWriteStatus::Written || $result->version === null) {
            return false;
        }

        $this->exists = true;
        $this->paperVersion = $result->version;
        $this->paperPath = $source->path;

        $manifest->put($source, $slug, $filepath, $isRenaming ? $original : null);

        if ($mtimeColumn !== null) {
            $this->attributes[$mtimeColumn] = $adapter->lastModified($filepath);
        }

        if ($isCreating) {
            $this->wasRecentlyCreated = true;
        } else {
            $this->syncChanges();
        }

        $this->fireModelEvent($isCreating ? 'created' : 'updated', false);
        $this->fireModelEvent('saved', false);

        $this->syncOriginal();

        return true;
    }

    private function writeVersion(): ?string
    {
        if (self::paperConcurrency() === ConcurrencyPolicy::Off) {
            return null;
        }

        return $this->paperVersion ?? throw StaleRecordException::unverifiable($this->storedSlug());
    }

    private static function paperConcurrency(): ConcurrencyPolicy
    {
        return ConcurrencyPolicy::fromConfig(config('paper.concurrency'));
    }

    private static function paperWriter(StorageAdapterContract $adapter): ConditionalWriteContract
    {
        $atomic = $adapter->conditionalWriter() !== null;

        if (! $atomic && self::paperConcurrency() === ConcurrencyPolicy::Strict) {
            throw UnsupportedConcurrencyException::forAdapter($adapter::class);
        }

        return BestEffortWriter::of($adapter);
    }

    /**
     * @param  ?array<int, string>  $except
     */
    public function replicate(?array $except = null): static
    {
        $this->loadPaperBody();

        return parent::replicate($except);
    }

    /**
     * @param  array<int|string, string|Closure>|string  $with
     */
    public function fresh($with = [], string ...$more): ?static
    {
        if (! $this->exists) {
            return null;
        }

        $this->guardPaperSource();

        $names = is_string($with) ? [$with, ...$more] : $with;

        return static::with($names)->withoutGlobalScopes()->find($this->storedSlug());
    }

    public function refresh(): static
    {
        if (! $this->exists) {
            return $this;
        }

        $slug = $this->storedSlug();
        $fresh = $this->fresh() ?? throw new ModelNotFoundException()->setModel(static::class, [$slug]);
        $this->setRawAttributes($fresh->getAttributes(), true);
        $this->paperVersion = $fresh->paperVersion;
        $this->paperExtension = $fresh->paperExtension;
        $this->paperAggregates = [];

        $loaded = array_keys($this->relations);

        return $loaded === [] ? $this : $this->load($loaded);
    }

    /**
     * @return array<string, PaperRelation<Model&PaperModel>>
     */
    public function paperRelations(): array
    {
        $relations = [];

        foreach (new ReflectionClass(static::class)->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()) {
                continue;
            }

            $returnType = $method->getReturnType();

            if (! $returnType instanceof ReflectionNamedType || $returnType->isBuiltin()) {
                continue;
            }

            if ($method->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            if (! is_a($returnType->getName(), PaperRelation::class, true)) {
                continue;
            }

            $name = $method->getName();
            $relation = $this->{$name}();

            if ($relation instanceof PaperRelation && $relation->parent === $this) {
                $relations[$name] = $relation;
            }
        }

        return $relations;
    }

    /**
     * @template TRelated of Model&PaperModel
     *
     * @param  class-string<TRelated>  $related
     * @return BelongsToPaper<TRelated>
     */
    protected function belongsToPaper(string $related, ?string $foreignKey = null): BelongsToPaper
    {
        $foreignKey ??= Str::snake(class_basename($related)).'_slug';

        return new BelongsToPaper($this, $related, $foreignKey);
    }

    /**
     * @template TRelated of Model&PaperModel
     *
     * @param  class-string<TRelated>  $related
     * @return HasManyPaper<TRelated>
     */
    protected function hasManyPaper(string $related, ?string $foreignKey = null): HasManyPaper
    {
        $foreignKey ??= Str::snake(class_basename(static::class)).'_slug';

        return new HasManyPaper($this, $related, $foreignKey);
    }

    /**
     * @template TRelated of Model&PaperModel
     *
     * @param  class-string<TRelated>  $related
     * @return HasOnePaper<TRelated>
     */
    protected function hasOnePaper(string $related, ?string $foreignKey = null): HasOnePaper
    {
        $foreignKey ??= Str::snake(class_basename(static::class)).'_slug';

        return new HasOnePaper($this, $related, $foreignKey);
    }

    /**
     * @template TRelated of Model&PaperModel
     *
     * @param  class-string<TRelated>  $related
     * @return BelongsToManyPaper<TRelated>
     */
    protected function belongsToManyPaper(string $related, ?string $foreignKey = null): BelongsToManyPaper
    {
        $foreignKey ??= Str::snake(class_basename($related)).'_slugs';

        return new BelongsToManyPaper($this, $related, $foreignKey);
    }

    /**
     * @template TRelated of Model&PaperModel
     *
     * @param  class-string<TRelated>  $related
     * @return HasManyPaperByList<TRelated>
     */
    protected function hasManyPaperByList(string $related, ?string $foreignKey = null): HasManyPaperByList
    {
        $foreignKey ??= Str::snake(class_basename(static::class)).'_slugs';

        return new HasManyPaperByList($this, $related, $foreignKey);
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function increment($column, $amount = 1, array $extra = []): false|int
    {
        return $this->incrementOrDecrementColumns([$column => $amount], $extra, 'increment');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function decrement($column, $amount = 1, array $extra = []): false|int
    {
        return $this->incrementOrDecrementColumns([$column => $amount], $extra, 'decrement');
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): false|int
    {
        return $this->incrementOrDecrementColumns($columns, $extra, 'increment');
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): false|int
    {
        return $this->incrementOrDecrementColumns($columns, $extra, 'decrement');
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function incrementQuietly($column, $amount = 1, array $extra = []): false|int
    {
        return static::withoutEvents(fn (): false|int => $this->increment($column, $amount, $extra));
    }

    /**
     * @param  string  $column
     * @param  float|int  $amount
     * @param  array<string, mixed>  $extra
     */
    public function decrementQuietly($column, $amount = 1, array $extra = []): false|int
    {
        return static::withoutEvents(fn (): false|int => $this->decrement($column, $amount, $extra));
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEachQuietly(array $columns, array $extra = []): false|int
    {
        return static::withoutEvents(fn (): false|int => $this->incrementEach($columns, $extra));
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEachQuietly(array $columns, array $extra = []): false|int
    {
        return static::withoutEvents(fn (): false|int => $this->decrementEach($columns, $extra));
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    private function incrementOrDecrementColumns(array $columns, array $extra, string $method): false|int
    {
        $amounts = PaperQueryBuilder::incrementAmounts($columns, $method);

        if (! $this->exists) {
            return false;
        }

        $unsaved = array_diff_key($this->getDirty(), $amounts, $extra);

        foreach ($amounts as $column => $amount) {
            if ($this->isClassDeviable($column)) {
                $this->setAttribute($column, $this->deviateClassCastableAttribute($method, $column, $amount));

                continue;
            }

            $current = $this->getAttribute($column) ?? 0;

            if (! is_numeric($current)) {
                throw new InvalidArgumentException("The '$column' attribute is not numeric and cannot be {$method}ed.");
            }

            $this->setAttribute($column, $method === 'increment' ? $current + $amount : $current - $amount);
        }

        $this->forceFill($extra);

        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        $previous = array_intersect_key($this->original, $amounts);

        foreach (array_keys($unsaved) as $key) {
            if (array_key_exists($key, $this->original)) {
                $this->attributes[$key] = $this->original[$key];
            } else {
                unset($this->attributes[$key]);
            }
        }

        try {
            $saved = $this->saveQuietly();
        } finally {
            $this->attributes = array_replace($this->attributes, $unsaved);
        }

        if (! $saved) {
            return false;
        }

        $this->original = array_replace($this->original, $previous);

        $this->fireModelEvent('updated', false);

        $this->syncOriginalAttributes(array_keys($amounts));

        return 1;
    }

    public function delete(): bool
    {
        if (! $this->exists) {
            return false;
        }

        $source = $this->checkedSource();

        if ($this->fireModelEvent('deleting') === false) {
            return false;
        }

        $manifest = app(PaperManifest::class);
        $slug = $this->storedSlug();
        $filepath = $this->filePathFor($slug, $source);

        $this->loadPaperBody();

        $result = self::paperWriter($source->adapter)->deleteIf($filepath, $this->writeVersion());

        match ($result->status) {
            ConditionalWriteStatus::Mismatch => throw StaleRecordException::changed($slug),
            ConditionalWriteStatus::Missing => throw StaleRecordException::gone($slug),
            default => null,
        };

        if ($result->status !== ConditionalWriteStatus::Removed) {
            return false;
        }

        $manifest->forget($source, $slug);
        $this->exists = false;
        $this->paperVersion = null;
        $this->fireModelEvent('deleted', false);

        return true;
    }

    /**
     * @param  Collection<array-key, mixed>|array<array-key, mixed>|int|string  $ids
     */
    public static function destroy($ids): int
    {
        $ids = func_num_args() > 1 ? func_get_args() : $ids;

        return app(PaperManifest::class)->deferring(fn (): int => parent::destroy($ids));
    }

    public function newQuery(): never
    {
        throw UnsupportedDatabaseQueryException::forModel(static::class);
    }

    public function newModelQuery(): never
    {
        throw UnsupportedDatabaseQueryException::forModel(static::class);
    }

    /**
     * @internal
     *
     * @param  array<int, scalar>|scalar  $ids
     * @return PaperQueryBuilder<static>
     */
    public function newQueryForRestoration(mixed $ids): PaperQueryBuilder
    {
        $slugs = array_map(self::keyToString(...), array_values((array) $ids));

        return static::query()->withoutGlobalScopes()->whereIn('slug', $slugs);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function saveOrFail(array $options = []): never
    {
        throw UnsupportedDatabaseQueryException::forMethod(static::class, 'saveOrFail');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    public function updateOrFail(array $attributes = [], array $options = []): never
    {
        throw UnsupportedDatabaseQueryException::forMethod(static::class, 'updateOrFail');
    }

    public function deleteOrFail(): never
    {
        throw UnsupportedDatabaseQueryException::forMethod(static::class, 'deleteOrFail');
    }

    public function refreshForUpdate(): never
    {
        throw UnsupportedDatabaseQueryException::forMethod(static::class, 'refreshForUpdate');
    }

    /**
     * @return Builder<static>
     */
    public function newQueryWithoutScopes(): Builder
    {
        return parent::newModelQuery();
    }

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        return static::query()->{$method}(...$parameters);
    }

    private function loadPaperBody(?string $key = null): void
    {
        $column = PaperQueryBuilder::driverFor(static::class)->bodyColumn();

        if ($column === null || ($key !== null && $key !== $column)) {
            return;
        }

        if (! $this->exists || array_key_exists($column, $this->attributes)) {
            return;
        }

        $source = $this->checkedSource();
        $filepath = $this->filePathFor($this->storedSlug(), $source);

        $body = app(PaperManifest::class)->body($source, $filepath);
        $attributes = PaperCasts::fromStorage($this, [$column => $body]);

        $this->attributes[$column] = $attributes[$column];
        $this->original[$column] = $attributes[$column];
    }

    /**
     * @internal
     */
    public function guardPaperSource(): void
    {
        $this->checkedSource();
    }

    private function checkedSource(): ContentSource
    {
        $source = PaperQueryBuilder::sourceFor(static::class);

        if ($this->paperPath !== null && $this->paperPath !== $source->path) {
            throw StaleRecordException::sourceChanged($this->storedSlug(), $this->paperPath, $source->path);
        }

        return $source;
    }

    private function storedSlug(): string
    {
        $original = self::keyToString($this->getRawOriginal($this->getKeyName()));

        if ($original !== '') {
            return $original;
        }

        return self::keyToString($this->getKey());
    }

    private static function keyToString(mixed $key): string
    {
        return is_scalar($key) ? (string) $key : '';
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function firstWhereAttributes(array $attributes): ?static
    {
        $query = static::query();

        foreach ($attributes as $column => $value) {
            /**
             * @var BackedEnum|DateTimeInterface|scalar|null $value
             */
            $query->where($column, $value);
        }

        return $query->first();
    }
}
