<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DatedPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Topic;

beforeEach(function (): void {
    PaperFake::fake(Author::class, [
        'amy' => ['name' => 'Amy', 'age' => 30],
        'bob' => ['name' => 'Bob', 'age' => 40],
    ]);
});

it('adds a sum and a highest value to each record, and null where nothing is related', function (): void {
    PaperFake::fake(Post::class, [
        'one' => ['author_slug' => 'bob', 'views' => 10, 'order' => 2],
        'two' => ['author_slug' => 'bob', 'views' => 5, 'order' => 7],
    ]);

    $authors = Author::withSum('posts', 'views')->withMax('posts', 'order')->get();

    $sums = $authors->pluck('posts_sum_views', 'slug');
    $highest = $authors->pluck('posts_max_order', 'slug');

    expect($sums->all())->toBe(['amy' => null, 'bob' => 15])
        ->and($highest->all())->toBe(['amy' => null, 'bob' => 7]);
});

it('adds a sum and a highest value to records already in memory', function (Closure $load): void {
    PaperFake::fake(Post::class, [
        'one' => ['author_slug' => 'bob', 'views' => 10, 'order' => 2],
        'two' => ['author_slug' => 'bob', 'views' => 5, 'order' => 7],
    ]);

    $bob = $load();

    expect($bob?->posts_sum_views)->toBe(15)
        ->and($bob?->posts_max_order)->toBe(7);
})->with([
    'collection' => fn (): ?Author => Author::all()->loadSum('posts', 'views')->loadMax('posts', 'order')->last(),
    'model' => fn (): Author => Author::findOrFail('bob')->loadSum('posts', 'views')->loadMax('posts', 'order'),
]);

it('takes the highest related text from the order orderBy puts it in', function (): void {
    PaperFake::fake(Post::class, [
        'one' => ['author_slug' => 'bob', 'title' => 'Zebra'],
        'two' => ['author_slug' => 'bob', 'title' => 'apple'],
    ]);

    $author = Author::withMax('posts', 'title')->find('bob');

    expect($author->posts_max_title)->toBe('Zebra');
});

it('sums a related column through each kind of relation', function (Closure $sum, int $expected): void {
    PaperFake::fake(Post::class, [
        'newest' => ['author_slug' => 'bob', 'views' => 5, 'created_at' => '2026-02-01'],
        'oldest' => ['author_slug' => 'bob', 'views' => 10, 'created_at' => '2026-01-01'],
    ]);
    PaperFake::fake(Topic::class, [
        'php' => ['weight' => 1, 'topic_slugs' => ['css', 'gone']],
        'css' => ['weight' => 2, 'topic_slugs' => []],
        'sql' => ['weight' => 4, 'topic_slugs' => ['css']],
    ]);

    expect($sum())->toBe($expected);
})->with([
    'belongsToPaper' => [
        fn (): ?int => Post::withSum('author', 'age')->find('newest')?->author_sum_age,
        40,
    ],
    'belongsToManyPaper' => [
        fn (): ?int => Topic::withSum('links', 'weight')->find('php')?->links_sum_weight,
        2,
    ],
    'hasManyPaperByList' => [
        fn (): ?int => Topic::withSum('linkedFrom', 'weight')->find('css')?->linked_from_sum_weight,
        5,
    ],
    'latestOfMany' => [
        fn (): ?int => Author::withSum('latestPost', 'views')->find('bob')?->latest_post_sum_views,
        5,
    ],
]);

it('writes the highest date to the array form like any other date', function (): void {
    PaperFake::fake(DatedPost::class, ['dated' => ['author_slug' => 'bob', 'date' => '2026-02-01']]);

    $bob = Author::withMax('latestDatedPost', 'date')->find('bob');

    expect($bob?->toArray())->toHaveKey('latest_dated_post_max_date', '2026-02-01T00:00:00.000000Z');
});

it('orders records without related records below any sum, zero and negative included', function (): void {
    PaperFake::fake(Author::class, ['amy' => [], 'bob' => [], 'cal' => []]);
    PaperFake::fake(Post::class, [
        'one' => ['author_slug' => 'bob', 'views' => 0],
        'two' => ['author_slug' => 'cal', 'views' => -5],
    ]);

    $slugs = Author::withSum('posts', 'views')->orderByDesc('posts_sum_views')->pluck('slug');

    expect($slugs->all())->toBe(['bob', 'cal', 'amy']);
});

it('keeps a date on one record unchanged when it is modified on another', function (): void {
    PaperFake::fake(DatedPost::class, ['shared' => ['date' => '2026-02-01']]);

    $reader = new class extends PaperModel
    {
        /**
         * @return BelongsToPaper<DatedPost>
         */
        public function post(): BelongsToPaper
        {
            return $this->belongsToPaper(DatedPost::class, 'post_slug');
        }
    };
    PaperFake::fake($reader::class, ['a' => ['post_slug' => 'shared'], 'b' => ['post_slug' => 'shared']]);

    [$first, $second] = $reader::query()->withMax('post', 'date')->get()->all();
    $first->post_max_date->addYear();

    expect($second->post_max_date->year)->toBe(2026);
});

it('names the value of a nested column the way Eloquent does', function (): void {
    PaperFake::fake(Post::class, ['one' => ['author_slug' => 'bob', 'stats' => ['page_views' => 3]]]);

    $bob = Author::withSum('posts', 'stats.page_views')->find('bob');

    expect($bob?->posts_sum_statspage_views)->toBe(3);
});
