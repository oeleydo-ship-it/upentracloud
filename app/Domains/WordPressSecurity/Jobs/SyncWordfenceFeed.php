<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Jobs;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\WordPressSecurity\Exceptions\WordfenceFeedFailed;
use App\Domains\WordPressSecurity\Intel\WordfenceFeed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Daily refresh of the Wordfence advisory data; records the outcome for the admin page. */
final class SyncWordfenceFeed implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct()
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('ssh');
    }

    public function handle(WordfenceFeed $feed, PlatformSettings $settings): void
    {
        // A successful sync records its own count and time; a failure keeps the old data.
        try {
            $feed->sync();
        } catch (WordfenceFeedFailed $e) {
            $settings->record(PlatformSettingKey::WordfenceSyncError, $e->getMessage());
        }
    }
}
