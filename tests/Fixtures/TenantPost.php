<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures;

use JacobJoergensen\LaravelPaper\Attributes\Driver;
use JacobJoergensen\LaravelPaper\PaperModel;
use JacobJoergensen\LaravelPaper\Relations\BelongsToPaper;
use JacobJoergensen\LaravelPaper\Relations\HasManyPaper;

#[Driver('markdown')]
final class TenantPost extends PaperModel
{
    public static string $tenant = 'a';

    /** @var list<string> */
    protected $guarded = [];

    public function getContentPath(): string
    {
        return dirname(__DIR__).'/content/tenants/'.self::$tenant;
    }

    /**
     * @return BelongsToPaper<self>
     */
    public function parent(): BelongsToPaper
    {
        return $this->belongsToPaper(self::class, 'parent_slug');
    }

    /**
     * @return HasManyPaper<self>
     */
    public function children(): HasManyPaper
    {
        return $this->hasManyPaper(self::class, 'parent_slug');
    }
}
