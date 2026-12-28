<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Console;

use Illuminate\Support\Str;
use JacobJoergensen\LaravelPaper\Cache\PaperManifest;
use JacobJoergensen\LaravelPaper\Exceptions\PaperException;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'paper:validate')]
final class ValidateCommand extends PaperCommand
{
    protected $signature = 'paper:validate
                            {model?* : Paper model classes, defaults to every model in paper.model_paths}
                            {--relations : Also report references to records that do not exist}
                            {--json : Print the failures as JSON instead of console output}';

    protected $description = 'Check that every content file is read, parses, hydrates, and passes the rules of its model';

    /**
     * @var list<array{model: string, path: string|null, error: string}>
     */
    private array $failures = [];

    public function handle(): int
    {
        $watch = config('paper.watch');
        config(['paper.watch' => true]);
        app()->forgetInstance(PaperManifest::class);

        try {
            $status = parent::handle();
        } finally {
            config(['paper.watch' => $watch]);
            app()->forgetInstance(PaperManifest::class);
        }

        if ($status === self::INVALID) {
            return $status;
        }

        if ($this->json()) {
            $this->line(json_encode($this->failures, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }

        return $this->failures === [] ? $status : self::FAILURE;
    }

    protected function runFor(string $model): void
    {
        try {
            $relations = $this->option('relations') === true;
            $result = PaperQueryBuilder::forModel($model)->validateFiles($relations);
        } catch (PaperException $e) {
            $this->record($model, null, $e->getMessage());

            return;
        }

        foreach ($result['failures'] as $failure) {
            $this->record($model, $failure['path'], $failure['error']);
        }

        if ($result['failures'] !== [] || $this->json()) {
            return;
        }

        if ($result['checked'] === 0) {
            $this->warn(sprintf('%s: no content files found.', $model));

            return;
        }

        $noun = Str::plural('file', $result['checked']);

        $this->info(sprintf('%s: %d %s valid.', $model, $result['checked'], $noun));
    }

    private function record(string $model, ?string $path, string $error): void
    {
        $this->failures[] = ['model' => $model, 'path' => $path, 'error' => $error];

        if (! $this->json()) {
            $this->error(sprintf('%s: %s', $path ?? $model, $error));
        }
    }

    private function json(): bool
    {
        return $this->option('json') === true;
    }
}
