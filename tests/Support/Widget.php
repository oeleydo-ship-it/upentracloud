<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;

/** Test-only tenant model. */
class Widget extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $table = 'test_widgets';

    protected $guarded = [];
}
