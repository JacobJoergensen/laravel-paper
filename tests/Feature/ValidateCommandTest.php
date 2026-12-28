<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\BrokenModel;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DiskDoc;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Page;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\RuledPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Topic;

it('reports every malformed file and fails, catching both parse and cast errors', function (): void {
    $this->artisan('paper:validate', ['model' => [BrokenModel::class]])
        ->assertFailed()
        ->expectsOutputToContain('broken-yaml.md')
        ->expectsOutputToContain('broken-date.md')
        ->doesntExpectOutputToContain('valid.md');
});

it('passes a model whose files all parse and cast, reporting how many it checked', function (): void {
    $this->artisan('paper:validate', ['model' => [Post::class]])
        ->assertSuccessful()
        ->expectsOutputToContain('3 files valid');
});

it('says no files were found rather than reporting a content path that matched nothing as valid', function (): void {
    Storage::fake('paper');
    DiskDoc::resetPaperState();

    $this->artisan('paper:validate', ['model' => [DiskDoc::class]])
        ->assertSuccessful()
        ->expectsOutputToContain('no content files found');
});

it('prints failures as a JSON document when --json is passed', function (): void {
    $this->artisan('paper:validate', ['model' => [BrokenModel::class], '--json' => true])
        ->assertFailed()
        ->expectsOutputToContain('"model":');
});

it('prints no JSON document when the arguments are rejected', function (): void {
    $this->artisan('paper:validate', ['model' => [stdClass::class], '--json' => true])
        ->assertExitCode(2)
        ->doesntExpectOutputToContain('[]');
});

it('reports the file, field and slug of a reference to a missing record with --relations', function (string $model, array $content, string $error): void {
    PaperFake::fake($model, $content);

    $this->artisan('paper:validate', ['model' => [$model], '--relations' => true])
        ->assertFailed()
        ->expectsOutputToContain($error);
})->with([
    'belongsTo' => [
        Post::class,
        ['dangling' => ['author_slug' => 'ghost']],
        'dangling.md: author_slug references missing Author "ghost"',
    ],
    'belongsToMany' => [
        Topic::class,
        ['dangling' => ['topic_slugs' => ['ghost']]],
        'dangling.md: topic_slugs references missing Topic "ghost"',
    ],
]);

it('reports a belongsTo foreign key that is not a slug with --relations', function (): void {
    PaperFake::fake(Post::class, ['listed' => ['author_slug' => ['john-doe']]]);

    $this->artisan('paper:validate', ['model' => [Post::class], '--relations' => true])
        ->assertFailed()
        ->expectsOutputToContain("listed.md: The 'author_slug' attribute");
});

it('still reports broken files when a related model cannot be read with --relations', function (): void {
    $postPath = PaperQueryBuilder::sourceFor(Post::class)->path;
    $authorPath = PaperQueryBuilder::sourceFor(Author::class)->path;

    PaperFake::fake(Post::class)->seed("$postPath/broken.md", "---\ntitle: [\n---\n", 1_000);
    PaperFake::fake(Author::class)->seed("$authorPath/broken.json", '{', 1_000);

    $this->artisan('paper:validate', ['model' => [Post::class], '--relations' => true])
        ->assertFailed()
        ->expectsOutputToContain('broken.md')
        ->expectsOutputToContain('Cannot check author_slug');
});

it('treats an empty foreign key as no reference with --relations', function (): void {
    PaperFake::fake(Post::class, ['orphan' => ['author_slug' => '']]);

    $this->artisan('paper:validate', ['model' => [Post::class], '--relations' => true])
        ->assertSuccessful();
});

it('ignores references to missing records without --relations', function (): void {
    PaperFake::fake(Post::class, ['dangling' => ['author_slug' => 'ghost']]);

    $this->artisan('paper:validate', ['model' => [Post::class]])
        ->assertSuccessful();
});

it('finds a referenced record that was added after the manifest was cached', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);

    $path = PaperQueryBuilder::sourceFor(Author::class)->path;
    $authors = PaperFake::fake(Author::class, ['old' => ['name' => 'Old']]);
    PaperFake::fake(Post::class, ['recent' => ['author_slug' => 'new']]);

    Author::all();
    $authors->seed("$path/new.json", '{"name": "New"}', 1_000);

    $this->artisan('paper:validate', ['model' => [Post::class], '--relations' => true])
        ->assertSuccessful();
});

it('leaves the cached content as it is', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);

    $path = PaperQueryBuilder::sourceFor(Author::class)->path;
    $authors = PaperFake::fake(Author::class, ['old' => ['name' => 'Old']]);

    Author::all();
    $authors->seed("$path/new.json", '{"name": "New"}', 1_000);

    $this->artisan('paper:validate', ['model' => [Author::class]])->assertSuccessful();

    $names = Author::pluck('name');

    expect($names->all())->toBe(['Old']);
});

it('reports every model rule a file breaks', function (): void {
    PaperFake::fake(RuledPost::class, ['broken' => ['status' => 'unknown', 'tags' => 'news']]);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertFailed()
        ->expectsOutputToContain('broken.md: The title field is required.')
        ->expectsOutputToContain('broken.md: The selected status is invalid.')
        ->expectsOutputToContain('broken.md: The tags field must be an array.');
});

it('accepts a list in a field with an array cast', function (): void {
    PaperFake::fake(RuledPost::class, ['tagged' => ['title' => 'Tagged', 'tags' => ['news']]]);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertSuccessful();
});

it('checks a numeric slug as text', function (): void {
    PaperFake::fake(RuledPost::class, ['2026' => ['title' => 'Year in review']]);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertSuccessful();
});

it('checks a field whose name is a number', function (): void {
    $path = PaperQueryBuilder::sourceFor(RuledPost::class)->path;
    PaperFake::fake(RuledPost::class)->seed("$path/yearly.md", "---\ntitle: Yearly\n2024: none\n---\n", 1_000);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertFailed()
        ->expectsOutputToContain('yearly.md: The 2024 field must be an array.');
});

it('reports only the files that share a unique value', function (): void {
    PaperFake::fake(RuledPost::class, [
        'first' => ['title' => 'Same'],
        'second' => ['title' => 'Same'],
        'third' => ['title' => 'Different'],
    ]);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertFailed()
        ->expectsOutputToContain('first.md: The title has already been taken.')
        ->expectsOutputToContain('second.md: The title has already been taken.')
        ->doesntExpectOutputToContain('third.md');
});

it('reports a value taken by a record of another model with the same slug', function (): void {
    PaperFake::fake(Page::class, ['about' => ['title' => 'About']]);
    PaperFake::fake(RuledPost::class, ['about' => ['title' => 'About us', 'alias' => 'about']]);

    $this->artisan('paper:validate', ['model' => [RuledPost::class]])
        ->assertFailed()
        ->expectsOutputToContain('about.md: The alias has already been taken.');
});

it('skips only the field that a broken file keeps from being checked', function (): void {
    $path = PaperQueryBuilder::sourceFor(RuledPost::class)->path;
    $adapter = PaperFake::fake(RuledPost::class, [
        'a' => ['title' => 'Alpha'],
        'b' => ['title' => 'Beta', 'status' => 'unknown'],
    ]);
    $adapter->seed("$path/broken.md", "---\ntitle: [\n---\n", 1_000);

    Artisan::call('paper:validate', ['model' => [RuledPost::class], '--json' => true]);
    $output = Artisan::output();
    $failures = json_decode($output, true);

    expect(array_column($failures, 'path'))->toBe([null, "$path/b.md", "$path/broken.md"])
        ->and($failures[0]['error'])->toStartWith('Cannot check title');
});

it('fails on a file that is never read because another claims its slug', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__validate_test__dupe.md', "---\ntitle: Read\n---\n");
    file_put_contents($dir.'/__validate_test__dupe.markdown', "---\ntitle: Ignored\n---\n");

    Post::resetPaperState();

    try {
        $this->artisan('paper:validate', ['model' => [Post::class]])
            ->assertFailed()
            ->expectsOutputToContain('__validate_test__dupe.markdown')
            ->run();
    } finally {
        @unlink($dir.'/__validate_test__dupe.md');
        @unlink($dir.'/__validate_test__dupe.markdown');
    }
});
