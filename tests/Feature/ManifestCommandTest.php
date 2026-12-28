<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\BrokenModel;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\ContractlessApp\Models\ContractlessPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\CountingAdapter;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DiscoveryApp\Models\DiscoveredPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Page;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;

function fakePostAdapter(string $model = Post::class): CountingAdapter
{
    $dir = PaperQueryBuilder::sourceFor($model)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($dir.'/cmd-1.md', "---\ntitle: One\n---\n", 1_000);
    $adapter->seed($dir.'/cmd-2.md', "---\ntitle: Two\n---\n", 2_000);
    PaperQueryBuilder::fake($model, $adapter);

    return $adapter;
}

it('warms the manifest so a later query serves from cache without reading files', function (): void {
    $adapter = fakePostAdapter();

    $this->artisan('paper:warm', ['model' => [Post::class]])->assertSuccessful();

    $adapter->reset();
    Post::all();

    expect($adapter->counts['read'])->toBe(0);
});

it('clears the manifest so a later query reads the files again', function (): void {
    $adapter = fakePostAdapter();

    $this->artisan('paper:warm', ['model' => [Post::class]])->assertSuccessful();
    $this->artisan('paper:clear', ['model' => [Post::class]])->assertSuccessful();

    $adapter->reset();
    Post::all();

    expect($adapter->counts['read'])->toBeGreaterThan(0);
});

it('refreshes by rebuilding the manifest and leaving it warm', function (): void {
    $adapter = fakePostAdapter();

    $this->artisan('paper:warm', ['model' => [Post::class]])->assertSuccessful();
    $adapter->reset();

    $this->artisan('paper:refresh', ['model' => [Post::class]])->assertSuccessful();
    $rebuildReads = $adapter->counts['read'];

    $adapter->reset();
    Post::all();

    expect($rebuildReads)->toBeGreaterThan(0)
        ->and($adapter->counts['read'])->toBe(0);
});

it('reports a single record in the singular', function (string $command, string $output): void {
    $this->artisan($command, ['model' => [Page::class]])
        ->assertSuccessful()
        ->expectsOutputToContain($output);
})->with([
    'warm' => ['paper:warm', 'warmed 1 record.'],
    'refresh' => ['paper:refresh', 'refreshed 1 record.'],
    'validate' => ['paper:validate', '1 file valid.'],
]);

it('covers the models in every directory a model path matches when none are named', function (): void {
    File::ensureDirectoryExists(base_path('modules/Blog/Models'));
    File::copyDirectory(dirname(__DIR__).'/Fixtures/DiscoveryApp/Models', base_path('modules/Shop/Models'));
    config(['paper.model_paths' => [base_path('modules/*/Models')]]);

    $this->artisan('paper:clear')
        ->assertSuccessful()
        ->expectsOutputToContain('DiscoveredPost: manifest cleared.');
});

it('reports a malformed file instead of failing with an unhandled exception', function (): void {
    $this->artisan('paper:warm', ['model' => [BrokenModel::class]])
        ->assertFailed()
        ->expectsOutputToContain('broken-yaml.md');
});

it('rejects the whole run when one argument is not a Paper model', function (string $model): void {
    $this->artisan('paper:warm', ['model' => [Post::class, $model]])
        ->assertExitCode(2)
        ->expectsOutputToContain('is not a Paper model');
})->with([
    'any other class' => stdClass::class,
    'the abstract base class' => PaperModel::class,
]);

it('rejects a named model that uses the Paper trait without the PaperModel interface', function (): void {
    $this->artisan('paper:warm', ['model' => [ContractlessPost::class]])
        ->assertExitCode(2)
        ->expectsOutputToContain(ContractlessPost::class.' is not a Paper model. Extend');
});

it('rejects a discovered model that uses the Paper trait without the PaperModel interface', function (): void {
    config(['paper.model_paths' => [dirname(__DIR__).'/Fixtures/ContractlessApp/Models']]);

    $this->artisan('paper:warm')
        ->assertExitCode(2)
        ->expectsOutputToContain(ContractlessPost::class.' is not a Paper model. Extend');
});

it('clears the manifest of the current request, not the one the console app was built in', function (): void {
    $adapter = fakePostAdapter();

    $this->artisan('paper:warm', ['model' => [Post::class]])->assertSuccessful();
    $this->app->forgetScopedInstances();
    Post::all();

    $this->artisan('paper:clear', ['model' => [Post::class]])->assertSuccessful();
    $adapter->reset();
    Post::all();

    expect($adapter->counts['read'])->toBeGreaterThan(0);
});

it('covers a model once when model paths overlap', function (): void {
    $app = dirname(__DIR__).'/Fixtures/DiscoveryApp';
    config(['paper.model_paths' => [$app, $app.'/Models']]);

    Artisan::call('paper:clear');
    $output = Artisan::output();

    expect(substr_count($output, 'manifest cleared.'))->toBe(1);
});

it('searches a model path with brackets in it', function (): void {
    $path = base_path('[client]/Models');
    File::ensureDirectoryExists($path);
    File::copy(dirname(__DIR__).'/Fixtures/DiscoveryApp/Models/DiscoveredPost.php', $path.'/DiscoveredPost.php');
    config(['paper.model_paths' => [$path]]);

    $this->artisan('paper:clear')->assertSuccessful();
});

it('names the model path that does not match a directory', function (): void {
    config(['paper.model_paths' => [dirname(__DIR__).'/Fixtures/DiscoveryApp/Models', 'missing/*/Models']]);

    $this->artisan('paper:warm')
        ->assertExitCode(2)
        ->expectsOutputToContain('missing/*/Models in paper.model_paths does not match a directory.');
});

it('fails instead of silently passing when the app has no Paper models', function (): void {
    config(['paper.model_paths' => [dirname(__DIR__).'/content']]);

    $this->artisan('paper:warm')
        ->assertExitCode(2)
        ->expectsOutputToContain('No Paper models found');
});

it('picks up content changed by a deploy when optimize runs', function (): void {
    config(['paper.watch' => false, 'paper.model_paths' => [dirname(__DIR__).'/Fixtures/DiscoveryApp/Models']]);
    app()->forgetInstance(PaperManifest::class);

    $path = PaperQueryBuilder::sourceFor(DiscoveredPost::class)->path.'/deployed.md';
    $adapter = new CountingAdapter;
    $adapter->seed($path, "---\ntitle: Before\n---\n", 1_000);
    PaperQueryBuilder::fake(DiscoveredPost::class, $adapter);

    DiscoveredPost::all();
    $adapter->seed($path, "---\ntitle: After\n---\n", 2_000);

    $this->artisan('optimize', ['--except' => 'config,events,routes,views'])->assertSuccessful();
    app()->forgetScopedInstances();

    expect(DiscoveredPost::find('deployed')?->title)->toBe('After');
});

it('clears the manifest when optimize:clear runs', function (): void {
    config(['paper.model_paths' => [dirname(__DIR__).'/Fixtures/DiscoveryApp/Models']]);
    $adapter = fakePostAdapter(DiscoveredPost::class);

    DiscoveredPost::all();

    $this->artisan('optimize:clear', ['--except' => 'config,cache,compiled,events,routes,views'])->assertSuccessful();
    $adapter->reset();
    DiscoveredPost::all();

    expect($adapter->counts['read'])->toBeGreaterThan(0);
});
