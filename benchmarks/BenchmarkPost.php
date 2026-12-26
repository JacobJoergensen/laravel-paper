<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Benchmarks;

use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Relations\BelongsToManyPaper;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;

#[Driver('markdown')]
#[ContentPath('benchmarks/.fixtures/posts')]
final class BenchmarkPost extends PaperModel
{
    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['tags' => 'array'];
    }

    /**
     * @return BelongsToPaper<BenchmarkAuthor>
     */
    public function author(): BelongsToPaper
    {
        return $this->belongsToPaper(BenchmarkAuthor::class, 'author_slug');
    }

    /**
     * @return BelongsToManyPaper<BenchmarkTopic>
     */
    public function topics(): BelongsToManyPaper
    {
        return $this->belongsToManyPaper(BenchmarkTopic::class, 'topic_slugs');
    }
}
