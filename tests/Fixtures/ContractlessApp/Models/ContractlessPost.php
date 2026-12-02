<?php

declare(strict_types=1);

namespace JacobJoergensen\LaravelPaper\Tests\Fixtures\ContractlessApp\Models;

use Illuminate\Database\Eloquent\Model;
use JacobJoergensen\LaravelPaper\Attributes\ContentPath;
use JacobJoergensen\LaravelPaper\Paper;

#[ContentPath('tests/content/posts')]
final class ContractlessPost extends Model
{
    use Paper;
}
