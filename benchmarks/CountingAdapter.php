<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Benchmarks;

use JacobJoergensen\LaravelPaper\Contracts\ConditionalWriteContract;
use JacobJoergensen\LaravelPaper\Contracts\StorageAdapterContract;
use JacobJoergensen\LaravelPaper\StorageAdapters\ConditionalWriteResult;
use JacobJoergensen\LaravelPaper\StorageAdapters\LocalAdapter;

final class CountingAdapter implements ConditionalWriteContract, StorageAdapterContract
{
    /**
     * @var array{reads: int, stats: int, listings: int, writes: int}
     */
    public static array $counts = ['reads' => 0, 'stats' => 0, 'listings' => 0, 'writes' => 0];

    public function __construct(
        private readonly LocalAdapter $adapter,
    ) {}

    public function read(string $path): ?string
    {
        self::$counts['reads']++;

        return $this->adapter->read($path);
    }

    public function readVersioned(string $path): ?array
    {
        self::$counts['reads']++;

        return $this->adapter->readVersioned($path);
    }

    public function exists(string $path): bool
    {
        self::$counts['stats']++;

        return $this->adapter->exists($path);
    }

    public function lastModified(string $path): ?int
    {
        self::$counts['stats']++;

        return $this->adapter->lastModified($path);
    }

    public function listing(string $directory, array $extensions, bool $nested = false): array
    {
        self::$counts['listings']++;

        return $this->adapter->listing($directory, $extensions, $nested);
    }

    public function write(string $path, string $contents): bool
    {
        self::$counts['writes']++;

        return $this->adapter->write($path, $contents);
    }

    public function delete(string $path): bool
    {
        self::$counts['writes']++;

        return $this->adapter->delete($path);
    }

    public function createIfMissing(string $path, string $contents, array $conflicts = []): ConditionalWriteResult
    {
        self::$counts['writes']++;

        return $this->adapter->createIfMissing($path, $contents, $conflicts);
    }

    public function replaceIf(string $path, string $contents, ?string $version): ConditionalWriteResult
    {
        self::$counts['reads'] += $version === null ? 0 : 1;
        self::$counts['writes']++;

        return $this->adapter->replaceIf($path, $contents, $version);
    }

    public function moveIf(
        string $from,
        string $to,
        string $contents,
        ?string $version,
        array $conflicts = [],
    ): ConditionalWriteResult {
        self::$counts['reads'] += $version === null ? 0 : 1;
        self::$counts['writes']++;

        return $this->adapter->moveIf($from, $to, $contents, $version, $conflicts);
    }

    public function deleteIf(string $path, ?string $version): ConditionalWriteResult
    {
        self::$counts['reads'] += $version === null ? 0 : 1;
        self::$counts['writes']++;

        return $this->adapter->deleteIf($path, $version);
    }

    public function conditionalWriter(): ConditionalWriteContract
    {
        return $this;
    }

    public function cacheKey(string $path): string
    {
        return $this->adapter->cacheKey($path);
    }

    public function ensureDirectoryExists(string $path): void
    {
        $this->adapter->ensureDirectoryExists($path);
    }
}
