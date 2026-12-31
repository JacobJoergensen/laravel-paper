<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Relations;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;

/**
 * @template TRelated of Model&PaperModel
 */
abstract readonly class PaperRelation
{
    /**
     * @param  class-string<TRelated>  $relatedClass
     */
    public function __construct(
        public Model $parent,
        public string $relatedClass,
        public string $foreignKey,
    ) {
        if ($parent instanceof PaperModel) {
            $parent->guardPaperSource();
        }
    }

    /**
     * @return PaperQueryBuilder<TRelated>
     */
    abstract public function query(): PaperQueryBuilder;

    /**
     * @return Collection<int, TRelated>|TRelated|null
     */
    abstract public function getResults(): null|Collection|Model;

    /**
     * @param  Collection<int, Model>  $parents
     * @param  ?Closure(PaperQueryBuilder<TRelated>): mixed  $constraint
     */
    abstract public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void;

    /**
     * @param  ?Closure(PaperQueryBuilder<TRelated>): mixed  $constraint
     * @return callable(Model): list<mixed>
     */
    abstract public function valueResolver(?string $column, ?Closure $constraint): callable;

    /**
     * @internal
     *
     * @param  Collection<int, Model>  $parents
     * @return list<int|string>
     */
    protected function collectKeys(Collection $parents, string $column): array
    {
        $keys = [];

        foreach ($parents as $parent) {
            $key = $this->keyOf($parent, $column);

            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    protected function keyOf(Model $model, string $column): null|int|string
    {
        $value = $model->getAttribute($column);

        return is_string($value) || is_int($value) ? $value : null;
    }

    /**
     * @internal
     *
     * @return ?list<int|string>
     */
    protected function slugList(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $slugs = [];

        foreach ($value as $slug) {
            if (! is_string($slug) && ! is_int($slug)) {
                return null;
            }

            $slugs[$slug] = true;
        }

        return array_keys($slugs);
    }

    /**
     * @internal
     *
     * @param  Collection<int, TRelated>  $models
     * @return array<int|string, TRelated>
     */
    protected function keyed(Collection $models): array
    {
        $relatedKey = $this->relatedKeyName();
        $keyed = [];

        foreach ($models as $model) {
            $key = $this->keyOf($model, $relatedKey);

            if ($key !== null) {
                $keyed[$key] = $model;
            }
        }

        return $keyed;
    }

    /**
     * @internal
     *
     * @param  PaperQueryBuilder<TRelated>  $query
     * @return array<int|string, mixed>
     */
    protected function valuesByRelatedKey(PaperQueryBuilder $query, ?string $column): array
    {
        $relatedKey = $this->relatedKeyName();
        $values = [];

        foreach ($query->columnRows([$relatedKey, $column ?? $relatedKey]) as [$key, $value]) {
            if (is_string($key) || is_int($key)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * @internal
     *
     * @param  array<int|string, list<mixed>>  $values
     * @return callable(Model): list<mixed>
     */
    protected function resolverByParent(array $values): callable
    {
        return function (Model $parent) use ($values): array {
            $key = $this->keyOf($parent, $parent->getKeyName());

            return $key === null ? [] : ($values[$key] ?? []);
        };
    }

    /**
     * @internal
     *
     * @param  Collection<int, Model>  $parents
     * @param  array<int|string, list<TRelated>>  $grouped
     */
    protected function assignGrouped(Collection $parents, string $relationName, array $grouped): void
    {
        $parentKeyName = $this->parent->getKeyName();
        $relatedModel = $this->relatedModel();

        foreach ($parents as $parent) {
            $key = $this->keyOf($parent, $parentKeyName);
            $related = $key === null ? [] : ($grouped[$key] ?? []);

            $parent->setRelation($relationName, $relatedModel->newCollection($related));
        }
    }

    /**
     * @internal
     */
    protected function relatedKeyName(): string
    {
        return $this->relatedModel()->getKeyName();
    }

    /**
     * @internal
     *
     * @return TRelated
     */
    protected function relatedModel(): Model
    {
        $relatedClass = $this->relatedClass;

        return new $relatedClass;
    }
}
