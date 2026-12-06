<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DatedPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\TimestampedPost;

beforeEach(function (): void {
    TimestampedPost::resetPaperState();
    DatedPost::resetPaperState();
    Post::resetPaperState();
});

afterEach(function (): void {
    PaperFake::reset();

    foreach (glob(base_path('tests/content/posts/__ts_test__*')) ?: [] as $file) {
        @unlink($file);
    }
});

it('exposes the file modification time as updated_at when timestamps are enabled', function (): void {
    $path = base_path('tests/content/posts/hello-world.md');

    $post = TimestampedPost::find('hello-world');

    expect($post->updated_at)->toBeInstanceOf(Carbon::class)
        ->and($post->updated_at->getTimestamp())->toBe(filemtime($path));
});

it('keeps the frontmatter value when the timestamp column names a real field', function (): void {
    $post = DatedPost::find('hello-world');

    expect($post->date->toDateString())->toBe('2024-01-15');
});

it('does not strip a frontmatter timestamp column from the file on save', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents("$dir/__ts_test__dated.md", "---\ntitle: Dated\ndate: 2024-03-01\n---\n\nx\n");

    $post = DatedPost::find('__ts_test__dated');
    $post->title = 'Renamed';
    $post->save();

    DatedPost::resetPaperState();

    expect(DatedPost::find('__ts_test__dated')->date->toDateString())->toBe('2024-03-01');
});

it('keeps a frontmatter timestamp column in the file when the slug changes', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents("$dir/__ts_test__from.md", "---\ntitle: Dated\ndate: 2024-03-01\n---\n\nx\n");

    $post = DatedPost::find('__ts_test__from');
    $post->slug = '__ts_test__to';
    $post->save();

    DatedPost::resetPaperState();

    expect(DatedPost::find('__ts_test__to')->date->toDateString())->toBe('2024-03-01');
});

it('orders by the model CREATED_AT column when latest is given no column', function (): void {
    expect(DatedPost::latest()->pluck('slug')->all())->toBe(['draft-post', 'second-post', 'hello-world']);
});

it('orders an authored timestamp column by its frontmatter value, keeping ties in slug order', function (): void {
    $dir = PaperQueryBuilder::sourceFor(DatedPost::class)->path;
    $adapter = PaperFake::fake(DatedPost::class);

    $adapter->seed("$dir/hello-world.md", "---\ndate: 2024-01-15\n---\n", 1_700_000_300);
    $adapter->seed("$dir/draft-post.markdown", "---\ndate: 2024-01-20\n---\n", 1_700_000_200);
    $adapter->seed("$dir/second-post.md", "---\ndate: 2024-01-20\n---\n", 1_700_000_100);

    $paginated = DatedPost::query()->orderBy('date')->paginate(perPage: 10)->pluck('slug')->all();
    $unpaginated = DatedPost::query()->orderBy('date')->get()->pluck('slug')->all();

    expect($paginated)->toBe(['hello-world', 'draft-post', 'second-post'])
        ->and($unpaginated)->toBe($paginated);
});

it('leaves updated_at unset when timestamps are not enabled', function (): void {
    $post = Post::find('hello-world');

    expect($post->updated_at)->toBeNull();
});

it('orders by the mtime-derived updated_at when latest and oldest are given that column', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents("$dir/__ts_test__old.md", "---\ntitle: Old\n---\n\nx\n");
    file_put_contents("$dir/__ts_test__new.md", "---\ntitle: New\n---\n\nx\n");
    touch("$dir/__ts_test__old.md", 1_000_000_000);
    touch("$dir/__ts_test__new.md", 2_000_000_000);

    $latest = TimestampedPost::latest('updated_at')->get()->pluck('slug');
    $oldest = TimestampedPost::oldest('updated_at')->get()->pluck('slug');

    expect($latest->first())->toBe('__ts_test__new')
        ->and($latest->last())->toBe('__ts_test__old')
        ->and($oldest->first())->toBe('__ts_test__old')
        ->and($oldest->last())->toBe('__ts_test__new');
});

it('orders by the frontmatter created_at when latest and oldest are given no column', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents("$dir/__ts_test__first.md", "---\ncreated_at: 2024-01-01\n---\n\nx\n");
    file_put_contents("$dir/__ts_test__second.md", "---\ncreated_at: 2024-06-01\n---\n\nx\n");

    Post::resetPaperState();

    $latest = Post::whereNotNull('created_at')->latest()->get()->pluck('slug')->all();
    $oldest = Post::whereNotNull('created_at')->oldest()->get()->pluck('slug')->all();

    expect($latest)->toBe(['__ts_test__second', '__ts_test__first'])
        ->and($oldest)->toBe(['__ts_test__first', '__ts_test__second']);
});

it('orders by an explicit column when timestamps are not enabled', function (): void {
    $order = Post::latest('order')->get()->pluck('order')->all();

    expect($order)->toBe([3, 2, 1]);
});

it('does not persist the derived updated_at into the file on save', function (): void {
    $post = new TimestampedPost;
    $post->slug = '__ts_test__';
    $post->title = 'First';
    $post->save();

    $reloaded = TimestampedPost::find('__ts_test__');
    $reloaded->title = 'Second';
    $reloaded->save();

    $raw = file_get_contents(base_path('tests/content/posts/__ts_test__.md'));

    expect($reloaded->updated_at)->not->toBeNull()
        ->and($raw)->not->toContain('updated_at');
});

it('sets updated_at to the new file modification time after save', function (): void {
    $path = base_path('tests/content/posts/__ts_test__.md');

    $post = new TimestampedPost;
    $post->slug = '__ts_test__';
    $post->title = 'First';
    $post->save();

    expect($post->updated_at?->getTimestamp())->toBe(filemtime($path));

    touch($path, 1_700_000_000);
    clearstatcache();

    $reloaded = TimestampedPost::find('__ts_test__');
    $reloaded->title = 'Second';
    $reloaded->save();

    expect($reloaded->updated_at->getTimestamp())->toBe(filemtime($path));
});

it('keeps records that share an updated_at in slug order', function (): void {
    $dir = PaperQueryBuilder::sourceFor(TimestampedPost::class)->path;
    $adapter = PaperFake::fake(TimestampedPost::class);

    $adapter->seed("$dir/second-post.md", "---\ntitle: Second\n---\n", 1_700_000_300);
    $adapter->seed("$dir/draft-post.markdown", "---\ntitle: Draft\n---\n", 1_700_000_200);
    $adapter->seed("$dir/hello-world.md", "---\ntitle: Hello\n---\n", 1_700_000_200);

    $slugs = TimestampedPost::query()
        ->orderByDesc('updated_at')
        ->paginate(perPage: 10)
        ->pluck('slug')
        ->all();

    expect($slugs)->toBe(['second-post', 'draft-post', 'hello-world']);
});

it('reads a timestamp column as a date when plucking or aggregating', function (Closure $read): void {
    PaperFake::fake(TimestampedPost::class, [
        ['slug' => 'first', 'created_at' => '2024-01-01 10:00:00', 'published' => true],
        ['slug' => 'second', 'created_at' => '2024-06-01 10:00:00', 'published' => true],
    ]);

    expect($read())->toBeInstanceOf(Carbon::class);
})->with([
    'pluck' => [fn (): mixed => TimestampedPost::where('published', true)->pluck('created_at')->first()],
    'max' => [fn (): mixed => TimestampedPost::where('published', true)->max('created_at')],
]);
