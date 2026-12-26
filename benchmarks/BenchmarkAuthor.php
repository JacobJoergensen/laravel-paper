<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Benchmarks;

use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaper;

#[Driver('markdown')]
#[ContentPath('benchmarks/.fixtures/authors')]
final class BenchmarkAuthor extends PaperModel
{
    /**
     * @return HasManyPaper<BenchmarkPost>
     */
    public function posts(): HasManyPaper
    {
        return $this->hasManyPaper(BenchmarkPost::class, 'author_slug');
    }
}
