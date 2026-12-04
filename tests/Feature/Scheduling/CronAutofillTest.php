<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Scheduling\Models\CronJob;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    confirmedIdentity();
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->shop = Application::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'Shop', 'slug' => 'shop']);
    $this->web = Application::factory()->type(AppType::NextJs)->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'Web', 'slug' => 'web']);
});

it('gives the server Cron tab a ready-to-run command for each app', function () {
    $this->actingAs($this->owner)->get("/servers/{$this->server->ulid}?tab=cron")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cronApps.0.name', 'Shop')
            ->where('cronApps.0.command', "cd '/home/upentra/apps/shop/current' && php artisan list >> /dev/null 2>&1")
            ->where('cronApps.0.description', 'Artisan command for Shop')
            ->where('cronApps.1.command', "cd '/home/upentra/apps/web/current' && npm run >> /dev/null 2>&1"));
});

it('saves the filled-in command as it is', function () {
    $command = "cd '/home/upentra/apps/shop/current' && php artisan list >> /dev/null 2>&1";

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/cron-jobs", [
        'expression' => '0 * * * *', 'command' => $command, 'description' => 'Artisan command for Shop',
    ])->assertSessionHasNoErrors();

    expect(CronJob::query()->sole()->command)->toBe($command);
});

it('shows a Cron tab on the app page with only that app\'s jobs and a form filled in for it', function () {
    CronJob::query()->create(['team_id' => $this->server->team_id, 'server_id' => $this->server->id, 'expression' => '* * * * *',
        'command' => "cd '/home/upentra/apps/shop/current' && php artisan report:send", 'description' => null]);
    CronJob::query()->create(['team_id' => $this->server->team_id, 'server_id' => $this->server->id, 'expression' => '* * * * *',
        'command' => "cd '/home/upentra/apps/web/current' && npm run sync", 'description' => null]);

    $this->actingAs($this->owner)->get("/apps/{$this->shop->ulid}?tab=cron")->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cron.serverUlid', $this->server->ulid)
            ->has('cron.jobs', 1)
            ->where('cron.jobs.0.command', "cd '/home/upentra/apps/shop/current' && php artisan report:send")
            ->where('cron.app.command', "cd '/home/upentra/apps/shop/current' && php artisan list >> /dev/null 2>&1")
            ->where('cron.laravelApps.0.hasScheduler', false)
            ->where('cron.canManage', true));
});

it('lets viewers see the app\'s cron jobs but not change them', function () {
    $viewer = serverMember($this->server, TeamRole::Viewer);

    $this->actingAs($viewer)->get("/apps/{$this->shop->ulid}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('cron.canManage', false));

    $this->actingAs($viewer)->post("/servers/{$this->server->ulid}/cron-jobs", [
        'expression' => '* * * * *', 'command' => 'echo hi',
    ])->assertForbidden();
});
