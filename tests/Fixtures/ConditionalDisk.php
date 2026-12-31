<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures;

use BadMethodCallException;
use Illuminate\Filesystem\FilesystemAdapter;
use JacobJoergensen\LaravelPaper\Contracts\ConditionalWriteContract;
use JacobJoergensen\LaravelPaper\StorageAdapters\ConditionalWriteResult;

final class ConditionalDisk extends FilesystemAdapter implements ConditionalWriteContract
{
    public static function from(FilesystemAdapter $disk): self
    {
        return new self($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
    }

    public function readVersioned(string $path): ?array
    {
        $contents = $this->get($path);

        return $contents === null ? null : ['contents' => $contents, 'version' => $this->etag($contents)];
    }

    public function replaceIf(string $path, string $contents, ?string $version): ConditionalWriteResult
    {
        $current = $this->readVersioned($path);

        if ($version !== null && ($current['version'] ?? null) !== $version) {
            return ConditionalWriteResult::mismatch();
        }

        $this->put($path, $contents);

        return ConditionalWriteResult::written($this->etag($contents));
    }

    public function createIfMissing(string $path, string $contents, array $conflicts = []): never
    {
        throw new BadMethodCallException;
    }

    public function moveIf(
        string $from,
        string $to,
        string $contents,
        ?string $version,
        array $conflicts = [],
    ): never {
        throw new BadMethodCallException;
    }

    public function deleteIf(string $path, ?string $version): never
    {
        throw new BadMethodCallException;
    }

    private function etag(string $contents): string
    {
        return '"'.md5($contents).'"';
    }
}
