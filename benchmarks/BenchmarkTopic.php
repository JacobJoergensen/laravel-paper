<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Benchmarks;

use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaperByList;

#[Driver('markdown')]
#[ContentPath('benchmarks/.fixtures/topics')]
final class BenchmarkTopic extends PaperModel
{
    /**
     * @return HasManyPaperByList<BenchmarkPost>
     */
    public function posts(): HasManyPaperByList
    {
        return $this->hasManyPaperByList(BenchmarkPost::class, 'topic_slugs');
    }
}
