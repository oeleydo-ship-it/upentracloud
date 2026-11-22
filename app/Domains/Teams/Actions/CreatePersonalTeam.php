<?php

declare(strict_types=1);

namespace App\Domains\Teams\Actions;

use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;

final class CreatePersonalTeam
{
    public function __construct(private readonly CreateTeam $createTeam) {}

    public function handle(User $user): Team
    {
        $firstName = Str::of($user->name)->trim()->explode(' ')->first() ?: $user->name;

        return $this->createTeam->handle($user, "{$firstName}'s team", personal: true);
    }
}
