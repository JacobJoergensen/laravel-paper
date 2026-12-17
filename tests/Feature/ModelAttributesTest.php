<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\Contracts\DriverContract;
use JacobJoergensen\LaravelPaper\Contracts\PaperModel;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidDriverException;
use JacobJoergensen\LaravelPaper\Exceptions\InvalidModelException;
use JacobJoergensen\LaravelPaper\Paper;
use JacobJoergensen\LaravelPaper\PaperQueryBuilder;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\ContractlessApp\Models\ContractlessPost;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\Post;
use JacobJoergensen\LaravelPaper\Tests\Fixtures\PostCollection;

beforeEach(function (): void {
    Post::resetPaperState();
});

it('returns the collection declared with the #[CollectedBy] attribute', function (): void {
    $posts = Post::all();

    expect($posts)->toBeInstanceOf(PostCollection::class)
        ->and($posts->published())->toHaveCount(2);
});

it('excludes attributes declared with the #[Hidden] attribute from the array form', function (): void {
    $post = Post::find('hello-world');

    expect($post->toArray())
        ->toHaveKey('title')
        ->not->toHaveKey('order');
})->skip(! class_exists(Hidden::class), 'The #[Hidden] attribute requires Laravel 13.');

it('accepts only attributes listed in #[Fillable] when filling from an array', function (): void {
    $post = new Post;
    $post->fill([
        'slug' => 'allowed',
        'title' => 'Allowed',
        'secret' => 'Dropped',
    ]);

    expect($post->slug)->toBe('allowed')
        ->and($post->title)->toBe('Allowed')
        ->and($post->secret)->toBeNull();
})->skip(! class_exists(Fillable::class), 'The #[Fillable] attribute requires Laravel 13.');

it('resolves the driver on first use rather than when the model is constructed', function (): void {
    $model = new #[Driver('missing')] class extends Model implements PaperModel
    {
        use Paper;
    };

    expect(fn (): bool => $model->usesTimestamps())->toThrow(InvalidDriverException::class);
});

it('throws when resolving the driver of a model without the PaperModel interface', function (): void {
    expect(fn (): DriverContract => PaperQueryBuilder::driverFor(ContractlessPost::class))
        ->toThrow(InvalidModelException::class, ContractlessPost::class.' is not a Paper model');
});

it('throws when resolving the driver of a class that does not exist', function (): void {
    expect(fn (): DriverContract => PaperQueryBuilder::driverFor('App\Models\Missing'))
        ->toThrow(InvalidModelException::class, 'App\Models\Missing is not a Paper model');
});

it('throws when resolving the driver of a model that implements PaperModel without the Paper trait', function (): void {
    $model = new class extends Model implements PaperModel
    {
        public static function query(): PaperQueryBuilder
        {
            return PaperQueryBuilder::forModel(self::class);
        }

        public static function fromRecord(
            array $attributes,
            string $version,
            string $extension,
            string $path,
        ): static {
            return new self;
        }

        public function setPaperAggregate(string $column, bool|int $value): void {}

        public function guardPaperSource(): void {}

        public function paperRelations(): array
        {
            return [];
        }

        public function incrementEach(array $columns, array $extra = []): false|int
        {
            return false;
        }

        public function decrementEach(array $columns, array $extra = []): false|int
        {
            return false;
        }

        public function getContentPath(): string
        {
            return 'content';
        }

        public function getFilePath(): string
        {
            return '';
        }
    };

    expect(fn (): DriverContract => PaperQueryBuilder::driverFor($model::class))
        ->toThrow(InvalidModelException::class, 'or use the '.Paper::class.' trait');
});

it('rejects constructing a model that uses the Paper trait without the PaperModel interface', function (): void {
    expect(fn (): ContractlessPost => new ContractlessPost)
        ->toThrow(InvalidModelException::class, ContractlessPost::class.' is not a Paper model');
});
