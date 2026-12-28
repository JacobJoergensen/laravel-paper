<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidModelException;
use JacobJoergensen\LaravelPaper\Exceptions\PaperException;
use JacobJoergensen\LaravelPaper\Paper;
use ReflectionClass;

/**
 * @internal
 */
abstract class PaperCommand extends Command
{
    public function handle(): int
    {
        try {
            $models = $this->models();
        } catch (PaperException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        if ($models === []) {
            return self::INVALID;
        }

        $status = self::SUCCESS;

        foreach ($models as $model) {
            try {
                $this->runFor($model);
            } catch (PaperException $e) {
                $this->error(sprintf('%s: %s', $model, $e->getMessage()));
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    /**
     * @param  class-string<Model&PaperModel>  $model
     */
    abstract protected function runFor(string $model): void;

    /**
     * @return list<class-string<Model&PaperModel>>
     */
    private function models(): array
    {
        /**
         * @var list<string> $named
         */
        $named = $this->argument('model');

        return $named === [] ? $this->discover() : $this->named($named);
    }

    /**
     * @param  list<string>  $named
     * @return list<class-string<Model&PaperModel>>
     */
    private function named(array $named): array
    {
        $models = [];

        foreach ($named as $model) {
            if (! class_exists($model)) {
                $this->error(sprintf('%s does not exist.', $model));

                return [];
            }

            if (! $this->isPaperModel($model)) {
                $this->error(sprintf('%s is not a Paper model.', $model));

                return [];
            }

            $models[] = $model;
        }

        return $models;
    }

    /**
     * @return list<class-string<Model&PaperModel>>
     */
    private function discover(): array
    {
        /**
         * @var list<string> $paths
         */
        $paths = config('paper.model_paths');
        $filesystem = app(Filesystem::class);
        $files = [];

        foreach ($paths as $path) {
            $matched = is_dir($path) ? [$path] : glob($path, GLOB_ONLYDIR);
            $directories = $matched ?: [];

            if ($directories === []) {
                $this->error(sprintf('%s in paper.model_paths does not match a directory.', $path));

                return [];
            }

            foreach ($directories as $directory) {
                $files = [...$files, ...$filesystem->allFiles($directory)];
            }
        }

        $models = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $contents = $file->getContents();

            if (preg_match('/^namespace\s+([^;\s]+)\s*;/m', $contents, $matches) !== 1) {
                continue;
            }

            $class = $matches[1].'\\'.$file->getFilenameWithoutExtension();

            if ($this->isPaperModel($class)) {
                $models[] = $class;
            }
        }

        if ($models === []) {
            $this->error('No Paper models found in paper.model_paths.');
        }

        return array_values(array_unique($models));
    }

    /**
     * @phpstan-assert-if-true class-string<Model&PaperModel> $model
     */
    private function isPaperModel(string $model): bool
    {
        if (! is_subclass_of($model, Model::class) || ! new ReflectionClass($model)->isInstantiable()) {
            return false;
        }

        if (is_subclass_of($model, PaperModel::class)) {
            return true;
        }

        if (in_array(Paper::class, class_uses_recursive($model), true)) {
            throw InvalidModelException::missingContract($model);
        }

        return false;
    }
}
