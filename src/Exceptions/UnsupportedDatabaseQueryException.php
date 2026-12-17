<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Exceptions;

use BadMethodCallException;

final class UnsupportedDatabaseQueryException extends BadMethodCallException implements PaperException
{
    /**
     * @param  class-string  $model
     */
    public static function forModel(string $model): self
    {
        return new self(sprintf(
            '%s has no database query builder. A Paper record is a file, not a table row, so use %s::query() instead.',
            $model,
            class_basename($model),
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function forColumns(string $model): self
    {
        return new self(sprintf(
            '%s cannot load a subset of columns. A Paper record is a whole file, so it always loads every column.',
            $model,
        ));
    }

    /**
     * @param  class-string  $model
     */
    public static function forMethod(string $model, string $method): self
    {
        return new self(sprintf(
            '%s::%s() needs a database connection. A SQL transaction or lock does not cover a Paper file write, so use save() or delete() instead.',
            $model,
            $method,
        ));
    }
}
