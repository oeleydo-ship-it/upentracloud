<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The user's stored sessions for the security page, newest first. Only the database
 * session driver can list them; other drivers return none.
 */
final class ListUserSessions
{
    /**
     * @return array<int, array{id: string, ip_address: ?string, agent: string, is_current: bool, last_active: string}>
     */
    public function handle(User $user, string $currentSessionId): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->orderByDesc('last_activity')
            ->limit(20)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $session): array => [
                // Never send real session ids to the page; they are bearer secrets.
                'id' => hash('sha256', (string) $session->id),
                'ip_address' => is_string($session->ip_address) ? $session->ip_address : null,
                'agent' => Str::limit((string) $session->user_agent, 120),
                'is_current' => hash_equals((string) $session->id, $currentSessionId),
                'last_active' => Carbon::createFromTimestamp((int) $session->last_activity)->diffForHumans(),
            ])
            ->values()
            ->all();
    }
}
