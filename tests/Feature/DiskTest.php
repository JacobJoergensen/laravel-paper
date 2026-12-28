<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Article;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DiskDoc;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToRetrieveMetadata;

beforeEach(function (): void {
    Article::resetPaperState();
    DiskDoc::resetPaperState();
    Storage::fake('paper');
});

it('reads, writes, and deletes through the configured disk', function (): void {
    $article = new Article;
    $article->slug = 'first';
    $article->title = 'First';
    $article->content = 'Body';
    $article->save();

    expect(Storage::disk('paper')->exists('articles/first.md'))->toBeTrue();

    $loaded = Article::find('first');

    expect($loaded)->not->toBeNull()
        ->and($loaded->title)->toBe('First');

    $loaded->delete();

    expect(Storage::disk('paper')->exists('articles/first.md'))->toBeFalse();
});

it('reports a disk relative file path, not an absolute one', function (): void {
    $article = new Article;
    $article->slug = 'first';

    expect($article->getFilePath())->toBe('articles/first.md');
});

it('reads nested subdirectories on a disk as multi-segment slugs', function (): void {
    Storage::disk('paper')->put('docs/index.md', "---\ntitle: Index\n---\n");
    Storage::disk('paper')->put('docs/guides/installation.md', "---\ntitle: Installation\n---\n");

    expect(DiskDoc::pluck('slug')->sort()->values()->toArray())->toBe(['guides/installation', 'index'])
        ->and(DiskDoc::find('guides/installation')?->title)->toBe('Installation');
});

it('saves a record and rereads it when the disk stops answering right after the write', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);

    $root = Storage::disk('paper')->path('');
    $local = new class($root) extends LocalFilesystemAdapter
    {
        public bool $down = false;

        public function write(string $path, string $contents, Config $config): void
        {
            parent::write($path, $contents, $config);

            $this->down = true;
        }

        public function lastModified(string $path): FileAttributes
        {
            return $this->down
                ? throw UnableToRetrieveMetadata::lastModified($path)
                : parent::lastModified($path);
        }

        public function fileExists(string $path): bool
        {
            return $this->down
                ? throw UnableToCheckFileExistence::forLocation($path)
                : parent::fileExists($path);
        }
    };

    Storage::disk('paper')->put('articles/first.md', "---\ntitle: First\n---\n");
    Storage::set('paper', new FilesystemAdapter(new Filesystem($local), $local));

    $article = Article::all()->sole();
    $article->title = 'Edited';

    $article->save();

    $local->down = false;

    $titles = Article::pluck('title');

    expect($titles->all())->toBe(['Edited']);
});
