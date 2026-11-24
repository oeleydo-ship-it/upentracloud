<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Models\User;

/** Every user on the platform, for the super admin. */
final class UserDirectory
{
    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function list(?string $q): array
    {
        $query = User::query()->withCount('teams')->latest('created_at')->latest('id');

        if ($q !== null) {
            $query->where(fn ($w) => $w->where('name', 'like', Page::like($q))->orWhere('email', 'like', Page::like($q)));
        }

        return Page::paginate($query, fn (User $user): array => [
            'ulid' => $user->ulid,
            'name' => $user->name,
            'email' => $user->email,
            'verified' => $user->email_verified_at !== null,
            'twoFactor' => $user->two_factor_confirmed_at !== null,
            'superAdmin' => $user->is_super_admin,
            'suspended' => false,
            'teams' => (int) $user->getAttribute('teams_count'),
            'createdAt' => $user->created_at?->toIso8601String(),
        ]);
    }
}
