<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\Attributes\Timestamps;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Contracts\DriverContract;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel as PaperModelContract;
use JacobJoergensen\LaravelPaper\Drivers\DriverRegistry;
use JacobJoergensen\LaravelPaper\Drivers\MarkdownDriver;
use JacobJoergensen\LaravelPaper\Exceptions\DuplicateSlugException;
use JacobJoergensen\LaravelPaper\Exceptions\FileParseException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidSlugException;
use JacobJoergensen\LaravelPaper\Paper;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Author;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\CountingAdapter;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Draft;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Page;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;

beforeEach(function (): void {
    Post::resetPaperState();
    Page::resetPaperState();
});

afterEach(function (): void {
    foreach (glob(base_path('tests/content/posts/__save_test__*')) ?: [] as $file) {
        @unlink($file);
    }

    foreach (glob(base_path('tests/content/pages/__json_save_test__*')) ?: [] as $file) {
        @unlink($file);
    }

    foreach (glob(base_path('tests/content/*/.paper-*')) ?: [] as $file) {
        @unlink($file);
    }

    File::deleteDirectory(base_path('tests/content/drafts'));
});

it('reads a hand-authored YAML list into an array-cast attribute', function (): void {
    $post = Post::find('hello-world');

    expect($post->tags)->toBe(['laravel', 'markdown']);
});

it('writes array-cast attributes as native structures, not JSON strings', function (): void {
    $post = new Post;
    $post->slug = '__save_test__cast';
    $post->title = 'Cast';
    $post->tags = ['php', 'laravel'];
    $post->save();

    $raw = file_get_contents(base_path('tests/content/posts/__save_test__cast.md'));

    expect($raw)->toContain('- php')->not->toContain('["')
        ->and(Post::find('__save_test__cast')->tags)->toBe(['php', 'laravel']);
});

it('reads a whole number float inside an array-cast field as a float', function (): void {
    $path = base_path('tests/content/posts/__save_test__rated.md');
    File::put($path, "---\ntitle: Rated\ntags:\n  rating: 4.0\n---\n\nBody.\n");

    expect(Post::find('__save_test__rated')->tags)->toBe(['rating' => 4.0]);
});

it('writes a whole number float inside an array-cast field as a float', function (): void {
    $post = new Post;
    $post->slug = '__save_test__rated_write';
    $post->title = 'Rated';
    $post->tags = ['rating' => 4.0];
    $post->save();

    $raw = file_get_contents(base_path('tests/content/posts/__save_test__rated_write.md'));

    expect($raw)->toContain('rating: 4.0');
});

it('writes a collection-cast field as a native structure', function (): void {
    $model = new class extends Post
    {
        protected function casts(): array
        {
            return ['tags' => AsCollection::class];
        }
    };

    $post = new $model;
    $post->slug = '__save_test__collection_write';
    $post->title = 'Collection';
    $post->tags = ['php', 'laravel'];
    $post->save();

    $raw = file_get_contents(base_path('tests/content/posts/__save_test__collection_write.md'));

    expect($raw)->toContain('- php')->not->toContain('["');
});

it('saves and deletes a model that declares a writer relation', function (): void {
    $model = new #[ContentPath('tests/content/drafts')] class extends Model implements PaperModelContract
    {
        use Paper;

        /**
         * @return BelongsToPaper<Author>
         */
        public function writer(): BelongsToPaper
        {
            return $this->belongsToPaper(Author::class);
        }
    };

    $draft = new $model;
    $draft->slug = 'written';
    $draft->title = 'Written';

    expect($draft->save())->toBeTrue()
        ->and($draft->delete())->toBeTrue()
        ->and(file_exists(base_path('tests/content/drafts/written.md')))->toBeFalse();
});

it('reads a hand-authored YAML list into a collection-cast field', function (): void {
    $model = new class extends Post
    {
        protected function casts(): array
        {
            return ['tags' => AsCollection::class];
        }
    };

    $path = base_path('tests/content/posts/__save_test__collection_read.md');
    File::put($path, "---\ntitle: Collection\ntags:\n  - php\n  - laravel\n---\n\nBody.\n");

    $post = $model::find('__save_test__collection_read');

    expect($post->tags->all())->toBe(['php', 'laravel']);
});

it('reads a hand-authored YAML map into a json:unicode cast field', function (): void {
    $model = new class extends Post
    {
        protected function casts(): array
        {
            return ['tags' => 'json:unicode'];
        }
    };

    $path = base_path('tests/content/posts/__save_test__unicode.md');
    File::put($path, "---\ntitle: Unicode\ntags:\n  city: Paris\n---\n\nBody.\n");

    $post = $model::find('__save_test__unicode');

    expect($post->tags)->toBe(['city' => 'Paris']);
});

it('reads a frontmatter list stored under an integer key', function (): void {
    $path = base_path('tests/content/posts/__save_test__integer_key.md');
    File::put($path, "---\ntitle: Integer Key\n2024:\n  - php\n---\n\nBody.\n");

    $post = Post::find('__save_test__integer_key');

    expect($post->getAttributes()[2024])->toBe(['php']);
});

it('leaves an array-cast field alone when the file value is not valid json', function (): void {
    $path = base_path('tests/content/posts/__save_test__scalar.md');
    File::put($path, "---\ntitle: Scalar Tags\ntags: laravel\n---\n\nBody.\n");

    $post = Post::find('__save_test__scalar');
    $post->title = 'Renamed';
    $post->save();

    expect(file_get_contents($path))->toContain('tags: laravel')
        ->and(Post::find('__save_test__scalar')->title)->toBe('Renamed');
});

it('writes and reads back a json model', function (): void {
    $page = new Page;
    $page->slug = '__json_save_test__';
    $page->title = 'Round Trip';
    $page->active = true;
    $page->save();

    $loaded = Page::find('__json_save_test__');

    expect($loaded)->not->toBeNull()
        ->and($loaded->title)->toBe('Round Trip')
        ->and($loaded->active)->toBeTrue();
});

it('creates a record that can be found right away', function (): void {
    $post = Post::create([
        'slug' => '__save_test__created',
        'title' => 'Created',
    ]);

    expect($post->exists)->toBeTrue()
        ->and(Post::find('__save_test__created')->title)->toBe('Created');
});

it('throws when creating without a slug', function (): void {
    Post::create(['title' => 'No Slug']);
})->throws(InvalidSlugException::class);

it('creates a record with the slug a creating listener sets', function (): void {
    Post::creating(fn (Post $post): string => $post->slug = '__save_test__listener');

    Post::create(['title' => 'From Listener']);

    $post = Post::find('__save_test__listener');

    expect($post?->title)->toBe('From Listener');
});

it('saves a date object without a cast as the date it holds', function (): void {
    $post = new Post(['slug' => '__save_test__date']);
    $post->date = Date::parse('2024-03-15');
    $post->save();

    $saved = Post::find('__save_test__date');

    expect($saved?->date)->toBe('2024-03-15');
});

it('refuses to save a model without a slug', function (): void {
    $post = new Post;
    $post->title = 'No Slug';

    expect($post->save())->toBeFalse();
});

it('returns the existing record or creates one with firstOrCreate', function (): void {
    $existing = Post::firstOrCreate(['slug' => 'hello-world'], ['title' => 'Ignored']);

    expect($existing->title)->toBe('Hello World');

    $created = Post::firstOrCreate(['slug' => '__save_test__foc'], ['title' => 'Made']);

    expect($created->title)->toBe('Made')
        ->and(Post::find('__save_test__foc'))->not->toBeNull();
});

it('updates the existing record or creates one with updateOrCreate', function (): void {
    $created = Post::updateOrCreate(['slug' => '__save_test__uoc'], ['title' => 'First']);

    expect($created->title)->toBe('First');

    Post::updateOrCreate(['slug' => '__save_test__uoc'], ['title' => 'Second']);

    expect(Post::find('__save_test__uoc')->title)->toBe('Second');
});

it('clears dirty state and records changes after saving', function (): void {
    $post = new Post;
    $post->slug = '__save_test__';
    $post->title = 'First';
    $post->save();

    expect($post->wasRecentlyCreated)->toBeTrue()
        ->and($post->isDirty())->toBeFalse();

    $post->title = 'Second';
    $post->save();

    expect($post->isDirty())->toBeFalse()
        ->and($post->wasChanged('title'))->toBeTrue()
        ->and($post->getOriginal('title'))->toBe('Second');
});

it('leaves the file alone and fires no update events when saving an unchanged record', function (): void {
    $path = base_path('tests/content/posts/__save_test__unchanged.md');
    file_put_contents($path, "---\ntitle: Unchanged\n---\n\nBody\n");
    touch($path, time() - 3600);
    clearstatcache();

    $modified = filemtime($path);
    $events = [];

    Post::updating(function () use (&$events): void {
        $events[] = 'updating';
    });

    Post::saved(function () use (&$events): void {
        $events[] = 'saved';
    });

    $saved = Post::find('__save_test__unchanged')->save();
    clearstatcache();

    expect($saved)->toBeTrue()
        ->and(filemtime($path))->toBe($modified)
        ->and($events)->toBe(['saved']);
});

it('mass updates only the records matching the query, bypassing fillable', function (): void {
    foreach (['a' => 'bulk', 'b' => 'bulk', 'c' => 'other'] as $key => $group) {
        $post = new Post;
        $post->slug = "__save_test__bulk_$key";
        $post->group = $group;
        $post->status = 'draft';
        $post->save();
    }

    $count = Post::where('group', 'bulk')->update(['status' => 'published']);

    expect($count)->toBe(2)
        ->and(Post::find('__save_test__bulk_a')->status)->toBe('published')
        ->and(Post::find('__save_test__bulk_c')->status)->toBe('draft');
});

it('stores the manifest once for a mass update, with every change in it', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);
    PaperFake::fake(Post::class, ['one' => [], 'two' => [], 'three' => []]);
    Post::all();

    $stored = 0;

    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$stored): void {
        if (is_array($event->value)) {
            $stored++;
        }
    });

    Post::query()->update(['title' => 'Changed']);
    app()->forgetScopedInstances();

    expect($stored)->toBe(1)
        ->and(Post::where('title', 'Changed')->count())->toBe(3);
});

it('shows each saved listener of a mass update the records saved before it', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);
    PaperFake::fake(Post::class, ['one' => [], 'two' => []]);

    $seen = [];

    Post::saved(function () use (&$seen): void {
        $seen[] = Post::where('title', 'Changed')->count();
    });

    Post::query()->update(['title' => 'Changed']);

    expect($seen)->toBe([1, 2]);
});

it('keeps the record queryable when the file delete fails', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);

    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/keeper.md', "---\ntitle: Keeper\n---\n", 1_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    $post = Post::findOrFail('keeper');
    $adapter->failDelete = true;

    expect($post->delete())->toBeFalse()
        ->and($post->exists)->toBeTrue()
        ->and(Post::find('keeper'))->not->toBeNull();
});

it('marks the model as not existing after a successful delete', function (): void {
    $post = new Post;
    $post->slug = '__save_test__';
    $post->title = 'Temp';
    $post->save();

    expect($post->exists)->toBeTrue();

    $post->delete();

    expect($post->exists)->toBeFalse();
});

it('deletes records by slug with destroy, given an array, several arguments, or a collection', function (): void {
    foreach (['one', 'two', 'three', 'four', 'five'] as $name) {
        Post::create(['slug' => '__save_test__'.$name, 'title' => 'Doomed']);
    }

    expect(Post::destroy(['__save_test__one', '__save_test__two', 'does-not-exist']))->toBe(2)
        ->and(Post::destroy('__save_test__three', '__save_test__four'))->toBe(2)
        ->and(Post::destroy(collect(['__save_test__five'])))->toBe(1)
        ->and(Post::where('title', 'Doomed')->count())->toBe(0);
});

it('still reports the file it removed after a delete', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__.markdown', "---\ntitle: Gone\n---\n\nBody\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__');

    expect($post->delete())->toBeTrue()
        ->and($post->getFilePath())->toEndWith('__save_test__.markdown');
});

it('moves the file when the slug changes', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__from.markdown', "---\ntitle: Moved\n---\n\nBody\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__from');
    $post->slug = '__save_test__to';

    expect($post->save())->toBeTrue()
        ->and(file_exists($dir.'/__save_test__to.markdown'))->toBeTrue()
        ->and(file_exists($dir.'/__save_test__from.markdown'))->toBeFalse()
        ->and(Post::find('__save_test__from'))->toBeNull();
});

it('renames a record when only the case of its slug changes', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__case.md', "---\ntitle: Case\n---\n\nBody\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__case');
    $post->slug = '__save_test__CASE';

    expect($post->save())->toBeTrue()
        ->and(glob($dir.'/__save_test__*'))->toBe([$dir.'/__save_test__CASE.md'])
        ->and(Post::find('__save_test__CASE')->title)->toBe('Case');
});

it('lists a record once after a case-only rename while the watcher is off', function (): void {
    config(['paper.watch' => false]);
    app()->forgetInstance(PaperManifest::class);

    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__case.md', "---\ntitle: Case\n---\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__case');
    $post->slug = '__save_test__CASE';
    $post->save();

    $slugs = Post::all()->pluck('slug')->all();

    expect(preg_grep('/^__save_test__/', $slugs))->toEqualCanonicalizing(['__save_test__CASE']);
});

it('renames a record when its slug only changes the case of a non-ASCII letter', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__Æble.md', "---\ntitle: Apple\n---\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__Æble');
    $post->slug = '__save_test__æble';

    expect($post->save())->toBeTrue()
        ->and(glob($dir.'/__save_test__*'))->toBe([$dir.'/__save_test__æble.md'])
        ->and(Post::find('__save_test__æble')?->title)->toBe('Apple');
});

it('rejects a slug that escapes or hides from the content directory when saving', function (string $slug): void {
    $post = new Post;
    $post->slug = $slug;
    $post->title = 'Nope';

    $post->save();
})->throws(InvalidSlugException::class)->with([
    'parent traversal' => '../../routes/web',
    'hidden file' => '.hidden',
]);

it('rejects a slug with a directory when the model does not read subdirectories', function (): void {
    $post = new Post;
    $post->slug = 'guides/unreachable';
    $post->title = 'Nope';

    $post->save();
})->throws(InvalidSlugException::class);

it('leaves the stored file alone when deleting a model that was never loaded', function (): void {
    $path = base_path('tests/content/posts/__save_test__kept.md');
    file_put_contents($path, "---\ntitle: Kept\n---\n");

    $post = new Post(['slug' => '__save_test__kept']);

    expect($post->delete())->toBeFalse()
        ->and(file_exists($path))->toBeTrue();
});

it('rejects path traversal when deleting', function (): void {
    $post = new Post;
    $post->slug = '../../config/app';
    $post->exists = true;

    $post->delete();
})->throws(InvalidSlugException::class);

it('saves a model whose slug is "0"', function (): void {
    $dir = base_path('tests/content/drafts');
    File::deleteDirectory($dir);

    Draft::resetPaperState();

    $draft = new Draft;
    $draft->slug = '0';
    $draft->title = 'Zero';

    expect($draft->save())->toBeTrue()
        ->and(Draft::find('0'))->not->toBeNull();
});

it('creates the content directory for the first record of a model with timestamps', function (): void {
    $dir = base_path('tests/content/__timestamped__');
    File::deleteDirectory($dir);

    $model = new #[Timestamps, ContentPath('tests/content/__timestamped__')] class extends PaperModel
    {
        protected $guarded = [];
    };

    try {
        expect(new $model(['slug' => 'first', 'title' => 'First'])->save())->toBeTrue()
            ->and($model::find('first')?->updated_at)->not->toBeNull();
    } finally {
        File::deleteDirectory($dir);
    }
});

it('creates the content directory when it does not exist', function (): void {
    $dir = base_path('tests/content/drafts');
    File::deleteDirectory($dir);

    Draft::resetPaperState();

    $draft = new Draft;
    $draft->slug = 'first-draft';
    $draft->title = 'First Draft';

    expect($draft->save())->toBeTrue()
        ->and(is_dir($dir))->toBeTrue()
        ->and(Draft::find('first-draft'))->not->toBeNull();
});

it('overwrites the existing .markdown file instead of creating a duplicate', function (): void {
    $dir = base_path('tests/content/posts');
    file_put_contents($dir.'/__save_test__.markdown', "---\ntitle: Original\n---\n\nBody\n");

    Post::resetPaperState();

    $post = Post::find('__save_test__');
    $post->title = 'Updated';

    expect($post->save())->toBeTrue()
        ->and(file_exists($dir.'/__save_test__.markdown'))->toBeTrue()
        ->and(file_exists($dir.'/__save_test__.md'))->toBeFalse()
        ->and(glob($dir.'/__save_test__*') ?: [])->toHaveCount(1);
});

it('refuses to move a record onto a slug another record already holds', function (): void {
    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/mover.md', "---\ntitle: Mover\n---\n", 1_000);
    $adapter->seed($path.'/taken.md', "---\ntitle: Taken\n---\n", 2_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    $post = Post::findOrFail('mover');
    $post->slug = 'taken';

    expect(fn (): bool => $post->save())->toThrow(DuplicateSlugException::class)
        ->and($adapter->read($path.'/taken.md'))->toContain('Taken');
});

it('refuses to create a record on a slug a file already holds', function (): void {
    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/taken.md', "---\ntitle: Taken\n---\n", 1_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    expect(fn (): Post => Post::create(['slug' => 'taken', 'title' => 'Nope']))
        ->toThrow(DuplicateSlugException::class)
        ->and($adapter->read($path.'/taken.md'))->toContain('Taken');
});

it('refuses to create a record on a slug another extension already holds', function (): void {
    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/taken.markdown', "---\ntitle: Taken\n---\n", 1_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    expect(fn (): Post => Post::create(['slug' => 'taken', 'title' => 'Nope']))
        ->toThrow(DuplicateSlugException::class)
        ->and($adapter->exists($path.'/taken.md'))->toBeFalse();
});

it('reports failure and leaves the record in place when the moved file cannot be deleted', function (): void {
    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/stuck.md', "---\ntitle: Stuck\n---\n", 1_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    $post = Post::findOrFail('stuck');
    $post->slug = 'unstuck';
    $adapter->undeletable = $path.'/stuck.md';

    expect($post->save())->toBeFalse()
        ->and($adapter->exists($path.'/unstuck.md'))->toBeFalse()
        ->and($adapter->exists($path.'/stuck.md'))->toBeTrue();
});

it('refuses a move onto a slug a file with another extension already holds', function (): void {
    $path = PaperQueryBuilder::sourceFor(Post::class)->path;
    $adapter = new CountingAdapter;
    $adapter->seed($path.'/old.markdown', "---\ntitle: Old\n---\n", 1_000);
    $adapter->seed($path.'/taken.md', "---\ntitle: Taken\n---\n", 2_000);
    PaperQueryBuilder::fake(Post::class, $adapter);

    $post = Post::findOrFail('old');
    $post->slug = 'taken';

    expect(fn (): bool => $post->save())->toThrow(DuplicateSlugException::class)
        ->and($adapter->exists($path.'/taken.markdown'))->toBeFalse();
});

it('leaves the stored file unchanged when the driver output is rejected', function (string $title): void {
    $driver = new class implements DriverContract
    {
        public function extensions(): array
        {
            return ['md'];
        }

        public function bodyColumn(): string
        {
            return 'content';
        }

        public function parse(string $contents): array
        {
            if (str_contains($contents, 'Unparseable')) {
                throw FileParseException::invalidYaml('rejected');
            }

            if (str_contains($contents, 'Unstorable')) {
                return ['title' => new DateTimeImmutable];
            }

            return new MarkdownDriver()->parse($contents);
        }

        public function body(string $contents): string
        {
            return new MarkdownDriver()->body($contents);
        }

        public function serialize(array $data): string
        {
            return new MarkdownDriver()->serialize($data);
        }
    };

    app(DriverRegistry::class)->register('rejecting', $driver::class);

    $model = new #[Driver('rejecting'), ContentPath('tests/content/__rejecting__')] class extends PaperModel {};
    $path = base_path('tests/content/__rejecting__/hello.md');

    $adapter = PaperFake::fake($model::class, ['hello' => ['title' => 'Hello']]);
    $stored = $adapter->read($path);

    $post = $model::find('hello');
    $post->title = $title;

    expect(fn (): bool => $post->save())->toThrow(FileParseException::class)
        ->and($adapter->read($path))->toBe($stored);
})->with(['Unparseable', 'Unstorable']);

it('keeps the slug out of a file written by a custom driver', function (): void {
    $driver = new class implements DriverContract
    {
        public function extensions(): array
        {
            return ['txt'];
        }

        public function bodyColumn(): ?string
        {
            return null;
        }

        public function body(string $contents): ?string
        {
            return null;
        }

        public function parse(string $contents): array
        {
            return json_decode($contents, true);
        }

        public function serialize(array $data): string
        {
            return json_encode($data);
        }
    };

    app(DriverRegistry::class)->register('verbatim', $driver::class);

    $model = new #[Driver('verbatim'), ContentPath('tests/content/__verbatim__')] class extends PaperModel {};
    $path = base_path('tests/content/__verbatim__/hello.txt');

    $adapter = PaperFake::fake($model::class, ['hello' => ['slug' => 'hello', 'title' => 'Hello']]);
    $faked = $adapter->read($path);

    $post = $model::find('hello');
    $post->title = 'Changed';
    $post->save();

    expect($faked)->toBe('{"title":"Hello"}')
        ->and($adapter->read($path))->toBe('{"title":"Changed"}');
});
