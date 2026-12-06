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
     */
    public function __construct(
        Model $parent,
        string $relatedClass,
        string $foreignKey,
        private ?string $pickColumn = null,
        private string $pickDirection = 'asc',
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
     * @return self<TRelated>
     */
    public function ofMany(string $column, string $aggregate = 'max'): self
    {
        $direction = match (strtolower($aggregate)) {
            'max' => 'desc',
            'min' => 'asc',
            default => throw new InvalidArgumentException(
                sprintf("Aggregate '%s' is not supported; ofMany picks a record with max or min.", $aggregate)
            ),
        };

        return new self($this->parent, $this->relatedClass, $this->foreignKey, $column, $direction);
    }

    /**
     * @return PaperQueryBuilder<TRelated>
     */
    public function query(): PaperQueryBuilder
    {
        $query = $this->hasMany()->query();

        return $this->picked($query);
    }

    /**
     * @return ?TRelated
     */
    public function getResults(): ?Model
    {
        return $this->query()->first();
    }

    /**
     * @return callable(Model): int
     */
    public function counter(?Closure $constraint): callable
    {
        $column = $this->pickColumn;

        if ($column === null) {
            return $this->hasMany()->counter($constraint);
        }

        $present = function (PaperQueryBuilder $query) use ($column, $constraint): void {
            $query->whereNotNull($column);

            if ($constraint !== null) {
                $constraint($query);
            }
        };

        $count = $this->hasMany()->counter($present);

        return fn (Model $parent): int => min(1, $count($parent));
    }

    /**
     * @param  Collection<int, Model>  $parents
     * @param  ?Closure(PaperQueryBuilder<TRelated>): mixed  $constraint
     */
    public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void
    {
        $parentKeyName = $this->parent->getKeyName();
        $parentKeys = $this->collectKeys($parents, $parentKeyName);

        if ($parentKeys === []) {
            foreach ($parents as $parent) {
                $parent->setRelation($relationName, null);
            }

            return;
        }

        $query = PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->foreignKey, $parentKeys);

        if ($constraint !== null) {
            $constraint($query);
        }

        $query = $this->picked($query);
        $firstByKey = [];

        foreach ($query->get() as $model) {
            $key = $this->keyOf($model, $this->foreignKey);

            if ($key !== null) {
                $firstByKey[$key] ??= $model;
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
     * @return PaperQueryBuilder<TRelated>
     */
    private function picked(PaperQueryBuilder $query): PaperQueryBuilder
    {
        if ($this->pickColumn === null) {
            return $query;
        }

        return $query->whereNotNull($this->pickColumn)
            ->reorder($this->pickColumn, $this->pickDirection)
            ->orderBy($this->relatedKeyName(), $this->pickDirection);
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
