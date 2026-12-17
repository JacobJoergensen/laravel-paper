<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Contracts;

use JacobJoergensen\LaravelPaper\StorageAdapters\ConditionalWriteResult;

/**
 * @internal
 */
interface ConditionalWriteContract
{
    /**
     * @return array{contents: string, version: string}|null
     */
    public function readVersioned(string $path): ?array;

    /**
     * @param  list<string>  $conflicts
     */
    public function createIfMissing(string $path, string $contents, array $conflicts = []): ConditionalWriteResult;

    public function replaceIf(string $path, string $contents, ?string $version): ConditionalWriteResult;

    /**
     * @param  list<string>  $conflicts
     */
    public function moveIf(
        string $from,
        string $to,
        string $contents,
        ?string $version,
        array $conflicts = [],
    ): ConditionalWriteResult;

    public function deleteIf(string $path, ?string $version): ConditionalWriteResult;
}
