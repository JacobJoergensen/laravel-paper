<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures;

use Illuminate\Validation\Rules\Enum;
use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Rules;
use JacobJoergensen\LaravelPaper\PaperModel;

#[ContentPath('tests/content/ruled-posts')]
#[Rules([
    'slug' => 'string',
    'title' => 'required',
    'status' => new Enum(PostStatus::class),
    'tags' => ['array'],
    '2024' => 'array',
])]
final class RuledPost extends PaperModel
{
    protected function casts(): array
    {
        return ['tags' => 'array'];
    }
}
