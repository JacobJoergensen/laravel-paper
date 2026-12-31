<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\File;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Exceptions\ContentPathNotFoundException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidSlugException;
use JacobJoergensen\LaravelPaper\Exceptions\UnsupportedDatabaseQueryException;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Draft;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Page;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;

beforeEach(function (): void {
    Post::resetPaperState();
});

it('finds a record by its slug', function (): void {
    $post = Post::find('hello-world');

    expect($post)->not->toBeNull()
        ->and($post->slug)->toBe('hello-world')
        ->and($post->title)->toBe('Hello World')
        ->and($post->published)->toBeTrue();
});

it('returns null for non-existent slug', function (): void {
    $post = Post::find('does-not-exist');

    expect($post)->toBeNull();
});

it('discovers files across every driver extension', function (): void {
    $post = Post::find('draft-post');

    expect($post)->not->toBeNull()
        ->and($post->slug)->toBe('draft-post');
});

it('finds a record by slug among those the query matches, or throws', function (): void {
    $published = Post::where('published', true);
    $post = $published->findOrFail('hello-world');

    expect($post->title)->toBe('Hello World')
        ->and(fn () => $published->findOrFail('draft-post'))->toThrow(ModelNotFoundException::class, 'draft-post');
});

it('finds many posts by slug in the order given, omitting missing and duplicate ids', function (): void {
    $posts = Post::findMany(['second-post', 'does-not-exist', 'hello-world', 'second-post']);

    expect($posts->pluck('slug')->toArray())->toBe(['second-post', 'hello-world']);
});

it('finds many posts from a collection of slugs, skipping null', function (): void {
    $posts = Post::findMany(collect(['hello-world', null]));

    expect($posts->pluck('slug')->toArray())->toBe(['hello-world']);
});

it('finds nothing for a null slug, like Eloquent', function (): void {
    expect(Post::find(null))->toBeNull()
        ->and(Post::query()->find(null))->toBeNull()
        ->and(fn (): Post => Post::findOrFail(null))->toThrow(ModelNotFoundException::class)
        ->and(fn (): Post => Post::query()->findOrFail(null))->toThrow(ModelNotFoundException::class);
});

it('resolves slugs case-sensitively, so find and where agree', function (): void {
    expect(Post::find('HELLO-WORLD'))->toBeNull()
        ->and(Post::where('slug', 'HELLO-WORLD')->first())->toBeNull()
        ->and(Post::find('hello-world')?->slug)->toBe(Post::where('slug', 'hello-world')->first()?->slug);
});

it('keeps an or condition next to a slug filter', function (): void {
    $slugs = Post::where('slug', 'hello-world')->orWhere('slug', 'second-post')->pluck('slug');

    expect($slugs->all())->toBe(['hello-world', 'second-post']);
});

it('finds a file added outside the app on the next request when watching', function (bool|string $watch): void {
    config(['paper.watch' => $watch]);
    $this->app->forgetInstance(PaperManifest::class);

    $path = base_path('tests/content/posts/added-outside.md');

    Post::all();
    File::put($path, "---\ntitle: Added outside\n---\n");

    try {
        $this->app->forgetScopedInstances();

        $found = Post::find('added-outside');
        $filtered = Post::where('slug', 'added-outside')->first();

        expect($found?->title)->toBe('Added outside')
            ->and($filtered?->title)->toBe('Added outside');
    } finally {
        File::delete($path);
    }
})->with([true, '1', 'on']);

it('excludes null fields from comparison operators', function (): void {
    expect(Post::where('author_slug', 0)->count())->toBe(0)
        ->and(Post::where('author_slug', '!=', 0)->count())->toBe(1)
        ->and(Post::where('author_slug', '<', 'mmm')->count())->toBe(1);
});

it('returns every record from all', function (): void {
    $posts = Post::all();

    expect($posts)->toHaveCount(3);
});

it('returns only the records that match a where', function (): void {
    $posts = Post::where('published', true)->get();

    expect($posts->pluck('slug')->toArray())->toBe(['hello-world', 'second-post']);
});

it('filters on a column whose name matches a php function', function (): void {
    $posts = Post::where('date', '>', '2024-01-18')->get();

    expect($posts->pluck('slug')->toArray())->toBe(['draft-post', 'second-post']);
});

it('groups conditions passed as a closure', function (): void {
    $posts = Post::where(function (PaperQueryBuilder $query): void {
        $query->where('order', 1)->orWhere('order', 2);
    })
        ->where('published', true)
        ->get();

    expect($posts->pluck('slug')->toArray())->toBe(['hello-world', 'second-post']);
});

it('ignores a closure that adds no conditions instead of matching every record in orWhere', function (): void {
    $nothing = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->when(false, fn ($query) => $query);

    expect(Post::where('slug', 'hello-world')->orWhere($nothing)->pluck('slug')->all())->toBe(['hello-world']);
});

it('treats the first orderBy as primary and later ones as tiebreakers', function (): void {
    $posts = Post::query()->orderBy('published')->orderBy('date')->get();

    expect($posts->pluck('slug')->toArray())->toBe(['draft-post', 'hello-world', 'second-post']);
});

it('orders text by its numbers and letters instead of its bytes', function (string $direction, array $expected): void {
    PaperFake::fake(Post::class, [
        'a' => ['title' => 'Zebra'],
        'b' => ['title' => 'chapter 10'],
        'c' => ['title' => 'apple'],
        'd' => ['title' => 'Chapter 2'],
        'e' => ['title' => 7],
    ]);

    $query = Post::orderBy('title', $direction);
    $plucked = $query->pluck('title');
    $loaded = $query->get()->pluck('title');

    expect($plucked->all())->toBe($expected)
        ->and($loaded->all())->toBe($expected);
})->with([
    'ascending' => ['asc', [7, 'apple', 'Chapter 2', 'chapter 10', 'Zebra']],
    'descending' => ['desc', ['Zebra', 'chapter 10', 'Chapter 2', 'apple', 7]],
]);

it('orders the same titles the same way whichever files hold them', function (): void {
    $order = function (array $titles): array {
        $records = array_map(fn (string $title): array => ['title' => $title], $titles);
        PaperFake::fake(Post::class, $records);

        return Post::orderBy('title')->pluck('title')->all();
    };

    expect($order(['10', '9', '10a']))->toBe(['9', '10', '10a'])
        ->and($order(['10a', '10', '9']))->toBe(['9', '10', '10a'])
        ->and($order(['9', '10a', '10']))->toBe(['9', '10', '10a'])
        ->and($order(['apple', 'Apple']))->toBe(['Apple', 'apple'])
        ->and($order(['Apple', 'apple']))->toBe(['Apple', 'apple']);
});

it('orders numbers by value when some records hold text or nothing', function (): void {
    PaperFake::fake(Post::class, [
        'a' => ['price' => '1.5'],
        'b' => ['price' => 'n/a'],
        'c' => ['price' => '1.25'],
        'd' => ['price' => ''],
        'e' => ['price' => '-5'],
        'f' => ['price' => '-3'],
    ]);

    $prices = Post::orderBy('price')->pluck('price');

    expect($prices->all())->toBe(['', '-5', '-3', '1.25', '1.5', 'n/a']);
});

it('drops a random order with reorder', function (): void {
    PaperFake::fake(Post::class, [
        'a' => [],
        'b' => [],
        'c' => [],
        'd' => [],
        'e' => [],
        'f' => [],
        'g' => [],
    ]);

    $slugs = Post::inRandomOrder()->reorder()->pluck('slug')->all();

    expect($slugs)->toBe(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
});

it('orders records without the column below zero and negative values', function (): void {
    PaperFake::fake(Post::class, ['none' => [], 'zero' => ['order' => 0], 'minus' => ['order' => -5]]);

    $slugs = Post::orderByDesc('order')->pluck('slug');

    expect($slugs->all())->toBe(['zero', 'minus', 'none']);
});

it('orders by the column given to reorder instead of earlier orders', function (Closure $reordered, array $expected): void {
    $slugs = $reordered(Post::orderByDesc('title'))->pluck('slug')->all();

    expect($slugs)->toBe($expected);
})->with([
    'reorder' => [
        fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->reorder('order'),
        ['hello-world', 'second-post', 'draft-post'],
    ],
    'reorderDesc' => [
        fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->reorderDesc('order'),
        ['draft-post', 'second-post', 'hello-world'],
    ],
]);

it('returns one model per slug when the same slug exists under multiple extensions', function (): void {
    $duplicate = base_path('tests/content/posts/hello-world.markdown');
    File::put($duplicate, File::get(base_path('tests/content/posts/hello-world.md')));

    try {
        $posts = Post::all();

        expect($posts)->toHaveCount(3)
            ->and($posts->where('slug', 'hello-world'))->toHaveCount(1);
    } finally {
        File::delete($duplicate);
    }
});

it('reads the slug from the first driver extension when it exists under several', function (): void {
    $duplicate = base_path('tests/content/posts/hello-world.markdown');
    File::put($duplicate, "---\ntitle: From markdown\n---\n");

    try {
        $post = Post::all()->firstWhere('slug', 'hello-world');

        expect($post->title)->toBe('Hello World')
            ->and($post->title)->toBe(Post::find('hello-world')->title);
    } finally {
        File::delete($duplicate);
    }
});

it('reads a file whose name is entirely numeric', function (): void {
    $numeric = base_path('tests/content/posts/2024.md');
    File::put($numeric, "---\ntitle: Year In Review\n---\nbody");

    try {
        expect(Post::all()->pluck('slug')->all())->toContain('2024')
            ->and(Post::find('2024')->title)->toBe('Year In Review');
    } finally {
        File::delete($numeric);
    }
});

it('orders and pages records when the query starts from a static call', function (): void {
    expect(Post::orderByDesc('order')->limit(2)->get()->pluck('slug')->all())->toBe(['draft-post', 'second-post'])
        ->and(Post::orderBy('order')->offset(2)->get()->pluck('slug')->all())->toBe(['draft-post'])
        ->and(Post::take(1)->get())->toHaveCount(1)
        ->and(Post::skip(1)->get())->toHaveCount(2);
});

it('reads records for a static get, lazy and sole', function (): void {
    expect(Post::get()->pluck('slug')->all())->toBe(['draft-post', 'hello-world', 'second-post'])
        ->and(Post::lazy()->count())->toBe(3)
        ->and(Page::sole()->slug)->toBe('about');
});

it('rejects an Eloquent query method Paper has no equivalent for', function (): void {
    Post::select('title');
})->throws(BadMethodCallException::class);

it('refuses to hand out a database query builder', function (): void {
    $post = Post::find('hello-world');

    $unsupported = UnsupportedDatabaseQueryException::class;

    expect(fn () => $post->newQuery())->toThrow($unsupported)
        ->and(fn () => $post->newModelQuery())->toThrow($unsupported)
        ->and(fn () => $post->newQueryWithoutRelationships())->toThrow($unsupported)
        ->and(fn () => Post::on('mysql'))->toThrow($unsupported);
});

it('rejects a column list instead of loading every column anyway', function (): void {
    $unsupported = UnsupportedDatabaseQueryException::class;
    $message = 'cannot load a subset of columns';

    expect(fn () => Post::all(['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::find('hello-world', ['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::findMany(['hello-world'], ['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::first(['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::firstOrFail(['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::sole(['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::get(['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::paginate(15, ['title']))->toThrow($unsupported, $message)
        ->and(fn () => Post::simplePaginate(15, ['title']))->toThrow($unsupported, $message);
});

it('refuses the Eloquent methods that need a database transaction or lock', function (): void {
    $post = Post::find('hello-world');

    $unsupported = UnsupportedDatabaseQueryException::class;
    $message = 'does not cover a Paper file write';

    expect(fn () => $post->saveOrFail())->toThrow($unsupported, $message)
        ->and(fn () => $post->updateOrFail(['title' => 'Changed']))->toThrow($unsupported, 'Post::updateOrFail()')
        ->and(fn () => $post->deleteOrFail())->toThrow($unsupported, $message)
        ->and(fn () => $post->refreshForUpdate())->toThrow($unsupported, $message)
        ->and($post->isDirty())->toBeFalse();
});

it('uses slug as primary key', function (): void {
    $post = Post::find('hello-world');

    expect($post->getKey())->toBe('hello-world')
        ->and($post->getKeyName())->toBe('slug');
});

it('returns a fresh copy without the unsaved changes', function (): void {
    $post = Post::find('hello-world');
    $post->title = 'Modified Title';

    $fresh = $post->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->title)->toBe('Hello World')
        ->and($post->title)->toBe('Modified Title');
});

it('discards unsaved changes in place with refresh', function (): void {
    $post = Post::find('hello-world');
    $post->title = 'Modified Title';

    $returned = $post->refresh();

    expect($returned)->toBe($post)
        ->and($post->title)->toBe('Hello World');
});

it('reloads the record by the slug it was loaded under when the slug changed', function (): void {
    $post = Post::find('hello-world');
    $post->slug = 'draft-post';

    expect($post->fresh()->title)->toBe('Hello World')
        ->and($post->refresh()->slug)->toBe('hello-world');
});

it('applies a local scope from the model and from a query', function (): void {
    $posts = Post::query()->published()->get();

    expect($posts)->toHaveCount(2)
        ->and($posts->pluck('published')->unique()->toArray())->toBe([true])
        ->and(Post::published()->get()->pluck('slug')->all())->toBe($posts->pluck('slug')->all());
});

it('resolves protected scopes declared with the #[Scope] attribute', function (): void {
    $posts = Post::query()->withOrder(2)->get();

    expect($posts)->toHaveCount(1)
        ->and($posts->first()->slug)->toBe('second-post');
});

it('keeps the or inside a local scope from reaching the conditions before it, like Eloquent', function (): void {
    $model = new class extends Post
    {
        #[Scope]
        protected function firstOrThird(PaperQueryBuilder $query): void
        {
            $query->where('order', 1)->orWhere('order', 3);
        }
    };

    $slugs = $model::query()->where('published', true)->firstOrThird()->pluck('slug')->all();

    expect($slugs)->toBe(['hello-world']);
});

it('counts all posts', function (): void {
    expect(Post::count())->toBe(3);
});

it('plucks a column from every record in slug order', function (): void {
    expect(Post::pluck('title')->all())->toBe(['Draft Post', 'Hello World', 'Second Post']);
});

it('plucks only the records inside the limit and offset', function (): void {
    $slugs = Post::where('published', true)->orderBy('order')->offset(1)->limit(1)->pluck('slug')->all();

    expect($slugs)->toBe(['second-post']);
});

it('counts every matching post regardless of limit and offset', function (): void {
    expect(Post::query()->limit(1)->offset(1)->count())->toBe(3)
        ->and(Post::where('published', true)->limit(1)->offset(1)->count())->toBe(2);
});

it('checks existence past the offset and within the limit', function (Closure $query, int $count): void {
    expect($query()->offset($count)->exists())->toBeFalse()
        ->and($query()->offset($count - 1)->exists())->toBeTrue()
        ->and($query()->limit(0)->exists())->toBeFalse();
})->with([
    'every record' => [fn (): PaperQueryBuilder => Post::query(), 3],
    'filtered records' => [fn (): PaperQueryBuilder => Post::where('published', true), 2],
    'records filtered on a cast column' => [fn (): PaperQueryBuilder => Post::whereNotNull('tags'), 1],
]);

it('reports that no posts match a condition nothing meets', function (): void {
    $result = Post::where('slug', 'does-not-exist')->doesntExist();

    expect($result)->toBeTrue();
});

it('returns sole record when exactly one matches', function (): void {
    $post = Post::where('slug', 'hello-world')->sole();

    expect($post->slug)->toBe('hello-world');
});

it('throws ModelNotFoundException when sole finds no records', function (): void {
    Post::where('slug', 'does-not-exist')->sole();
})->throws(ModelNotFoundException::class);

it('throws MultipleRecordsFoundException when sole finds multiple records', function (): void {
    Post::where('published', true)->sole();
})->throws(MultipleRecordsFoundException::class);

it('takes the current page and path from Paginator, so it paginates outside a request', function (): void {
    Paginator::currentPageResolver(fn () => 2);
    Paginator::currentPathResolver(fn () => 'http://example.test/posts');

    $page = Post::paginate(perPage: 1);

    expect($page->currentPage())->toBe(2)
        ->and($page->path())->toBe('http://example.test/posts')
        ->and($page->total())->toBe(3)
        ->and($page)->toHaveCount(1);
});

it('uses the page size of the model when none is given', function (): void {
    $model = new class extends Post
    {
        protected $perPage = 2;
    };

    expect($model::paginate()->perPage())->toBe(2)
        ->and($model::simplePaginate()->perPage())->toBe(2);
});

it('reads and links the page under its own name', function (string $method): void {
    Paginator::currentPageResolver(fn (string $pageName): int => $pageName === 'drafts' ? 2 : 1);

    $page = Post::query()->{$method}(1, ['*'], 'drafts');

    expect($page->currentPage())->toBe(2)
        ->and($page->nextPageUrl())->toContain('drafts=3');
})->with(['paginate', 'simplePaginate']);

it('returns records in a stable slug order across pages', function (): void {
    $slugs = collect([1, 2, 3])
        ->map(fn (int $page): string => Post::paginate(perPage: 1, page: $page)->first()->slug)
        ->all();

    expect($slugs)->toBe(['draft-post', 'hello-world', 'second-post']);
});

it('paginates correctly when ordering by a frontmatter field', function (): void {
    $page = Post::query()->orderByDesc('order')->paginate(perPage: 1, page: 1);

    expect($page->first()->slug)->toBe('draft-post')
        ->and($page->total())->toBe(3);
});

it('paginates a filtered query with the correct total', function (): void {
    $page = Post::where('published', true)->paginate(perPage: 1, page: 1);

    expect($page->total())->toBe(2);
});

it('matches with whereLike and respects case sensitivity', function (): void {
    expect(Post::whereLike('title', '%post%')->count())->toBe(2)
        ->and(Post::whereLike('title', '%post%', caseSensitive: true)->count())->toBe(0)
        ->and(Post::whereLike('title', '%Post%', caseSensitive: true)->count())->toBe(2)
        ->and(Post::whereLike('title', 'Hello')->count())->toBe(0)
        ->and(Post::whereLike('title', 'Hello World')->count())->toBe(1);
});

it('matches whereLike across lines and on non-ASCII characters', function (): void {
    $path = base_path('tests/content/posts/__like__.md');
    File::put($path, "---\ntitle: Æble\n---\n\nFirst line\nSecond line\n");

    try {
        expect(Post::whereLike('content', 'First%Second line')->count())->toBe(1)
            ->and(Post::whereLike('title', '_ble')->count())->toBe(1)
            ->and(Post::whereLike('title', 'æble')->count())->toBe(1);
    } finally {
        File::delete($path);
    }
});

it('matches a number against a like pattern by its digits', function (): void {
    PaperFake::fake(Post::class, ['year' => ['title' => 2024], 'text' => ['title' => 'Best of 2025']]);

    $slugs = fn (PaperQueryBuilder $query): array => $query->pluck('slug')->all();

    expect($slugs(Post::whereLike('title', '20%')))->toBe(['year'])
        ->and($slugs(Post::where('title', 'like', '20%')))->toBe(['year'])
        ->and($slugs(Post::whereNotLike('title', '%2025')))->toBe(['year']);
});

it('accepts a number as the like pattern', function (): void {
    PaperFake::fake(Post::class, ['year' => ['title' => 2024], 'text' => ['title' => '2025']]);

    expect(Post::where('title', 'like', 2024)->pluck('slug')->all())->toBe(['year'])
        ->and(Post::where('title', 'not like', 2024)->pluck('slug')->all())->toBe(['text']);
});

it('filters with the not like operator', function (): void {
    expect(Post::where('title', 'not like', '%Post%')->pluck('slug')->toArray())->toBe(['hello-world']);
});

it('rejects unsafe slugs when finding', function (string $slug): void {
    Post::find($slug);
})->throws(InvalidSlugException::class)->with([
    'parent traversal' => '../../etc/passwd',
    'traversal after a valid segment' => 'guides/../../secret',
    'backslash' => '..\\..\\secret',
    'null byte' => "foo\0bar",
    'absolute path' => '/etc/passwd',
    'empty segment' => 'guides//installation',
    'trailing slash' => 'guides/',
    'hidden segment' => 'guides/.draft',
    'empty' => '',
]);

it('reads a column named after a model method as empty instead of calling the method', function (): void {
    expect(Post::where('author', 'john-doe')->count())->toBe(0)
        ->and(Post::pluck('author')->filter()->all())->toBe([]);
});

it('matches a string only by its exact text, not as a number or a boolean', function (): void {
    $path = base_path('tests/content/posts/versioned.md');
    File::put($path, "---\nversion: '1.10'\n---\n");

    try {
        expect(Post::where('version', '1.1')->count())->toBe(0)
            ->and(Post::whereIn('version', ['1.1'])->count())->toBe(0)
            ->and(Post::where('published', 'yes')->count())->toBe(0);
    } finally {
        File::delete($path);
    }
});

it('leaves a record out of whereNotRegexp when the pattern fails to run on it', function (): void {
    $path = base_path('tests/content/posts/backtracking.md');
    File::put($path, "---\ntitle: '".str_repeat('a', 30000)."b'\n---\n");

    try {
        expect(Post::whereNotRegexp('title', '/(a+)+$/')->pluck('slug')->all())->not->toContain('backtracking');
    } finally {
        File::delete($path);
    }
});

it('runs the callback when truthy and the default when falsy', function (): void {
    $published = fn ($q) => $q->where('published', true);
    $drafts = fn ($q) => $q->where('published', false);

    $whenTrue = Post::query()->when(true, $published)->count();
    $whenFalse = Post::query()->when(false, $published)->count();
    $withDefault = Post::query()->when(false, $published, $drafts)->count();

    expect($whenTrue)->toBe(2)
        ->and($whenFalse)->toBe(3)
        ->and($withDefault)->toBe(1);
});

it('decides on the result of a closure condition', function (): void {
    $published = fn ($q) => $q->where('published', true);

    expect(Post::when(fn (): bool => false, $published)->count())->toBe(3)
        ->and(Post::unless(fn (): bool => false, $published)->count())->toBe(2);
});

it('runs the callback when falsy and the default when truthy with unless', function (): void {
    $published = fn ($q) => $q->where('published', true);
    $drafts = fn ($q) => $q->where('published', false);

    $unlessFalse = Post::query()->unless(false, $published)->count();
    $unlessTrue = Post::query()->unless(true, $published)->count();
    $withDefault = Post::query()->unless(true, $published, $drafts)->count();

    expect($unlessFalse)->toBe(2)
        ->and($unlessTrue)->toBe(3)
        ->and($withDefault)->toBe(1);
});

it('matches across columns with whereAny and whereAll', function (): void {
    expect(Post::whereAny(['title', 'content'], 'like', '%post%')->count())->toBe(3)
        ->and(Post::whereAll(['title', 'content'], 'like', '%post%')->count())->toBe(2);
});

it('negates a condition with whereNot, excluding records that lack the column like SQL does', function (): void {
    expect(Post::whereNot('order', 1)->pluck('slug')->all())->toBe(['draft-post', 'second-post'])
        ->and(Post::whereNot('author_slug', 'jane-doe')->pluck('slug')->all())->toBe(['hello-world']);
});

it('negates a whole group with whereNot, treating a missing column as unknown', function (): void {
    PaperFake::fake(Post::class, [
        'match' => ['status' => 'live', 'kind' => 'note'],
        'known' => ['status' => 'draft', 'kind' => 'note'],
        'partial-false' => ['kind' => 'page'],
    ]);

    $liveNote = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query
        ->where('status', 'live')
        ->where('kind', 'note');

    expect(Post::whereNot($liveNote)->pluck('slug')->all())->toBe(['known', 'partial-false']);
});

it('excludes records matching any column with whereNone', function (): void {
    PaperFake::fake(Post::class, [
        'match' => ['status' => 'note', 'kind' => 'page'],
        'neither' => ['status' => 'draft', 'kind' => 'page'],
    ]);

    expect(Post::whereNone(['status', 'kind'], 'note')->pluck('slug')->all())->toBe(['neither']);
});

it('excludes a value of the wrong type from whereNot as whereNotLike does', function (): void {
    $startsWithOne = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->whereLike('tags', '1%');

    expect(Post::whereNot($startsWithOne)->count())->toBe(0);
});

it('ors whereNot and whereNone onto an existing condition', function (): void {
    expect(Post::where('slug', 'hello-world')->orWhereNot('order', '<', 3)->pluck('slug')->all())
        ->toBe(['draft-post', 'hello-world'])
        ->and(Post::where('slug', 'hello-world')->orWhereNone(['order'], '<', 3)->pluck('slug')->all())
        ->toBe(['draft-post', 'hello-world']);
});

it('filters with whereIn and whereNotIn', function (): void {
    expect(Post::whereIn('order', [1, 2])->count())->toBe(2)
        ->and(Post::whereNotIn('order', [1])->count())->toBe(2);
});

it('returns every record for whereNotIn with an empty list, even those lacking the column', function (): void {
    expect(Post::whereNotIn('author_slug', [])->count())->toBe(3);
});

it('matches whereIn loosely so frontmatter type quirks do not exclude records', function (): void {
    expect(Post::whereIn('order', ['1'])->pluck('slug')->toArray())->toBe(['hello-world'])
        ->and(Post::whereNotIn('order', ['1'])->count())->toBe(2);
});

it('filters with whereBetween and whereNotBetween', function (): void {
    expect(Post::whereBetween('order', [1, 2])->count())->toBe(2)
        ->and(Post::whereNotBetween('order', [1, 2])->count())->toBe(1);
});

it('negates whereIn, whereLike, whereBetween and whereNull called on the model with not', function (): void {
    expect(Post::whereIn('order', [1], not: true)->count())->toBe(2)
        ->and(Post::whereLike('slug', 'hello%', not: true)->count())->toBe(2)
        ->and(Post::whereBetween('order', [1, 2], not: true)->count())->toBe(1)
        ->and(Post::whereNull('author_slug', not: true)->count())->toBe(1);
});

it('does not negate whereIn, whereLike and whereBetween on the model when passed a boolean', function (): void {
    expect(Post::whereIn('order', [1], 'and')->count())->toBe(1)
        ->and(Post::whereLike('slug', 'hello%', false, 'and')->count())->toBe(1)
        ->and(Post::whereBetween('order', [1, 2], 'and')->count())->toBe(2);
});

it('reads whereBetween bounds by position so array keys do not matter', function (): void {
    expect(Post::whereBetween('order', ['low' => 1, 'high' => 2])->count())->toBe(2);
});

it('excludes records missing the column from whereBetween and whereNotBetween', function (): void {
    expect(Post::whereBetween('author_slug', ['a', 'z'])->count())->toBe(1)
        ->and(Post::whereNotBetween('author_slug', ['a', 'z'])->count())->toBe(0);
});

it('leaves a record out of both between filters when a null bound makes the answer unknown', function (): void {
    $slugs = fn (PaperQueryBuilder $query): array => $query->pluck('slug')->all();

    expect($slugs(Post::whereBetween('order', [null, 3])))->toBe([])
        ->and($slugs(Post::whereBetween('order', [1, null])))->toBe([])
        ->and($slugs(Post::whereNotBetween('order', [null, 2])))->toBe(['draft-post']);
});

it('filters with whereNull and whereNotNull', function (): void {
    expect(Post::whereNull('author_slug')->count())->toBe(2)
        ->and(Post::whereNotNull('author_slug')->count())->toBe(1);
});

it('treats a column as null when its cast or accessor turns the value into null', function (Post $model, string $column): void {
    expect($model::whereNull($column)->count())->toBe(3);
})->with([
    'array cast' => [fn (): Post => new class extends Post
    {
        /**
         * @return array<string, string>
         */
        protected function casts(): array
        {
            return ['title' => 'array'];
        }
    }, 'title'],
    'accessor over a built-in cast' => [fn (): Post => new class extends Post
    {
        /**
         * @return array<string, string>
         */
        protected function casts(): array
        {
            return ['title' => 'string'];
        }

        public function getTitleAttribute(): null
        {
            return null;
        }
    }, 'title'],
    'attribute accessor on a snake_case column' => [fn (): Post => new class extends Post
    {
        /**
         * @return array<string, string>
         */
        protected function casts(): array
        {
            return ['author_slug' => 'string'];
        }

        /**
         * @return Attribute<null, never>
         */
        protected function authorSlug(): Attribute
        {
            return Attribute::get(fn (): null => null);
        }
    }, 'author_slug'],
]);

it('filters with whereContains on an array field', function (): void {
    expect(Post::whereContains('tags', 'laravel')->count())->toBe(1)
        ->and(Post::whereContains('tags', 'php')->count())->toBe(0);
});

it('matches a listed number in whereContains whether it is written as a number or as text, like whereIn', function (): void {
    PaperFake::fake(Post::class, [
        'numeric' => ['years' => [2024]],
        'quoted' => ['years' => ['2024']],
    ]);

    expect(Post::whereContains('years', '2024')->pluck('slug')->all())->toBe(['numeric', 'quoted'])
        ->and(Post::whereContains('years', 2024)->pluck('slug')->all())->toBe(['numeric', 'quoted']);
});

it('rejects an array of values in whereContains instead of matching nothing', function (): void {
    expect(fn () => Post::whereContains('tags', ['laravel', 'php']))->toThrow(TypeError::class);
});

it('returns every record when ordered randomly', function (): void {
    $random = Post::inRandomOrder()->get();
    $all = Post::all();

    expect($random->pluck('slug')->sort()->values()->toArray())
        ->toBe($all->pluck('slug')->sort()->values()->toArray())
        ->and(Post::inRandomOrder()->limit(2)->get())->toHaveCount(2);
});

it('returns a single column value from the first match', function (): void {
    expect(Post::where('slug', 'hello-world')->value('title'))->toBe('Hello World')
        ->and(Post::where('slug', 'does-not-exist')->value('title'))->toBeNull();
});

it('returns the first record matching a where condition', function (): void {
    $post = Post::firstWhere('slug', 'hello-world');

    expect($post)->not->toBeNull()
        ->and($post->slug)->toBe('hello-world')
        ->and(Post::firstWhere('slug', 'does-not-exist'))->toBeNull();
});

it('keys plucked values by a second column', function (): void {
    expect(Post::query()->pluck('order', 'slug')->toArray())
        ->toBe(['draft-post' => 3, 'hello-world' => 1, 'second-post' => 2]);
});

it('returns an existing record or a new unsaved instance with firstOrNew', function (): void {
    $existing = Post::firstOrNew(['slug' => 'hello-world']);
    $fresh = Post::firstOrNew(['slug' => 'ghost'], ['title' => 'Ghost']);

    expect($existing->exists)->toBeTrue()
        ->and($existing->title)->toBe('Hello World')
        ->and($fresh->exists)->toBeFalse()
        ->and($fresh->title)->toBe('Ghost')
        ->and(Post::find('ghost'))->toBeNull();
});

it('returns the model or the callback result with findOr', function (): void {
    expect(Post::findOr('hello-world', fn (): string => 'fallback')->slug)->toBe('hello-world')
        ->and(Post::findOr('ghost', fn (): string => 'fallback'))->toBe('fallback');
});

it('returns the first match or the callback result with firstOr', function (): void {
    expect(Post::where('slug', 'hello-world')->firstOr(fn (): string => 'fallback')->slug)->toBe('hello-world')
        ->and(Post::where('slug', 'ghost')->firstOr(fn (): string => 'fallback'))->toBe('fallback');
});

it('processes records in chunks and stops when the callback returns false', function (): void {
    $slugs = [];

    Post::query()->chunk(2, function ($models) use (&$slugs): void {
        foreach ($models as $model) {
            $slugs[] = $model->slug;
        }
    });

    $chunks = 0;

    Post::query()->chunk(1, function () use (&$chunks): bool {
        $chunks++;

        return false;
    });

    expect($slugs)->toBe(['draft-post', 'hello-world', 'second-post'])
        ->and($chunks)->toBe(1);
});

it('iterates every record with each and stops when the callback returns false', function (): void {
    $slugs = [];

    Post::query()->each(function ($model) use (&$slugs): void {
        $slugs[] = $model->slug;
    });

    $seen = 0;

    Post::query()->each(function () use (&$seen): bool {
        $seen++;

        return false;
    });

    expect($slugs)->toBe(['draft-post', 'hello-world', 'second-post'])
        ->and($seen)->toBe(1);
});

it('reports more pages without counting every record', function (): void {
    $first = Post::query()->simplePaginate(perPage: 2, page: 1);
    $second = Post::query()->simplePaginate(perPage: 2, page: 2);

    expect($first)->toHaveCount(2)
        ->and($first->hasMorePages())->toBeTrue()
        ->and($second)->toHaveCount(1)
        ->and($second->hasMorePages())->toBeFalse();
});

it('orders before paging with simplePaginate', function (): void {
    $page = Post::query()->orderByDesc('slug')->simplePaginate(perPage: 2, page: 1);

    expect($page->pluck('slug')->all())->toBe(['second-post', 'hello-world'])
        ->and($page->hasMorePages())->toBeTrue();
});

it('binds and tighter than or, matching SQL precedence', function (): void {
    $slugs = Post::where('order', 1)
        ->orWhere('published', false)
        ->where('order', 3)
        ->get()
        ->pluck('slug')
        ->all();

    expect($slugs)->toBe(['draft-post', 'hello-world']);
});

it('treats a null value as a null check on the column', function (): void {
    $missing = Post::where('author_slug', null)->get()->pluck('slug')->all();
    $present = Post::where('author_slug', '!=', null)->get()->pluck('slug')->all();

    expect($missing)->toBe(['draft-post', 'second-post'])
        ->and($present)->toBe(['hello-world']);
});

it('reads the second argument as a value, even when it looks like an operator', function (): void {
    $path = base_path('tests/content/posts/operator-value.md');
    File::put($path, "---\ntitle: Operator Value\nstatus: '>='\nauthor_slug: john-doe\n---\n");

    try {
        expect(Post::where('status', '>=')->pluck('slug')->all())->toBe(['operator-value'])
            ->and(Post::firstWhere('status', '>=')?->slug)->toBe('operator-value')
            ->and(Post::whereAny(['status', 'title'], '>=')->count())->toBe(1)
            ->and(Post::where([['status', '>=']])->count())->toBe(1)
            ->and(Author::whereRelation('posts', 'status', '>=')->pluck('slug')->all())->toBe(['john-doe']);
    } finally {
        File::delete($path);
    }
});

it('reads an operator in any case', function (): void {
    expect(Post::where('title', 'LIKE', '%Post%')->count())->toBe(2);
});

it('rejects query input it cannot apply', function (): void {
    expect(fn () => Post::query()->orderBy('order', 'sideways'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::limit(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::offset(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::query()->chunk(0, fn (): null => null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::lazy(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::paginate(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::paginate(page: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::whereBetween('order', [1]))->toThrow(InvalidArgumentException::class);
});

it('rejects an unknown operator and an operator that cannot compare against null', function (): void {
    expect(fn () => Post::where('order', '~=', 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::whereColumn('title', '~=', 'slug'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Post::where('order', '>', null))->toThrow(InvalidArgumentException::class);
});

it('takes the argument names Laravel uses', function (): void {
    $drafts = fn (PaperQueryBuilder $query): PaperQueryBuilder => $query->where('published', false);

    expect(Post::query()->find(id: 'hello-world')?->slug)->toBe('hello-world')
        ->and(Post::whereNull(columns: 'author_slug')->count())->toBe(2)
        ->and(Author::whereHas(relation: 'posts', callback: $drafts)->count())->toBe(0)
        ->and(Author::withExists(relation: 'posts')->find('john-doe')?->posts_exists)->toBeTrue();
});

it('applies pending where constraints to find', function (): void {
    $query = fn () => Post::query()->where('published', true);

    expect($query()->find('draft-post'))->toBeNull()
        ->and($query()->find('hello-world'))->not->toBeNull();
});

it('throws a message naming the model when querying a model whose content directory is missing', function (): void {
    File::deleteDirectory(base_path('tests/content/drafts'));

    Draft::resetPaperState();

    Draft::all();
})->throws(ContentPathNotFoundException::class, 'for model '.Draft::class);

it('throws when finding in a model whose content directory is missing', function (): void {
    File::deleteDirectory(base_path('tests/content/drafts'));

    Draft::resetPaperState();

    Draft::find('anything');
})->throws(ContentPathNotFoundException::class);

it('exposes every where clause of the query builder as a static method on the model', function (): void {
    $builder = new ReflectionClass(PaperQueryBuilder::class);
    $missing = [];

    foreach ($builder->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $name = $method->getName();
        $isClause = str_starts_with($name, 'where') || str_starts_with($name, 'orWhere');
        $isInternal = str_contains((string) $method->getDocComment(), '@internal');

        if ($isClause && ! $isInternal && ! method_exists(Post::class, $name)) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBe([]);
});
