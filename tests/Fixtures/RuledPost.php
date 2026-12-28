<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures;

use Illuminate\Validation\Rules\Enum;
use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Attributes\Rules;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Rules\PaperUniqueRule;

#[ContentPath('tests/content/pages')]
#[Rules([
    'slug' => 'string',
    'title' => ['required', new PaperUniqueRule(RuledPost::class, 'title')],
    'alias' => new PaperUniqueRule(Page::class, 'slug'),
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
