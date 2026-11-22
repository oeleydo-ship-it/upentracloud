<?php

declare(strict_types=1);

namespace App\Domains\Shared\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Gives a model a public `ulid` identifier used in URLs and the API,
 * so numeric primary keys never leave the application.
 *
 * The ULID is assigned when a new instance is constructed rather than in a
 * `creating` listener, so it is set even when model events are faked or muted.
 * Models hydrated from the database overwrite it with the stored value.
 *
 * @mixin Model
 */
trait HasPublicUlid
{
    public function initializeHasPublicUlid(): void
    {
        if (! $this->exists && blank($this->getAttribute('ulid'))) {
            $this->setAttribute('ulid', (string) Str::ulid());
        }
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
