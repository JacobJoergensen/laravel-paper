<?php

declare(strict_types=1);

use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\ScopedPost;

it('gives a queued job the record it was dispatched with, relations included', function (): void {
    $post = Post::with('author')->find('hello-world');

    dispatch(function () use ($post): void {
        cache(['job' => [$post->title, $post->relationLoaded('author')]]);
    });

    expect(cache('job'))->toBe(['Hello World', true]);
});

it('gives a queued job a collection in the order it was dispatched with', function (): void {
    $posts = Post::findMany(['second-post', 'hello-world']);

    dispatch(function () use ($posts): void {
        $slugs = $posts->pluck('slug');

        cache(['job' => $slugs->all()]);
    });

    expect(cache('job'))->toBe(['second-post', 'hello-world']);
});

it('gives a queued job a record that a global scope hides', function (): void {
    $post = ScopedPost::query()->withoutGlobalScopes()->find('draft-post');

    dispatch(function () use ($post): void {
        cache(['job' => $post->title]);
    });

    expect(cache('job'))->toBe('Draft Post');
});
