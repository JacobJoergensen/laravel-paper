<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Exceptions;

use InvalidArgumentException;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel as PaperModelContract;
use JacobJoergensen\LaravelPaper\Paper;
use JacobJoergensen\LaravelPaper\PaperModel;

final class InvalidModelException extends InvalidArgumentException implements PaperException
{
    public static function missingContract(string $model): self
    {
        return new self(
            "$model is not a Paper model. Extend ".PaperModel::class.', or use the '.Paper::class
            .' trait and implement '.PaperModelContract::class.'.'
        );
    }
}
