<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures;

use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaper;
use JacobJoergensen\LaravelPaper\Relations\HasOnePaper;

#[Driver('json')]
#[ContentPath('tests/content/authors')]
final class Author extends PaperModel
{
    /**
     * @return HasManyPaper<Post>
     */
    public function posts(): HasManyPaper
    {
        return $this->hasManyPaper(Post::class);
    }

    /**
     * @return HasOnePaper<Post>
     */
    public function firstPost(): HasOnePaper
    {
        return $this->hasOnePaper(Post::class);
    }

    /**
     * @return HasOnePaper<Post>
     */
    public function latestPost(): HasOnePaper
    {
        return $this->hasOnePaper(Post::class)->latestOfMany('created_at');
    }

    /**
     * @return HasOnePaper<Post>
     */
    public function latestPublishedPost(): HasOnePaper
    {
        $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);

        return $this->hasOnePaper(Post::class)->ofMany(['created_at' => 'max'], $published);
    }

    /**
     * @return HasOnePaper<DatedPost>
     */
    public function latestDatedPost(): HasOnePaper
    {
        return $this->hasOnePaper(DatedPost::class)->latestOfMany();
    }

    /**
     * @return HasOnePaper<Post>
     */
    public function oldestPost(): HasOnePaper
    {
        return $this->hasOnePaper(Post::class)->oldestOfMany('date');
    }
}
