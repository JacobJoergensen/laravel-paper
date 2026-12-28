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
final readonly class HasManyPaper extends PaperRelation
{
    public function query(): PaperQueryBuilder
    {
        $key = $this->keyOf($this->parent, $this->parent->getKeyName());
        $keys = $key === null ? [] : [$key];

        return PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->foreignKey, $keys);
    }

    /**
     * @return Collection<int, TRelated>
     */
    public function getResults(): Collection
    {
        return $this->query()->get();
    }

    public function valueResolver(?string $column, ?Closure $constraint): callable
    {
        $query = PaperQueryBuilder::forModel($this->relatedClass);

        if ($constraint !== null) {
            $constraint($query);
        }

        $values = [];

        foreach ($query->columnRows([$this->foreignKey, $column ?? $this->foreignKey]) as [$key, $value]) {
            if (is_string($key) || is_int($key)) {
                $values[$key][] = $value;
            }
        }

        return $this->resolverByParent($values);
    }

    public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void
    {
        $parentKeys = $this->collectKeys($parents, $this->parent->getKeyName());
        $grouped = [];

        if ($parentKeys !== []) {
            $query = PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->foreignKey, $parentKeys);

            if ($constraint !== null) {
                $constraint($query);
            }

            foreach ($query->get() as $model) {
                $key = $this->keyOf($model, $this->foreignKey);

                if ($key !== null) {
                    $grouped[$key][] = $model;
                }
            }
        }

        $this->assignGrouped($parents, $relationName, $grouped);
    }
}
