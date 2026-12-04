<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Console;

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Services\TeamPlan;
use App\Domains\Marketplace\Jobs\StartTemplateSmokeTest;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateSmokeRun;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Nightly: installs every active template on the smoke server one at a time, checks it
 * answers on its sign-in page, and removes it (StartTemplateSmokeTest). Super admins get one
 * mail when any fail; Admin → Templates shows each template's last result.
 */
final class SmokeTestTemplatesCommand extends Command
{
    /** Longer than any one template's deploy wait (ready_timeout + the 15-minute grace). */
    public const STUCK_HOURS = 3;

    protected $signature = 'upentra:smoke-templates {--template=* : Only these template slugs}';

    protected $description = 'Install each marketplace template on the smoke server, check it answers, then remove it';

    public function handle(DeleteApplication $delete): int
    {
        $ulid = config('marketplace.smoke_server');

        if (! is_string($ulid) || $ulid === '') {
            $this->info("MARKETPLACE_SMOKE_SERVER isn't set; skipping.");

            return self::SUCCESS;
        }

        $server = Server::withoutTeamScope()->where('ulid', $ulid)->first();

        if ($server === null) {
            $this->error("MARKETPLACE_SMOKE_SERVER doesn't name a server.");

            return self::FAILURE;
        }

        $team = Team::query()->findOrFail($server->team_id);

        if (TeamPlan::for($team)->max_deploys_per_month !== null) {
            $this->error("The smoke server's team needs a plan with unlimited deploys.");

            return self::FAILURE;
        }

        // A run still going after this long was lost (a killed worker): close it.
        TemplateSmokeRun::query()->where('status', 'running')->where('started_at', '<', now()->subHours(self::STUCK_HOURS))
            ->get()->each(fn (TemplateSmokeRun $run) => $run->finish('failed', 'The check stopped without finishing.'));

        // Two batches on one server would delete each other's apps.
        if (TemplateSmokeRun::query()->where('status', 'running')->exists()) {
            $this->info('A smoke test is already running; try again when it has finished.');

            return self::SUCCESS;
        }

        // A job that crashed can leave its app behind: clear the server first.
        foreach (Application::withoutTeamScope()->where('server_id', $server->id)->where('name', 'like', 'smoke-%')->get() as $leftover) {
            $delete->handle($leftover, $team->owner);
            $this->line("  <comment>removed</comment> {$leftover->name}, left from an earlier run");
        }

        $slugs = array_filter((array) $this->option('template'));
        $ids = Template::query()->active()
            ->when($slugs !== [], fn ($q) => $q->whereIn('slug', $slugs))
            ->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        if ($ids === []) {
            $this->info('No templates to test.');

            return self::SUCCESS;
        }

        StartTemplateSmokeTest::dispatch((string) Str::uuid(), array_values($ids));
        $this->info(sprintf('Smoke testing %d %s on %s, one at a time.', count($ids), Str::plural('template', count($ids)), $server->name));

        return self::SUCCESS;
    }
}
