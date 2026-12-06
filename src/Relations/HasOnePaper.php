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
 *
 * @extends PaperRelation<TRelated>
 */
final readonly class HasOnePaper extends PaperRelation
{
    /**
     * @return PaperQueryBuilder<TRelated>
     */
    public function query(): PaperQueryBuilder
    {
        return $this->hasMany()->query();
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
        return $this->hasMany()->counter($constraint);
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
     * @return HasManyPaper<TRelated>
     */
    private function hasMany(): HasManyPaper
    {
        return new HasManyPaper($this->parent, $this->relatedClass, $this->foreignKey);
    }
}
