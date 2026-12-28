<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\ContentSource;
use JacobJoergensen\LaravelPaper\Drivers\MarkdownDriver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Testing\PaperFake;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\CountingAdapter;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\DateModel;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\RawModel;

beforeEach(function (): void {
    $this->timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Copenhagen');

    $manifest = new PaperManifest(new Repository(new ArrayStore), 60, 10, true);
    $adapter = new CountingAdapter;
    $source = new ContentSource($adapter, new MarkdownDriver, 'blog', false);
    $adapter->seed('blog/march.md', "---\ndate: 2024-03-15\n---\n", 1_000);
    $adapter->seed('blog/june.md', "---\ndate: '2025-06-20'\n---\n", 2_000);

    $this->adapter = $adapter;
    $this->raw = fn (): PaperQueryBuilder => new PaperQueryBuilder($source, $manifest, RawModel::class);
    $this->cast = fn (): PaperQueryBuilder => new PaperQueryBuilder($source, $manifest, DateModel::class);
});

afterEach(function (): void {
    date_default_timezone_set($this->timezone);
});

it('filters by year, month, day, and date', function (): void {
    expect(($this->raw)()->whereYear('date', 2024)->get()->pluck('slug')->all())->toBe(['march'])
        ->and(($this->raw)()->whereYear('date', '>', 2024)->get()->pluck('slug')->all())->toBe(['june'])
        ->and(($this->raw)()->whereMonth('date', 6)->get()->pluck('slug')->all())->toBe(['june'])
        ->and(($this->raw)()->whereDay('date', 15)->get()->pluck('slug')->all())->toBe(['march'])
        ->and(($this->raw)()->whereDate('date', '2024-03-15')->get()->pluck('slug')->all())->toBe(['march']);
});

it('accepts a Carbon value', function (): void {
    expect(($this->raw)()->whereDate('date', Carbon::parse('2024-03-15'))->get()->pluck('slug')->all())->toBe(['march'])
        ->and(($this->raw)()->whereYear('date', Carbon::parse('2025-01-01'))->get()->pluck('slug')->all())
        ->toBe(['june']);
});

it('gives the same answer whether the date column is cast or raw', function (): void {
    expect(($this->cast)()->whereYear('date', 2024)->get()->pluck('slug')->all())->toBe(['march'])
        ->and(($this->cast)()->whereMonth('date', 6)->get()->pluck('slug')->all())->toBe(['june'])
        ->and(($this->cast)()->whereDay('date', 15)->get()->pluck('slug')->all())->toBe(['march'])
        ->and(($this->cast)()->whereDate('date', '2024-03-15')->get()->pluck('slug')->all())->toBe(['march']);
});

it('excludes a record whose date cannot be parsed', function (): void {
    $this->adapter->seed('blog/broken.md', "---\ndate: banana\n---\n", 3_000);

    expect(($this->raw)()->count())->toBe(3)
        ->and(($this->raw)()->whereYear('date', 2024)->get()->pluck('slug')->all())->toBe(['march']);
});

it('compares a date column with a day written as text', function (): void {
    PaperFake::fake(DateModel::class, ['march' => ['date' => '2024-03-15'], 'june' => ['date' => '2025-06-20']]);

    $same = DateModel::where('date', '2024-03-15')->pluck('slug');
    $later = DateModel::where('date', '>', '2024-03-15')->pluck('slug');

    expect($same->all())->toBe(['march'])
        ->and($later->all())->toBe(['june']);
});

it('finds a record by its own date, whether the column is cast or raw', function (string $date): void {
    $cast = new class extends PaperModel
    {
        protected function casts(): array
        {
            return ['date' => 'datetime'];
        }
    };

    foreach ([$cast::class, RawModel::class] as $model) {
        $path = PaperQueryBuilder::sourceFor($model)->path;
        PaperFake::fake($model, [])->seed("$path/own.md", "---\ndate: $date\n---\n", 1_000);
    }

    $own = $cast::find('own')->date;

    $counts = fn (string $model): array => [
        'where' => $model::where('date', $own)->count(),
        'whereIn' => $model::whereIn('date', [$own])->count(),
        'whereBetween' => $model::whereBetween('date', [$own, $own])->count(),
    ];

    $found = ['where' => 1, 'whereIn' => 1, 'whereBetween' => 1];

    expect($counts($cast::class))->toBe($found)
        ->and($counts(RawModel::class))->toBe($found);
})->with([
    'a day' => '2024-07-15',
    'another timezone than the app' => '2024-07-15T10:30:00Z',
    'a fraction of a second' => '2024-07-15 10:30:00.25',
]);

it('compares a date column with a bare year', function (): void {
    PaperFake::fake(DateModel::class, ['march' => ['date' => '2024-03-15'], 'june' => ['date' => '2025-06-20']]);

    $slugs = DateModel::where('date', '>=', '2025')->pluck('slug');

    expect($slugs->all())->toBe(['june']);
});
