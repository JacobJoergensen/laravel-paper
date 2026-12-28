<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Relations\HasOnePaper;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DatedPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;

beforeEach(function (): void {
    Post::resetPaperState();
    Author::resetPaperState();
});

afterEach(function (): void {
    Model::preventLazyLoading(false);
});

it('loads no parent for a missing foreign key, lazily or eagerly', function (): void {
    expect(Post::find('draft-post')->author)->toBeNull()
        ->and(Post::with('author')->find('draft-post')->author)->toBeNull();
});

it('loads no parent for an empty foreign key, lazily or eagerly', function (): void {
    PaperFake::fake(Post::class, ['orphan' => ['title' => 'Orphan', 'author_slug' => '']]);

    expect(Post::find('orphan')->author)->toBeNull()
        ->and(Post::with('author')->find('orphan')->author)->toBeNull();
});

it('queries a belongsTo relation, constrained to the record it points at', function (): void {
    $post = Post::find('hello-world');

    expect($post->author()->query()->first()?->slug)->toBe('john-doe')
        ->and($post->author()->query()->where('name', 'Jane Doe')->first())->toBeNull();
});

it('queries a belongsTo relation whose foreign key is missing as an empty set', function (): void {
    $post = Post::find('draft-post');

    expect($post->author()->query()->get())->toBeEmpty()
        ->and($post->author()->query()->count())->toBe(0);
});

it('queries a hasMany relation, scoped to its parent', function (): void {
    $author = Author::find('john-doe');

    expect($author->posts()->query()->pluck('slug')->all())->toBe(['hello-world'])
        ->and($author->posts()->query()->where('published', false)->get())->toBeEmpty();
});

it('picks the lowest slug for a hasOne when several records match, lazily or eagerly', function (): void {
    PaperFake::fake(Post::class, [
        'second' => ['title' => 'Second', 'author_slug' => 'john-doe'],
        'first' => ['title' => 'First', 'author_slug' => 'john-doe'],
    ]);

    expect(Author::find('john-doe')->firstPost?->slug)->toBe('first')
        ->and(Author::with('firstPost')->find('john-doe')->firstPost?->slug)->toBe('first');
});

it('eager loads null for a hasOne when no record matches', function (): void {
    expect(Author::with('firstPost')->find('jane-doe')->firstPost)->toBeNull();
});

it('picks the newest value with latestOfMany, lazily or eagerly', function (): void {
    PaperFake::fake(Post::class, [
        'a-old' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01'],
        'b-new' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01'],
        'c-mid' => ['author_slug' => 'john-doe', 'created_at' => '2024-02-01'],
    ]);

    expect(Author::find('john-doe')->latestPost?->slug)->toBe('b-new')
        ->and(Author::with('latestPost')->find('john-doe')->latestPost?->slug)->toBe('b-new');
});

it('picks the lowest value of the given column with oldestOfMany', function (): void {
    PaperFake::fake(Post::class, [
        'a-late' => ['author_slug' => 'john-doe', 'date' => '2024-05-01'],
        'b-early' => ['author_slug' => 'john-doe', 'date' => '2024-01-01'],
    ]);

    expect(Author::find('john-doe')->oldestPost?->slug)->toBe('b-early');
});

it('skips records without the column in latestOfMany, and has agrees', function (): void {
    PaperFake::fake(Post::class, [
        'dated' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01'],
        'undated' => ['author_slug' => 'jane-doe'],
    ]);

    expect(Author::find('jane-doe')->latestPost)->toBeNull()
        ->and(Author::has('latestPost')->pluck('slug')->all())->toBe(['john-doe']);
});

it('breaks a tie by slug in the same direction as latestOfMany', function (): void {
    PaperFake::fake(Post::class, [
        'a-tie' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01'],
        'b-tie' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01'],
    ]);

    expect(Author::find('john-doe')->latestPost?->slug)->toBe('b-tie');
});

it('keeps the latestOfMany pick when an eager-load constraint reorders', function (): void {
    PaperFake::fake(Post::class, [
        'a-new' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01', 'title' => 'Zebra'],
        'b-old' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01', 'title' => 'Apple'],
    ]);

    $byTitle = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->reorder('title');
    $author = Author::with(['latestPost' => $byTitle])->find('john-doe');

    expect($author->latestPost?->slug)->toBe('a-new');
});

it('defaults latestOfMany to the created-at column of a model with timestamps', function (): void {
    PaperFake::fake(DatedPost::class, [
        'a-old' => ['author_slug' => 'john-doe', 'date' => '2024-01-01'],
        'b-new' => ['author_slug' => 'john-doe', 'date' => '2024-03-01'],
    ]);

    expect(Author::find('john-doe')->latestDatedPost?->slug)->toBe('b-new');
});

it('requires a column for latestOfMany when the related model has no timestamps', function (): void {
    expect(fn () => new Author()->firstPost()->latestOfMany())
        ->toThrow(InvalidArgumentException::class, 'does not use timestamps');
});

it('counts a relation picked with latestOfMany as at most one', function (): void {
    PaperFake::fake(Post::class, [
        'a' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01'],
        'b' => ['author_slug' => 'john-doe', 'created_at' => '2024-02-01'],
        'c' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01'],
    ]);

    expect(Author::withCount('latestPost')->find('john-doe')->latest_post_count)->toBe(1);
});

it('loads null when the latestOfMany pick fails an eager-load constraint', function (): void {
    PaperFake::fake(Post::class, [
        'a-published' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01', 'published' => true],
        'b-draft' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01', 'published' => false],
    ]);

    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $author = Author::with(['latestPost' => $published])->find('john-doe');

    expect($author->latestPost)->toBeNull();
});

it('excludes a parent from whereHas when its latestOfMany pick fails the constraint', function (): void {
    PaperFake::fake(Post::class, [
        'a-published' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01', 'published' => true],
        'b-draft' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01', 'published' => false],
    ]);

    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);

    expect(Author::whereHas('latestPost', $published)->get())->toBeEmpty();
});

it('finds nothing when the latestOfMany query is constrained to records other than the pick', function (): void {
    PaperFake::fake(Post::class, [
        'a-published' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01', 'published' => true],
        'b-draft' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01', 'published' => false],
    ]);

    $query = Author::find('john-doe')->latestPost()->query();

    expect($query->where('published', true)->first())->toBeNull();
});

it('picks among the records the ofMany closure allows', function (): void {
    PaperFake::fake(Post::class, [
        'a-published' => ['author_slug' => 'john-doe', 'created_at' => '2024-01-01', 'published' => true],
        'b-draft' => ['author_slug' => 'john-doe', 'created_at' => '2024-03-01', 'published' => false],
    ]);

    expect(Author::find('john-doe')->latestPublishedPost?->slug)->toBe('a-published');
});

it('picks text with ofMany from the order orderBy puts it in', function (): void {
    PaperFake::fake(Post::class, [
        'a' => ['author_slug' => 'john-doe', 'title' => 'Zebra'],
        'b' => ['author_slug' => 'john-doe', 'title' => 'apple'],
    ]);

    $relation = Author::find('john-doe')->firstPost();
    $picked = $relation->ofMany('title', 'max')->getResults();

    expect($picked?->slug)->toBe('a');
});

it('breaks a tie in ofMany by the next column, in the direction that column asks for', function (): void {
    PaperFake::fake(Post::class, [
        'a-early' => ['author_slug' => 'john-doe', 'order' => 2, 'date' => '2024-01-01'],
        'b-late' => ['author_slug' => 'john-doe', 'order' => 2, 'date' => '2024-03-01'],
        'c-low' => ['author_slug' => 'john-doe', 'order' => 1, 'date' => '2023-01-01'],
    ]);

    $relation = Author::find('john-doe')->firstPost()->ofMany(['order' => 'max', 'date' => 'min']);

    expect($relation->getResults()?->slug)->toBe('a-early');
});

it('picks the newest value when a global scope on the related model shuffles it', function (): void {
    $shuffled = new class extends Post
    {
        protected static function booted(): void
        {
            self::addGlobalScope('shuffled', fn (PaperQueryBuilder $query) => $query->inRandomOrder());
        }
    };

    $posts = [];

    foreach (range(10, 29) as $day) {
        $posts["day-$day"] = ['author_slug' => 'john-doe', 'created_at' => "2024-02-$day"];
    }

    PaperFake::fake($shuffled::class, $posts);

    $relation = new HasOnePaper(Author::find('john-doe'), $shuffled::class, 'author_slug');
    $newest = $relation->latestOfMany('created_at')->getResults();

    expect($newest?->slug)->toBe('day-29');
});

it('rejects a limit in the ofMany closure', function (): void {
    $limited = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->limit(1);
    $relation = Author::find('john-doe')->firstPost()->ofMany(['created_at' => 'max'], $limited);

    expect(fn (): mixed => $relation->getResults())
        ->toThrow(InvalidArgumentException::class, 'sets a limit or offset');
});

it('applies an eager-load constraint before picking on a hasOne without ofMany', function (): void {
    PaperFake::fake(Post::class, [
        'a-draft' => ['author_slug' => 'john-doe', 'published' => false],
        'b-published' => ['author_slug' => 'john-doe', 'published' => true],
    ]);

    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $author = Author::with(['firstPost' => $published])->find('john-doe');

    expect($author->firstPost?->slug)->toBe('b-published');
});

it('rejects an aggregate other than max or min in ofMany', function (): void {
    expect(fn () => new Author()->firstPost()->ofMany('date', 'sum'))
        ->toThrow(InvalidArgumentException::class, "Aggregate 'sum' is not supported");
});

it('resolves a belongsTo on property access and holds on to the result', function (): void {
    $post = Post::find('hello-world');

    expect($post->author?->slug)->toBe('john-doe')
        ->and($post->author)->toBe($post->author);
});

it('resolves a hasMany on property access', function (): void {
    $author = Author::find('john-doe');

    expect($author->posts->pluck('slug')->all())->toBe(['hello-world']);
});

it('throws when a record from a list lazy loads while lazy loading is prevented', function (Closure $list): void {
    Model::preventLazyLoading();

    $post = $list();

    expect(fn (): ?Author => $post->author)->toThrow(LazyLoadingViolationException::class);
})->with([
    'get' => fn (): Post => Post::all()->firstOrFail(),
    'lazy' => fn (): Post => Post::lazy()->collect()->firstOrFail(),
]);

it('lets a single record lazy load while lazy loading is prevented', function (Closure $single): void {
    Model::preventLazyLoading();

    expect($single()->author?->slug)->toBe('john-doe');
})->with([
    'get' => fn (): Post => Post::where('slug', 'hello-world')->get()->firstOrFail(),
    'lazy' => fn (): Post => Post::where('slug', 'hello-world')->sole(),
]);

it('returns no hasMany records for a model without a slug', function (): void {
    expect(new Author()->posts()->getResults())->toBeEmpty();
});
