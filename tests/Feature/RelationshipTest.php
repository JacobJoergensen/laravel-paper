<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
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
