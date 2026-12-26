<?php

declare(strict_types=1);

$count = (int) ($argv[1] ?? 0);
$seed = (int) ($argv[2] ?? 1);
$bodyKb = (int) ($argv[3] ?? 0);
$frontmatterKb = (int) ($argv[4] ?? 0);

$fixtures = __DIR__.'/.fixtures';
$dir = $fixtures.'/posts';
$manifest = $fixtures.'/.manifest';
$signature = $count.' '.$seed.' '.$bodyKb.' '.$frontmatterKb.' '.hash_file('xxh3', __FILE__);

$current = is_file($manifest) ? trim((string) file_get_contents($manifest)) : '';
$onDisk = count(glob($dir.'/post-*.md') ?: []);

if ($current === $signature && $onDisk === $count) {
    return;
}

foreach (['posts', 'authors', 'topics'] as $folder) {
    if (is_dir($fixtures.'/'.$folder)) {
        foreach (glob($fixtures.'/'.$folder.'/*') ?: [] as $stale) {
            @unlink($stale);
        }
    } else {
        mkdir($fixtures.'/'.$folder, 0777, true);
    }
}

mt_srand($seed);

/** @var non-empty-list<string> $words */
$words = explode(' ', 'lorem ipsum dolor sit amet consectetur adipiscing elit sed do eiusmod tempor incididunt ut labore et dolore magna aliqua enim ad minim veniam quis nostrud exercitation ullamco laboris');
$tags = [
    'laravel', 'php', 'markdown', 'content', 'flat-file',
    'eloquent', 'testing', 'design', 'performance', 'release',
];
$ratings = ['low', 'medium', 'high'];
$modifiedAt = time() - 60;

$authors = writeRecords($fixtures.'/authors', 'author', max(4, intdiv($count, 50)), $modifiedAt, $words);
$topics = writeRecords($fixtures.'/topics', 'topic', max(10, intdiv($count, 20)), $modifiedAt, $words);

for ($i = 1; $i <= $count; $i++) {
    $lines = ['---'];
    $lines[] = 'title: '.ucfirst($words[array_rand($words)]).' '.ucfirst($words[array_rand($words)]).' '.$i;
    $lines[] = 'published: '.(mt_rand(0, 9) < 7 ? 'true' : 'false');
    $lines[] = 'date: '.sprintf('2024-%02d-%02d', mt_rand(1, 12), mt_rand(1, 28));
    $lines[] = 'order: '.$i;
    $lines[] = 'tags: ['.pick($tags).']';
    $lines[] = 'topic_slugs: ['.pick($topics).']';

    if (mt_rand(0, 9) < 7) {
        $lines[] = 'author_slug: '.$authors[array_rand($authors)];
    }

    $rating = mt_rand(0, 2);

    if ($rating === 0) {
        $lines[] = 'rating: '.mt_rand(1, 5);
    } elseif ($rating === 1) {
        $lines[] = 'rating: "'.$ratings[array_rand($ratings)].'"';
    }

    $lines[] = 'featured: '.(mt_rand(0, 4) === 0 ? 'true' : 'false');

    if ($frontmatterKb > 0) {
        $lines[] = 'summary: "'.text($words, $frontmatterKb * 1024).'"';
    }

    $lines[] = '---';
    $lines[] = '';
    $lines[] = text($words, $bodyKb > 0 ? $bodyKb * 1024 : mt_rand(300, 2500));

    $path = $dir.'/'.sprintf('post-%05d', $i).'.md';

    file_put_contents($path, implode("\n", $lines)."\n");

    touch($path, $modifiedAt);
}

file_put_contents($manifest, $signature);

/**
 * @param  non-empty-list<string>  $words
 * @return list<string>
 */
function writeRecords(string $dir, string $prefix, int $count, int $modifiedAt, array $words): array
{
    $slugs = [];

    for ($i = 1; $i <= $count; $i++) {
        $slug = sprintf('%s-%04d', $prefix, $i);
        $title = ucfirst($words[array_rand($words)]).' '.$i;
        $featured = mt_rand(0, 4) === 0 ? 'true' : 'false';
        $path = $dir.'/'.$slug.'.md';

        file_put_contents($path, "---\ntitle: $title\nfeatured: $featured\n---\n");

        touch($path, $modifiedAt);

        $slugs[] = $slug;
    }

    return $slugs;
}

/**
 * @param  list<string>  $pool
 */
function pick(array $pool): string
{
    $picked = [];

    for ($n = mt_rand(1, 3); $n > 0; $n--) {
        $picked[] = $pool[array_rand($pool)];
    }

    return implode(', ', array_unique($picked));
}

/**
 * @param  non-empty-list<string>  $words
 */
function text(array $words, int $bytes): string
{
    $out = '';

    while (strlen($out) < $bytes) {
        $out .= $words[array_rand($words)].' ';
    }

    return rtrim($out);
}
