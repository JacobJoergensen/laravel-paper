<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Rules
{
    /**
     * @param  array<array-key, list<object|string>|object|string>  $rules
     */
    public function __construct(
        public array $rules,
    ) {}
}
