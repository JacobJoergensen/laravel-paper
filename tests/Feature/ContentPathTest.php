<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Exceptions\StaleRecordException;
use JacobJoergensen\LaravelPaper\PaperCollection;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\ExtendedPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\TenantPost;

beforeEach(function (): void {
    Post::resetPaperState();
    ExtendedPost::resetPaperState();
    TenantPost::resetPaperState();
    TenantPost::$tenant = 'a';
});

it('resolves the content path per call so it can vary at runtime', function (): void {
    TenantPost::$tenant = 'a';
    $a = TenantPost::find('hello');

    TenantPost::$tenant = 'b';
    $b = TenantPost::find('hello');

    expect($a->title)->toBe('Tenant A Hello')
        ->and($b->title)->toBe('Tenant B Hello');
});

it('rejects reading the body of a model after the content path changed', function (): void {
    $post = TenantPost::find('hello');

    TenantPost::$tenant = 'b';

    expect(fn (): mixed => $post->content)->toThrow(StaleRecordException::class);
});

it('rejects saving a model after the content path changed', function (): void {
    $root = dirname(__DIR__).'/content/tenants';

    $adapter = PaperFake::fake(TenantPost::class, ['hello' => ['title' => 'Hello']]);
    $contents = $adapter->read("$root/a/hello.md");
    $adapter->seed("$root/b/hello.md", $contents, PaperFake::BASE_MTIME);

    $post = TenantPost::find('hello');
    $post->title = 'Changed';

    TenantPost::$tenant = 'b';

    expect(fn (): bool => $post->save())->toThrow(StaleRecordException::class)
        ->and($adapter->read("$root/b/hello.md"))->toBe($contents);
});

it('rejects deleting a model after the content path changed, before any deleting listener runs', function (): void {
    PaperFake::fake(TenantPost::class, ['hello' => ['title' => 'Hello']]);

    $fired = false;
    TenantPost::deleting(function () use (&$fired): void {
        $fired = true;
    });

    $post = TenantPost::find('hello');

    TenantPost::$tenant = 'b';

    expect(fn (): bool => $post->delete())->toThrow(StaleRecordException::class)
        ->and($fired)->toBeFalse();
});

it('rejects refreshing a model after the content path changed', function (): void {
    $post = TenantPost::find('hello');

    TenantPost::$tenant = 'b';

    expect(fn (): mixed => $post->fresh())->toThrow(StaleRecordException::class);
});

it('rejects refreshing a collection after the content path changed', function (): void {
    $posts = TenantPost::all();

    TenantPost::$tenant = 'b';

    expect(fn (): mixed => $posts->fresh())->toThrow(StaleRecordException::class);
});

it('rejects resolving a relation after the content path changed', function (Closure $resolve): void {
    $post = TenantPost::find('hello');

    TenantPost::$tenant = 'b';

    expect(fn (): mixed => $resolve($post))->toThrow(StaleRecordException::class);
})->with([
    'lazy loading' => [fn (TenantPost $post): mixed => $post->children],
    'whereBelongsTo' => [fn (TenantPost $post): mixed => TenantPost::whereBelongsTo($post, 'parent')],
]);

it('rejects loading relations on a collection that mixes content paths', function (Closure $load): void {
    $stale = TenantPost::find('hello');

    TenantPost::$tenant = 'b';

    $current = TenantPost::find('hello');
    $posts = $current->newCollection([$current, $stale]);

    expect(fn (): mixed => $load($posts))->toThrow(StaleRecordException::class);
})->with([
    'load' => [fn (PaperCollection $posts): mixed => $posts->load('children')],
    'loadCount' => [fn (PaperCollection $posts): mixed => $posts->loadCount('children')],
    'loadExists' => [fn (PaperCollection $posts): mixed => $posts->loadExists('children')],
]);

it('uses an absolute content path as is', function (): void {
    $post = TenantPost::find('hello');

    expect($post->getFilePath())->toBe(dirname(__DIR__).'/content/tenants/a/hello.md');
});

it('reads a content path declared with a trailing slash', function (): void {
    $model = new #[ContentPath('tests/content/posts/')] class extends PaperModel {};

    expect($model::find('hello-world')?->slug)->toBe('hello-world');
});

it('reports the file extension the record was loaded with', function (): void {
    expect(Post::find('draft-post')->getFilePath())->toEndWith('posts/draft-post.markdown');
});
