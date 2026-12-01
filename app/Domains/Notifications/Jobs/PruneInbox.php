<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Jobs;

use App\Domains\Notifications\Models\InboxNotice;

/** Daily: read notices go after 90 days, every notice after 180. */
final class PruneInbox
{
    public function handle(): void
    {
        do {
            $deleted = InboxNotice::withoutTeamScope()
                ->where(fn ($q) => $q
                    ->where(fn ($r) => $r->whereNotNull('read_at')->where('created_at', '<', now()->subDays(InboxNotice::KEEP_READ_DAYS)))
                    ->orWhere('created_at', '<', now()->subDays(InboxNotice::KEEP_DAYS)))
                ->limit(10_000)->delete();
        } while ($deleted > 0);
    }
}
