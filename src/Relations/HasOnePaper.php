<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Relations;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;

/**
 * @template TRelated of Model&PaperModel
 *
 * @extends PaperRelation<TRelated>
 */
final readonly class HasOnePaper extends PaperRelation
{
    /**
     * @param  class-string<TRelated>  $relatedClass
     * @param  array<string, 'asc'|'desc'>  $pickOrder
     * @param  ?Closure(PaperQueryBuilder<TRelated>): mixed  $candidates
     */
    public function __construct(
        Model $parent,
        string $relatedClass,
        string $foreignKey,
        private array $pickOrder = [],
        private ?Closure $candidates = null,
    ) {
        parent::__construct($parent, $relatedClass, $foreignKey);
    }

    /**
     * @return self<TRelated>
     */
    public function latestOfMany(?string $column = null): self
    {
        return $this->ofMany($column ?? $this->createdAtColumn(), 'max');
    }

    /**
     * @return self<TRelated>
     */
    public function oldestOfMany(?string $column = null): self
    {
        return $this->ofMany($column ?? $this->createdAtColumn(), 'min');
    }

    /**
     * @param  string|array<string, string>  $column
     * @param  string|Closure(PaperQueryBuilder<TRelated>): mixed  $aggregate
     * @return self<TRelated>
     */
    public function ofMany(array|string $column, Closure|string $aggregate = 'max'): self
    {
        $keyName = $this->relatedKeyName();
        $columns = is_string($column) ? [$column => $aggregate, $keyName => $aggregate] : $column;
        $columns[$keyName] ??= 'max';

        $pickOrder = array_map(fn (Closure|string $columnAggregate) => match (
            is_string($columnAggregate) ? strtolower($columnAggregate) : null
        ) {
            'max' => 'desc',
            'min' => 'asc',
            default => throw new InvalidArgumentException(sprintf(
                "Aggregate '%s' is not supported; ofMany picks a record with max or min.",
                is_string($columnAggregate) ? $columnAggregate : get_debug_type($columnAggregate),
            )),
        }, $columns);

        $candidates = $aggregate instanceof Closure ? $aggregate : null;

        return new self($this->parent, $this->relatedClass, $this->foreignKey, $pickOrder, $candidates);
    }

    public function query(): PaperQueryBuilder
    {
        $query = $this->hasMany()->query();

        if ($this->pickOrder === []) {
            return $query;
        }

        $winners = $this->winners($query);

        return PaperQueryBuilder::forModel($this->relatedClass)
            ->whereIn($this->relatedKeyName(), array_values($winners));
    }

    /**
     * @return ?TRelated
     */
    public function getResults(): ?Model
    {
        return $this->query()->first();
    }

    public function valueResolver(?string $column, ?Closure $constraint): callable
    {
        if ($this->pickOrder === []) {
            return $this->hasMany()->valueResolver($column, $constraint);
        }

        $winners = $this->winners(PaperQueryBuilder::forModel($this->relatedClass));
        $query = PaperQueryBuilder::forModel($this->relatedClass)
            ->whereIn($this->relatedKeyName(), array_values($winners));

        if ($constraint !== null) {
            $constraint($query);
        }

        $related = $this->valuesByRelatedKey($query, $column);
        $values = [];

        foreach ($winners as $parentKey => $relatedKey) {
            if (array_key_exists($relatedKey, $related)) {
                $values[$parentKey] = [$related[$relatedKey]];
            }
        }

        return $this->resolverByParent($values);
    }

    public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void
    {
        $parentKeyName = $this->parent->getKeyName();
        $parentKeys = $this->collectKeys($parents, $parentKeyName);
        $firstByKey = [];

        if ($parentKeys !== []) {
            $query = PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->foreignKey, $parentKeys);

            if ($this->pickOrder !== []) {
                $winners = $this->winners($query);
                $query = PaperQueryBuilder::forModel($this->relatedClass)
                    ->whereIn($this->relatedKeyName(), array_values($winners));
            }

            if ($constraint !== null) {
                $constraint($query);
            }

            foreach ($query->get() as $model) {
                $key = $this->keyOf($model, $this->foreignKey);

                if ($key !== null) {
                    $firstByKey[$key] ??= $model;
                }
            }
        }

        foreach ($parents as $parent) {
            $key = $this->keyOf($parent, $parentKeyName);
            $related = $key === null ? null : ($firstByKey[$key] ?? null);

            $parent->setRelation($relationName, $related);
        }
    }

    /**
     * @param  PaperQueryBuilder<TRelated>  $query
     * @return array<int|string, int|string>
     */
    private function winners(PaperQueryBuilder $query): array
    {
        if ($this->candidates !== null) {
            $message = sprintf(
                'The ofMany constraint for %s sets a limit or offset, which would apply across every parent at once.',
                $this->relatedClass,
            );

            $candidates = PaperQueryBuilder::withoutLimit($this->candidates, $message);
            $candidates($query);
        }

        $columns = array_keys($this->pickOrder);

        foreach ($columns as $column) {
            $query->whereNotNull($column);
        }

        $rows = collect($query->columnRows([...$columns, $this->foreignKey, $this->relatedKeyName()]));

        foreach (array_reverse($columns, true) as $index => $column) {
            $rows = PaperQueryBuilder::sortByValue(
                $rows,
                fn (array $row): mixed => $row[$index],
                $this->pickOrder[$column],
            );
        }

        $winners = [];

        foreach ($rows as $row) {
            [$parentKey, $relatedKey] = array_slice($row, -2);

            if (
                (is_string($parentKey) || is_int($parentKey))
                && (is_string($relatedKey) || is_int($relatedKey))
            ) {
                $winners[$parentKey] ??= $relatedKey;
            }
        }

        return $winners;
    }

    private function createdAtColumn(): string
    {
        $relatedClass = $this->relatedClass;
        $related = new $relatedClass;
        $column = $related->usesTimestamps() ? $related->getCreatedAtColumn() : null;

        return $column ?? throw new InvalidArgumentException(
            sprintf('%s does not use timestamps; pass the column to pick by.', $relatedClass)
        );
    }

    /**
     * @return HasManyPaper<TRelated>
     */
    private function hasMany(): HasManyPaper
    {
        return new HasManyPaper($this->parent, $this->relatedClass, $this->foreignKey);
    }
}
