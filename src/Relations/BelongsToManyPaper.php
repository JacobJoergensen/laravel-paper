<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Relations;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidSlugException;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;

/**
 * @template TRelated of Model&PaperModel
 *
 * @extends PaperRelation<TRelated>
 */
final readonly class BelongsToManyPaper extends PaperRelation
{
    public function query(): PaperQueryBuilder
    {
        $slugs = $this->referencedKeys($this->parent);

        return PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->relatedKeyName(), $slugs);
    }

    /**
     * @return Collection<int, TRelated>
     */
    public function getResults(): Collection
    {
        $related = $this->keyed($this->query()->get());
        $ordered = $this->inListOrder($this->referencedKeys($this->parent), $related);

        return $this->relatedModel()->newCollection($ordered);
    }

    public function valueResolver(?string $column, ?Closure $constraint): callable
    {
        $query = PaperQueryBuilder::forModel($this->relatedClass);

        if ($constraint !== null) {
            $constraint($query);
        }

        $related = $this->valuesByRelatedKey($query, $column);

        return function (Model $parent) use ($related): array {
            $values = [];

            foreach ($this->referencedKeys($parent) as $slug) {
                if (array_key_exists($slug, $related)) {
                    $values[] = $related[$slug];
                }
            }

            return $values;
        };
    }

    public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void
    {
        $slugs = [];
        $keysByParent = [];

        foreach ($parents as $index => $parent) {
            $keysByParent[$index] = $this->referencedKeys($parent);

            foreach ($keysByParent[$index] as $slug) {
                $slugs[$slug] = true;
            }
        }

        $related = [];

        if ($slugs !== []) {
            $query = PaperQueryBuilder::forModel($this->relatedClass)
                ->whereIn($this->relatedKeyName(), array_keys($slugs));

            if ($constraint !== null) {
                $constraint($query);
            }

            $related = $this->keyed($query->get());
        }

        $relatedModel = $this->relatedModel();

        foreach ($parents as $index => $parent) {
            $ordered = $this->inListOrder($keysByParent[$index], $related);

            $parent->setRelation($relationName, $relatedModel->newCollection($ordered));
        }
    }

    /**
     * @internal
     *
     * @return list<int|string>
     */
    public function referencedKeys(Model $parent): array
    {
        $value = $parent->getAttribute($this->foreignKey);

        return $this->slugList($value) ?? throw InvalidSlugException::notAList(
            $this->foreignKey,
            $parent::class,
            (string) $this->keyOf($parent, $parent->getKeyName()),
        );
    }

    /**
     * @param  list<int|string>  $keys
     * @param  array<int|string, TRelated>  $related
     * @return list<TRelated>
     */
    private function inListOrder(array $keys, array $related): array
    {
        $ordered = [];

        foreach ($keys as $slug) {
            if (isset($related[$slug])) {
                $ordered[] = $related[$slug];
            }
        }

        return $ordered;
    }
}
