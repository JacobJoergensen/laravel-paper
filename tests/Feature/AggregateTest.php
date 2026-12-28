<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;

function writeAggregatePost(string $slug, string $frontmatter): void
{
    $path = base_path('tests/content/posts/__agg_test__').$slug.'.md';
    file_put_contents($path, "---\n".$frontmatter."\n---\n\nbody\n");
}

beforeEach(function (): void {
    Post::resetPaperState();
});

afterEach(function (): void {
    foreach (glob(base_path('tests/content/posts/__agg_test__*')) ?: [] as $file) {
        @unlink($file);
    }
});

it('returns zero for sum and null for other aggregates on no numbers', function (Closure $query, string $column): void {
    $builder = $query();

    expect($builder->sum($column))->toBe(0)
        ->and($builder->min($column))->toBeNull()
        ->and($builder->max($column))->toBeNull()
        ->and($builder->avg($column))->toBeNull();
})->with([
    'empty result set' => [fn (): PaperQueryBuilder => Post::where('slug', 'does-not-exist'), 'order'],
    'column missing from every record' => [fn (): PaperQueryBuilder => Post::query(), 'views'],
]);

it('skips non-numeric and null values when summing and averaging a numeric column', function (): void {
    writeAggregatePost('numeric', 'rating: "5"');
    writeAggregatePost('integer', 'rating: 3');
    writeAggregatePost('text', 'rating: nope');
    writeAggregatePost('absent', 'title: No Rating');

    expect(Post::sum('rating'))->toBe(8)
        ->and(Post::avg('rating'))->toBe(4);
});

it('aggregates only the records matching a where clause', function (): void {
    expect(Post::where('published', true)->sum('order'))->toBe(3);
});

it('returns the same mean from average as from avg', function (): void {
    expect(Post::average('order'))->toBe(2)
        ->and(Post::avg('order'))->toBe(2);
});

it('ignores orderBy and limit when aggregating, matching SQL', function (): void {
    $query = Post::query()->orderBy('order')->limit(1);

    expect($query->sum('order'))->toBe(6)
        ->and($query->max('order'))->toBe(3);
});

it('compares mixed types in min and max rather than skipping non-numeric values', function (): void {
    writeAggregatePost('mixed-low', 'rating: 3');
    writeAggregatePost('mixed-text', 'rating: nope');
    writeAggregatePost('mixed-high', 'rating: 10');

    expect(Post::min('rating'))->toBe(3)
        ->and(Post::max('rating'))->toBe('nope');
});

it('aggregates the cast value rather than the raw frontmatter string', function (): void {
    writeAggregatePost('cast', 'views: "3"');

    expect(Post::min('views'))->toBe(3);
});

it('takes the lowest and highest text from the order orderBy puts it in', function (): void {
    PaperFake::fake(Post::class, [
        'a' => ['title' => 'Chapter 1'],
        'b' => ['title' => 'apple'],
        'c' => ['title' => 'Zebra'],
        'd' => ['title' => 'chapter 2'],
    ]);

    expect(Post::min('title'))->toBe('apple')
        ->and(Post::max('title'))->toBe('Zebra');
});
