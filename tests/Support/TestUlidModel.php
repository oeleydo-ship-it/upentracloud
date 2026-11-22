<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domains\Shared\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

class TestUlidModel extends Model
{
    use HasPublicUlid;

    protected $table = 'test_ulid_models';

    protected $guarded = [];
}
