<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use JacobJoergensen\LaravelPaper\Benchmarks\BenchmarkAuthor;
use JacobJoergensen\LaravelPaper\Benchmarks\BenchmarkPost;
use JacobJoergensen\LaravelPaper\Benchmarks\BenchmarkTopic;
use JacobJoergensen\LaravelPaper\Benchmarks\CountingAdapter;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\StorageAdapters\LocalAdapter;

const WARMUP_RUNS = 5;

$app = require __DIR__.'/bootstrap.php';

$mode = $argv[1] ?? 'cold';
$shape = $argv[2] ?? 'where';
$samples = (int) ($argv[3] ?? 50);

$run = match ($shape) {
    'find' => static fn (): ?BenchmarkPost => BenchmarkPost::find('post-00001'),
    'where' => static fn (): Collection => BenchmarkPost::where('published', true)->get(),
    'count' => static fn (): int => BenchmarkPost::count(),
    'count-where' => static fn (): int => BenchmarkPost::where('published', true)->count(),
    'pluck' => static fn (): Collection => BenchmarkPost::pluck('title'),
    'paginate' => static fn (): LengthAwarePaginator => BenchmarkPost::paginate(),
    'bodies' => static fn (): Collection => BenchmarkPost::where('published', true)->pluck('content'),
    'page' => static function (): void {
        BenchmarkPost::find('post-00001');
        BenchmarkPost::where('published', true)->orderByDesc('date')->limit(5)->get();
        BenchmarkPost::count();
    },
    'inverse-eager' => static fn (): Collection => BenchmarkTopic::with('posts')->get(),
    'nested-where-has' => static function (): Collection {
        $featured = static fn (PaperQueryBuilder $topics): PaperQueryBuilder => $topics->where('featured', true);
        $inFeatured = static fn (PaperQueryBuilder $posts): PaperQueryBuilder => $posts->whereHas('topics', $featured);

        return BenchmarkAuthor::whereHas('posts', $inFeatured)->get();
    },
    'bulk-update' => static function (): int {
        $featured = BenchmarkPost::where('featured', true);

        return $featured->update(['revision' => hrtime(true)]);
    },
    'validate-relations' => static fn (): array => PaperQueryBuilder::forModel(BenchmarkPost::class)->validateFiles(relations: true),
    default => throw new InvalidArgumentException("unknown shape '$shape'"),
};

if ($shape === 'bulk-update') {
    @unlink(__DIR__.'/.fixtures/.manifest');
}

if ($mode === 'counts') {
    foreach ([BenchmarkPost::class, BenchmarkAuthor::class, BenchmarkTopic::class] as $model) {
        $adapter = PaperQueryBuilder::sourceFor($model)->adapter;
        assert($adapter instanceof LocalAdapter);

        PaperQueryBuilder::fake($model, new CountingAdapter($adapter));
    }

    $cacheWrites = 0;
    $cacheBytes = 0;

    $countWrite = static function (KeyWritten $event) use (&$cacheWrites, &$cacheBytes): void {
        $cacheWrites++;
        $cacheBytes += strlen(serialize($event->value));
    };

    app(Dispatcher::class)->listen(KeyWritten::class, $countWrite);

    $run();

    echo implode(' ', [...array_values(CountingAdapter::$counts), $cacheWrites, $cacheBytes]).PHP_EOL;

    return;
}

BenchmarkPost::query();

Carbon::now();

if ($mode !== 'warm') {
    $start = hrtime(true);
    $run();

    echo (hrtime(true) - $start).' '.memory_get_peak_usage(true).PHP_EOL;

    return;
}

for ($i = 0; $i < WARMUP_RUNS; $i++) {
    $run();
}

for ($i = 0; $i < $samples; $i++) {
    $start = hrtime(true);
    $run();

    echo (hrtime(true) - $start).' '.memory_get_peak_usage(true).PHP_EOL;
}
