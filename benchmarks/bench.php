<?php

declare(strict_types=1);

const PROCESS_SAMPLES = 15;
const WARM_SAMPLES = 50;
const PRIMING_RUNS = 2;

const SHAPES = [
    'find' => 'find($slug)',
    'where' => 'where()->get()',
    'bodies' => 'read every body',
    'count' => 'count()',
    'count-where' => 'where()->count()',
    'pluck' => 'pluck($column)',
    'paginate' => 'paginate(15)',
    'page' => 'page of 3 queries',
    'inverse-eager' => 'with() on a hasManyPaperByList',
    'nested-where-has' => 'nested whereHas()',
    'validate-relations' => 'validateFiles(relations: true)',
    'bulk-update' => 'where()->update()',
];

if (! is_dir(__DIR__.'/.opcache')) {
    mkdir(__DIR__.'/.opcache', 0777, true);
}

$seed = (int) (getenv('BENCH_SEED') ?: '1');
$counts = [100, 1000, 5000];

$rows = [];

foreach ($counts as $count) {
    generate($count, $seed);

    $rows[] = measure('find', $count, 'cold');
    $rows[] = measure('find', $count, 'hot');
    $rows[] = measure('where', $count, 'cold');
    $rows[] = measure('where', $count, 'hot');
    $rows[] = measure('where', $count, 'warm');
    $rows[] = measure('bodies', $count, 'hot');
    $rows[] = measure('count', $count, 'cold');
    $rows[] = measure('count-where', $count, 'hot');
    $rows[] = measure('pluck', $count, 'hot');
    $rows[] = measure('paginate', $count, 'cold');
    $rows[] = measure('paginate', $count, 'hot');
    $rows[] = measure('paginate', $count, 'warm');
    $rows[] = measure('page', $count, 'hot');
    $rows[] = measure('inverse-eager', $count, 'hot');
    $rows[] = measure('nested-where-has', $count, 'hot');
    $rows[] = measure('validate-relations', $count, 'hot');
    $rows[] = measure('bulk-update', $count, 'hot');
}

generate(10000, $seed);

$rows[] = measure('find', 10000, 'cold');
$rows[] = measure('find', 10000, 'hot');
$rows[] = measure('where', 10000, 'cold');
$rows[] = measure('where', 10000, 'hot');

generate(1000, $seed);

$io = [];

foreach (SHAPES as $shape => $label) {
    progress("I/O / $label / 1000 / hot");
    $io[$label] = ioCounts($shape, true);
}

$fixtures = ['1KB body' => [1, 0], '50KB body' => [50, 0], '10KB frontmatter' => [0, 10]];

$cold = [];
$hot = [];
$manifests = [];

foreach ($fixtures as $fixture => [$bodyKb, $frontmatterKb]) {
    generate(1000, $seed, $bodyKb, $frontmatterKb);

    progress("validation / $fixture / cold");
    $cold[$fixture] = coldStats('where');

    progress("validation / $fixture / hot");
    $hot[$fixture] = hotStats('where');

    $manifests[$fixture] = ioCounts('where', false)['cacheBytes'];
}

$sections = ioSection($io, 1000).validationSection($cold, $hot, $manifests, 1000);

writeResults($rows, $sections, $seed, $counts);

progress('done — benchmarks/RESULTS.md');

function generate(int $count, int $seed, int $bodyKb = 0, int $frontmatterKb = 0): void
{
    run(escapeshellarg(__DIR__.'/generate.php').' '.$count.' '.$seed.' '.$bodyKb.' '.$frontmatterKb);
}

/**
 * @return array{reads: int, stats: int, listings: int, writes: int, cacheWrites: int, cacheBytes: int}
 */
function ioCounts(string $shape, bool $hot): array
{
    flushStore();

    if ($hot) {
        sample('where', 'hot');
        sample($shape, 'hot');
    }

    $output = run(escapeshellarg(__DIR__.'/child.php').' counts '.$shape);
    $line = trim((string) end($output));

    if (preg_match('/^(\d+) (\d+) (\d+) (\d+) (\d+) (\d+)$/', $line, $matches) !== 1) {
        fwrite(STDERR, "unexpected I/O output for $shape: ".implode(PHP_EOL, $output).PHP_EOL);
        exit(1);
    }

    return [
        'reads' => (int) $matches[1],
        'stats' => (int) $matches[2],
        'listings' => (int) $matches[3],
        'writes' => (int) $matches[4],
        'cacheWrites' => (int) $matches[5],
        'cacheBytes' => (int) $matches[6],
    ];
}

/**
 * @param  key-of<SHAPES>  $shape
 * @param  'cold'|'hot'|'warm'  $cache
 * @return array{0: string, 1: int, 2: string, 3: array{median: float, min: float, p90: float, peak: float}}
 */
function measure(string $shape, int $files, string $cache): array
{
    $label = SHAPES[$shape];

    progress("$label / $files / $cache");

    $stats = match ($cache) {
        'cold' => coldStats($shape),
        'hot' => hotStats($shape),
        'warm' => warmStats($shape),
    };

    return [$label, $files, $cache, $stats];
}

/**
 * @return array{median: float, min: float, p90: float, peak: float}
 */
function coldStats(string $shape): array
{
    $samples = [];

    for ($i = 0; $i < PROCESS_SAMPLES; $i++) {
        flushStore();
        $samples[] = sample($shape, 'cold')[0];
    }

    return stats($samples);
}

/**
 * @return array{median: float, min: float, p90: float, peak: float}
 */
function warmStats(string $shape): array
{
    return stats(sample($shape, 'warm'));
}

/**
 * @return array{median: float, min: float, p90: float, peak: float}
 */
function hotStats(string $shape): array
{
    flushStore();
    prime($shape);

    $samples = [];

    for ($i = 0; $i < PROCESS_SAMPLES; $i++) {
        if ($shape === 'bulk-update') {
            prime('count');
        }

        $samples[] = sample($shape, 'hot')[0];
    }

    return stats($samples);
}

function prime(string $shape): void
{
    for ($i = 0; $i < PRIMING_RUNS; $i++) {
        sample($shape, 'hot');
    }
}

function flushStore(): void
{
    $data = dirname(__DIR__).'/storage/framework/cache/data';

    foreach (['/*/*/*', '/*/*', '/*'] as $depth) {
        foreach (glob($data.$depth) ?: [] as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }
    }

    $compiled = dirname(__DIR__).'/bootstrap/cache/paper-manifest-*.php';

    foreach (glob($compiled) ?: [] as $file) {
        unlink($file);
    }
}

/**
 * @return list<array{0: int, 1: int}>
 */
function sample(string $shape, string $mode): array
{
    $count = $mode === 'warm' ? WARM_SAMPLES : 1;
    $output = run(escapeshellarg(__DIR__.'/child.php').' '.$mode.' '.$shape.' '.$count);

    $pairs = [];

    foreach ($output as $line) {
        if (preg_match('/^(\d+) (\d+)$/', trim($line), $matches) === 1) {
            $pairs[] = [(int) $matches[1], (int) $matches[2]];
        }
    }

    return $pairs;
}

/**
 * @return list<string>
 */
function run(string $arguments): array
{
    $flags = '-d opcache.enable_cli=1 -d '.escapeshellarg('opcache.file_cache='.__DIR__.'/.opcache');

    $output = [];
    $code = 0;

    exec(escapeshellarg(PHP_BINARY).' '.$flags.' '.$arguments, $output, $code);

    if ($code !== 0) {
        fwrite(STDERR, 'command failed: '.$arguments.PHP_EOL.implode(PHP_EOL, $output).PHP_EOL);
        exit(1);
    }

    return $output;
}

/**
 * @param  list<array{0: int, 1: int}>  $pairs
 * @return array{median: float, min: float, p90: float, peak: float}
 */
function stats(array $pairs): array
{
    $times = array_map(static fn (array $pair): int => $pair[0], $pairs);
    $peaks = array_map(static fn (array $pair): int => $pair[1], $pairs);

    sort($times);
    sort($peaks);

    return [
        'median' => median($times) / 1e6,
        'min' => $times[0] / 1e6,
        'p90' => percentile($times, 0.9) / 1e6,
        'peak' => median($peaks) / (1024 * 1024),
    ];
}

/**
 * @param  list<int>  $sorted
 */
function median(array $sorted): float
{
    $middle = intdiv(count($sorted), 2);

    if (count($sorted) % 2 === 1) {
        return (float) $sorted[$middle];
    }

    return ($sorted[$middle - 1] + $sorted[$middle]) / 2;
}

/**
 * @param  list<int>  $sorted
 */
function percentile(array $sorted, float $quantile): float
{
    $rank = (int) ceil($quantile * count($sorted)) - 1;

    return (float) $sorted[max(0, min($rank, count($sorted) - 1))];
}

/**
 * @param  list<array{0: string, 1: int, 2: string, 3: array{median: float, min: float, p90: float, peak: float}}>  $rows
 * @param  list<int>  $counts
 */
function writeResults(array $rows, string $sections, int $seed, array $counts): void
{
    $body = "# Benchmark results\n\n";
    $body .= machineBlock($seed, $counts);
    $body .= "\nCold runs measure a fresh PHP process with an empty application cache. Page cache and PHP opcache stay warm, so this is a first request after a deploy, not a bare-metal disk read.\n";
    $body .= "\nHot runs measure a fresh process against a manifest already compiled for opcache. Here opcache loads it from its file cache; under FPM it stays in shared memory, which is faster.\n";

    $body .= "\n";
    $body .= "| shape | files | cache | median | min | p90 | peak MB |\n";
    $body .= "|-------|------:|-------|-------:|----:|----:|--------:|\n";

    foreach ($rows as [$shape, $files, $cache, $stat]) {
        $body .= sprintf(
            "| %s | %s | %s | %s | %s | %s | %s |\n",
            $shape,
            number_format($files),
            $cache,
            ms($stat['median']),
            ms($stat['min']),
            ms($stat['p90']),
            number_format($stat['peak'], 1)
        );
    }

    file_put_contents(__DIR__.'/RESULTS.md', $body.$sections);
}

/**
 * @param  array<string, array{reads: int, stats: int, listings: int, writes: int, cacheWrites: int, cacheBytes: int}>  $io
 */
function ioSection(array $io, int $files): string
{
    $body = "\n## I/O per run\n\n";
    $body .= sprintf("One hot run over %s files, counted at the storage adapter and the cache store:\n\n", number_format($files));
    $body .= "| shape | file reads | stats | listings | file writes | cache writes | KB to cache |\n";
    $body .= "|-------|-----------:|------:|---------:|------------:|-------------:|------------:|\n";

    foreach ($io as $shape => $counts) {
        $body .= sprintf(
            "| %s | %s | %s | %s | %s | %s | %s |\n",
            $shape,
            number_format($counts['reads']),
            number_format($counts['stats']),
            number_format($counts['listings']),
            number_format($counts['writes']),
            number_format($counts['cacheWrites']),
            number_format($counts['cacheBytes'] / 1024, 1),
        );
    }

    return $body;
}

/**
 * @param  array<string, array{median: float, min: float, p90: float, peak: float}>  $cold
 * @param  array<string, array{median: float, min: float, p90: float, peak: float}>  $hot
 * @param  array<string, int>  $manifests
 */
function validationSection(array $cold, array $hot, array $manifests, int $files): string
{
    $fixtures = array_keys($manifests);
    $baseline = $fixtures[0];

    $body = "\n## File-size validation\n\n";
    $body .= sprintf("`where()->get()` over %s files, and the manifest a cold run stores:\n\n", number_format($files));
    $body .= '| | '.implode(' | ', $fixtures)." |\n";
    $body .= '|-|'.str_repeat('--:|', count($fixtures))."\n";

    foreach (['cold' => $cold, 'hot' => $hot] as $cache => $stats) {
        $cells = array_map(static fn (string $fixture): string => ms($stats[$fixture]['median']), $fixtures);
        $body .= "| $cache | ".implode(' | ', $cells)." |\n";
    }

    $sizes = array_map(static fn (int $bytes): string => number_format($bytes / 1024).' KB', $manifests);
    $body .= '| manifest | '.implode(' | ', $sizes)." |\n\n";

    foreach (array_slice($fixtures, 1) as $fixture) {
        $ratio = $hot[$fixture]['median'] / $hot[$baseline]['median'];
        $relevant = $ratio >= 1.5 ? 'is' : 'is not';

        $body .= sprintf("%s %s decision-relevant on the hot path (%.2f×).\n", ucfirst($fixture), $relevant, $ratio);
    }

    return $body;
}

/**
 * @param  list<int>  $counts
 */
function machineBlock(int $seed, array $counts): string
{
    $jitSetting = (string) ini_get('opcache.jit');
    $jit = $jitSetting === '' || $jitSetting === '0' || $jitSetting === 'disable' ? 'off' : 'on';
    $fileCounts = implode(' / ', array_map(static fn (int $c): string => number_format($c), $counts));

    $lines = [
        '- Generated '.date('Y-m-d'),
        '- PHP '.PHP_VERSION." (opcache: on via shared file cache, jit: $jit)",
        '- OS '.php_uname('s').' '.php_uname('r'),
        '- CPU '.(getenv('BENCH_CPU') ?: php_uname('m')),
        '- Storage '.(getenv('BENCH_STORAGE') ?: 'unspecified'),
        '- RAM '.(getenv('BENCH_RAM') ?: 'unspecified'),
        '- Paper watch off, so cold and hot rows take the production path',
        '- Fixture seed '.$seed.', process samples '.PROCESS_SAMPLES.', warm samples '.WARM_SAMPLES,
        '- File counts '.$fileCounts.' (+ 10,000 cold and hot)',
    ];

    return implode("\n", $lines)."\n";
}

function ms(float $value): string
{
    return number_format($value, 1);
}

function progress(string $message): void
{
    fwrite(STDERR, '› '.$message.PHP_EOL);
}
