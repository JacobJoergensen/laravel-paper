<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Relations\HasOnePaper;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\PostStatus;

beforeEach(function (): void {
    $post = new class extends Post
    {
        protected function casts(): array
        {
            return ['status' => PostStatus::class];
        }
    };

    $this->post = $post::class;

    PaperFake::fake($this->post, [
        'a' => ['author_slug' => 'john-doe', 'status' => 'draft'],
        'b' => ['author_slug' => 'john-doe', 'status' => 'published'],
        'c' => ['author_slug' => 'john-doe', 'status' => 'archived'],
    ]);
});

it('returns the lowest and highest stored value of an enum column', function (): void {
    expect($this->post::min('status'))->toBe('archived')
        ->and($this->post::max('status'))->toBe('published');
});

it('picks a record by the stored value of an enum column with ofMany', function (): void {
    $relation = new HasOnePaper(Author::find('john-doe'), $this->post, 'author_slug');
    $picked = $relation->ofMany('status', 'max')->getResults();

    expect($picked?->slug)->toBe('b');
});

it('orders an enum column by its stored value', function (): void {
    $slugs = $this->post::orderBy('status')->pluck('slug');

    expect($slugs->all())->toBe(['c', 'a', 'b']);
});

it('filters an enum column by its stored value or by its case', function (): void {
    $slugs = fn (PaperQueryBuilder $query): array => $query->pluck('slug')->all();

    expect($slugs($this->post::where('status', 'published')))->toBe(['b'])
        ->and($slugs($this->post::where('status', PostStatus::Published)))->toBe(['b'])
        ->and($slugs($this->post::where(['status' => PostStatus::Published])))->toBe(['b'])
        ->and($slugs($this->post::whereIn('status', ['draft', PostStatus::Archived])))->toBe(['a', 'c']);
});
