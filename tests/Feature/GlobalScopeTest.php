<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use JacobJoergensen\LaravelPaper\Exceptions\UnsupportedScopeException;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaper;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\PublishedScope;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\ScopedPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\SortedPost;

beforeEach(function (): void {
    ScopedPost::resetPaperState();
    SortedPost::resetPaperState();
});

afterEach(function (): void {
    @unlink(base_path('tests/content/posts/__scope_test__.md'));
});

it('returns only records that pass every global scope', function (): void {
    expect(ScopedPost::all()->pluck('slug')->all())->toBe(['second-post']);
});

it('returns null from find when a global scope excludes the record', function (): void {
    expect(ScopedPost::find('draft-post'))->toBeNull()
        ->and(ScopedPost::find('second-post')?->slug)->toBe('second-post');
});

it('resolves no route binding for a record a global scope excludes', function (): void {
    $post = new ScopedPost;

    expect($post->resolveRouteBinding('hello-world'))->toBeNull()
        ->and($post->resolveRouteBinding('second-post')?->slug)->toBe('second-post');
});

it('removes a single global scope by name or class', function (): void {
    expect(ScopedPost::withoutGlobalScope('later')->get()->pluck('slug')->all())->toBe(['hello-world', 'second-post'])
        ->and(ScopedPost::withoutGlobalScope(PublishedScope::class)->get()->pluck('slug')->all())
        ->toBe(['draft-post', 'second-post']);
});

it('removes every global scope', function (): void {
    $all = ['draft-post', 'hello-world', 'second-post'];

    expect(ScopedPost::withoutGlobalScopes()->get()->pluck('slug')->all())->toBe($all)
        ->and(ScopedPost::withoutGlobalScopes([new PublishedScope, 'later'])->get()->pluck('slug')->all())->toBe($all);
});

it('keeps an or condition from widening past a global scope', function (): void {
    $posts = ScopedPost::where('order', 2)->orWhere('order', 3)->get();

    expect($posts->pluck('slug')->all())->toBe(['second-post']);
});

it('counts and paginates only the records a global scope allows', function (): void {
    expect(ScopedPost::count())->toBe(1)
        ->and(ScopedPost::paginate(10)->total())->toBe(1)
        ->and(ScopedPost::pluck('slug')->all())->toBe(['second-post']);
});

it('reloads a record with fresh and refresh after a global scope stops matching it', function (): void {
    $file = base_path('tests/content/posts/__scope_test__.md');
    file_put_contents($file, "---\npublished: true\norder: 5\n---\n");

    $post = ScopedPost::find('__scope_test__');
    $post->published = false;
    $post->save();

    expect($post->fresh()?->published)->toBeFalse()
        ->and($post->refresh()->published)->toBeFalse();
});

it('lets the caller order take precedence over a global scope order', function (): void {
    expect(SortedPost::all()->pluck('order')->all())->toBe([3, 2, 1])
        ->and(SortedPost::query()->orderBy('order')->get()->pluck('order')->all())->toBe([1, 2, 3]);
});

it('keeps the order a global scope contributed after reorder', function (): void {
    $orders = SortedPost::query()->orderBy('title')->reorder()->pluck('order')->all();

    expect($orders)->toBe([3, 2, 1]);
});

it('drops the order a removed global scope contributed', function (): void {
    expect(SortedPost::withoutGlobalScope('sorted')->get()->pluck('order')->all())->toBe([3, 1, 2]);
});

it('drops the random order a removed global scope contributed', function (): void {
    $shuffled = new class extends Post
    {
        protected static function booted(): void
        {
            self::addGlobalScope('shuffled', fn (PaperQueryBuilder $query) => $query->inRandomOrder());
        }
    };

    PaperFake::fake($shuffled::class, [
        'a' => [],
        'b' => [],
        'c' => [],
        'd' => [],
        'e' => [],
        'f' => [],
        'g' => [],
    ]);

    $slugs = $shuffled::withoutGlobalScope('shuffled')->pluck('slug')->all();

    expect($slugs)->toBe(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
});

it('counts every related record of each parent when a global scope limits the related model', function (): void {
    $limited = new class extends Post
    {
        protected static function booted(): void
        {
            self::addGlobalScope('limited', fn (PaperQueryBuilder $query) => $query->limit(2));
        }

        /**
         * @return HasManyPaper<self>
         */
        public function replies(): HasManyPaper
        {
            return $this->hasManyPaper(self::class, 'parent_slug');
        }
    };

    PaperFake::fake($limited::class, [
        'a' => [],
        'b' => [],
        'c' => ['parent_slug' => 'a'],
        'd' => ['parent_slug' => 'a'],
        'e' => ['parent_slug' => 'a'],
        'f' => ['parent_slug' => 'b'],
    ]);

    $counts = $limited::withCount('replies')->pluck('replies_count', 'slug');

    expect($counts->all())->toBe(['a' => 3, 'b' => 1]);
});

it('rejects a scope written against Eloquent instead of Paper', function (): void {
    $scope = new class implements Scope
    {
        public function apply(Builder $builder, Model $model): void {}
    };

    ScopedPost::addGlobalScope($scope);
})->throws(UnsupportedScopeException::class, 'must be a Closure or implement');
