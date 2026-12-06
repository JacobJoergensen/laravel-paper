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
final readonly class BelongsToPaper extends PaperRelation
{
    public function query(): PaperQueryBuilder
    {
        $key = $this->keyOf($this->parent, $this->foreignKey);
        $keys = $key === null ? [] : [$key];

        return PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->relatedKeyName(), $keys);
    }

    /**
     * @return ?TRelated
     */
    public function getResults(): ?Model
    {
        return $this->query()->first();
    }

    public function counter(?Closure $constraint): callable
    {
        $query = PaperQueryBuilder::forModel($this->relatedClass);

        if ($constraint !== null) {
            $constraint($query);
        }

        $existing = $this->existingKeys($query);

        return function (Model $parent) use ($existing): int {
            $key = $this->keyOf($parent, $this->foreignKey);

            return $key !== null && isset($existing[$key]) ? 1 : 0;
        };
    }

    public function eagerLoad(Collection $parents, string $relationName, ?Closure $constraint): void
    {
        $keys = $this->collectKeys($parents, $this->foreignKey);

        if ($keys === []) {
            foreach ($parents as $parent) {
                $parent->setRelation($relationName, null);
            }

            return;
        }

        $query = PaperQueryBuilder::forModel($this->relatedClass)->whereIn($this->relatedKeyName(), $keys);

        if ($constraint !== null) {
            $constraint($query);
        }

        $byKey = $this->keyed($query->get());

        foreach ($parents as $parent) {
            $key = $this->keyOf($parent, $this->foreignKey);
            $related = $key === null ? null : ($byKey[$key] ?? null);

            $parent->setRelation($relationName, $related);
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

        if ($value === null || $value === '') {
            return [];
        }

        if (! is_string($value) && ! is_int($value)) {
            throw InvalidSlugException::notASlug(
                $this->foreignKey,
                $parent::class,
                (string) $this->keyOf($parent, $parent->getKeyName()),
            );
        }

        return [$value];
    }
}
