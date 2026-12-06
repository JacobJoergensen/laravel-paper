<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Topic;

beforeEach(function (): void {
    Post::resetPaperState();
    Author::resetPaperState();
});

it('filters parents by whether a hasMany relation exists', function (): void {
    expect(Author::has('posts')->get()->pluck('slug')->all())->toBe(['john-doe'])
        ->and(Author::doesntHave('posts')->get()->pluck('slug')->all())->toBe(['jane-doe']);
});

it('filters a belongsTo relation with has', function (): void {
    expect(Post::has('author')->get()->pluck('slug')->all())->toBe(['hello-world']);
});

it('constrains the relation with whereHas and whereRelation', function (): void {
    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $drafts = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', false);

    expect(Author::whereHas('posts', $published)->get()->pluck('slug')->all())->toBe(['john-doe'])
        ->and(Author::whereHas('posts', $drafts)->get())->toBeEmpty()
        ->and(Post::whereRelation('author', 'name', 'John Doe')->get()->pluck('slug')->all())->toBe(['hello-world'])
        ->and(Post::whereRelation('author', 'name', 'Jane Doe')->get())->toBeEmpty();
});

it('keeps only parents with a match and loads only the matching records with withWhereHas', function (): void {
    PaperFake::fake(Post::class, [
        'live' => ['author_slug' => 'john-doe', 'published' => true],
        'draft' => ['author_slug' => 'john-doe', 'published' => false],
        'other' => ['author_slug' => 'jane-doe', 'published' => false],
    ]);

    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $authors = Author::withWhereHas('posts', $published)->get();

    expect($authors->pluck('slug')->all())->toBe(['john-doe'])
        ->and($authors->first()->posts->pluck('slug')->all())->toBe(['live']);
});

it('eager loads the relation with withWhereHas and no constraint', function (): void {
    $author = Author::withWhereHas('posts')->first();

    expect($author->relationLoaded('posts'))->toBeTrue();
});

it('keeps parents whose related records all fail the constraint with whereDoesntHave', function (): void {
    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $drafts = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', false);

    expect(Author::whereDoesntHave('posts', $published)->get()->pluck('slug')->all())->toBe(['jane-doe'])
        ->and(Author::whereDoesntHave('posts', $drafts)->get()->pluck('slug')->all())->toBe(['jane-doe', 'john-doe']);
});

it('rejects a relation constraint that limits the results, since it would span every parent', function (): void {
    $limited = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->limit(1);

    Author::whereHas('posts', $limited)->get();
})->throws(InvalidArgumentException::class, 'sets a limit or offset');

it('honors a count constraint', function (): void {
    expect(Author::has('posts', '>=', 2)->get())->toHaveCount(0)
        ->and(Author::has('posts', '>=', 1)->get()->pluck('slug')->all())->toBe(['john-doe']);
});

it('ors each relation filter onto an existing condition', function (): void {
    $published = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', true);
    $slugs = fn (PaperQueryBuilder $query): array => $query->get()->pluck('slug')->all();
    $both = ['jane-doe', 'john-doe'];

    expect($slugs(Author::where('slug', 'jane-doe')->orHas('posts')))->toBe($both)
        ->and($slugs(Author::where('slug', 'john-doe')->orDoesntHave('posts')))->toBe($both)
        ->and($slugs(Author::where('slug', 'jane-doe')->orWhereHas('posts', $published)))->toBe($both)
        ->and($slugs(Author::where('slug', 'john-doe')->orWhereDoesntHave('posts', $published)))->toBe($both)
        ->and($slugs(Post::where('slug', 'second-post')->orWhereRelation('author', 'name', 'John Doe')))
        ->toBe(['hello-world', 'second-post']);
});

it('filters through a dot-nested relation, constraining the last one', function (): void {
    PaperFake::fake(Topic::class, [
        'php' => ['topic_slugs' => ['laravel']],
        'laravel' => ['topic_slugs' => ['pest']],
        'pest' => ['topic_slugs' => []],
    ]);

    $pest = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('slug', 'pest');
    $php = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('slug', 'php');

    expect(Topic::whereHas('links.links', $pest)->get()->pluck('slug')->all())->toBe(['php'])
        ->and(Topic::whereHas('links.links', $php)->get())->toBeEmpty();
});

it('applies the count to the last relation of a dot-nested path', function (): void {
    PaperFake::fake(Topic::class, [
        'php' => ['topic_slugs' => ['laravel']],
        'laravel' => ['topic_slugs' => ['pest', 'php']],
        'pest' => ['topic_slugs' => ['php']],
    ]);

    expect(Topic::has('links.links', '>=', 2)->get()->pluck('slug')->all())->toBe(['php']);
});

it('excludes parents that have any nested match with doesntHave on a dot-nested path', function (): void {
    PaperFake::fake(Topic::class, [
        'php' => ['topic_slugs' => ['laravel']],
        'laravel' => ['topic_slugs' => ['pest']],
        'pest' => ['topic_slugs' => []],
    ]);

    expect(Topic::doesntHave('links.links')->get()->pluck('slug')->all())->toBe(['laravel', 'pest']);
});

it('rejects an unknown relation before the query runs', function (string $relation): void {
    expect(fn () => Author::where('slug', 'nobody')->has($relation))->toThrow(BadMethodCallException::class, 'does not exist');
})->with(['missing', 'posts.missing']);

it('rejects an unsupported count operator', function (): void {
    expect(fn () => Author::has('posts', '=>'))->toThrow(InvalidArgumentException::class, 'Unsupported where operator');
});

it('narrows the related query with a constraint passed to has and doesntHave', function (): void {
    $other = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('name', 'Jane Doe');

    expect(Post::has('author', '>=', 1, 'and', $other)->get())->toBeEmpty()
        ->and(Post::doesntHave('author', 'and', $other)->get()->pluck('slug')->all())
        ->toBe(['draft-post', 'hello-world', 'second-post']);
});
