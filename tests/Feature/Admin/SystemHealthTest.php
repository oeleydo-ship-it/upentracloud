<?php

declare(strict_types=1);

use App\Domains\Platform\Health\CheckResult;
use App\Domains\Platform\Health\Checks\RedisCheck;
use App\Domains\Platform\Health\Checks\SchedulerCheck;
use App\Domains\Platform\Health\HealthCheck;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
});

/** The status and summary of one named check in the page props. */
function healthCheck(array $props, string $name): array
{
    return collect($props['report']['checks'])->firstWhere('name', $name);
}

it('opens the admin area on the health overview', function () {
    $this->actingAs($this->admin)->get('/admin')->assertRedirect('/admin/health');
});

it('reports each dependency and platform counts', function () {
    $team = Team::factory()->create();
    Server::factory()->ready()->create(['team_id' => $team->id]);
    Server::factory()->ready()->create(['team_id' => $team->id, 'status' => ServerStatus::Offline]);

    $response = $this->actingAs($this->admin)->get('/admin/health');

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/health')
        ->where('report.platform.users', User::query()->count())
        ->where('report.platform.teams', Team::query()->count())
        ->where('report.platform.deploymentsToday', 0)
        ->where('report.servers', ['ready' => 1, 'offline' => 1, 'failed' => 0, 'suspended' => 0])
        ->has('report.queues', 7));

    $props = $response->viewData('page')['props'];
    expect(collect($props['report']['checks'])->pluck('name')->all())->toBe(['Database', 'Redis', 'Horizon', 'Scheduler', 'Reverb', 'Failed jobs', 'Production config'])
        ->and(healthCheck($props, 'Database'))->toBe(['name' => 'Database', 'status' => 'ok', 'summary' => 'Responding']);
});

it('shows the scheduler as down until its heartbeat runs, then ok', function () {
    $props = $this->actingAs($this->admin)->get('/admin/health')->viewData('page')['props'];
    expect(healthCheck($props, 'Scheduler'))->toMatchArray(['status' => 'down', 'summary' => 'No scheduler run recorded yet']);

    SchedulerCheck::beat();

    $props = $this->actingAs($this->admin)->get('/admin/health')->viewData('page')['props'];
    expect(healthCheck($props, 'Scheduler'))->toMatchArray(['status' => 'ok', 'summary' => 'Ran 0 s ago']);

    Date::setTestNow(now()->addMinutes(4));
    $props = $this->actingAs($this->admin)->get('/admin/health')->viewData('page')['props'];
    expect(healthCheck($props, 'Scheduler'))->toMatchArray(['status' => 'down'])
        ->and(healthCheck($props, 'Scheduler')['summary'])->toStartWith('No scheduler run since ');
});

it('keeps rendering when one check fails, without its error message', function () {
    app()->bind(RedisCheck::class, fn () => new class implements HealthCheck
    {
        public function name(): string
        {
            return 'Redis';
        }

        public function run(): CheckResult
        {
            throw new RuntimeException('redis://user:secret@host');
        }
    });

    $response = $this->actingAs($this->admin)->get('/admin/health')->assertOk();
    $props = $response->viewData('page')['props'];

    expect(healthCheck($props, 'Redis'))->toBe(['name' => 'Redis', 'status' => 'down', 'summary' => 'Check failed: RuntimeException'])
        ->and(healthCheck($props, 'Database')['status'])->toBe('ok')
        ->and(json_encode($props))->not->toContain('secret@host');
});

it('counts failed jobs in the last day and shows the latest', function () {
    DB::table('failed_jobs')->insert([
        ['uuid' => 'u-new', 'connection' => 'redis', 'queue' => 'deployments', 'payload' => json_encode(['displayName' => 'App\\Jobs\\RunDeployment']), 'exception' => "RuntimeException: Build failed\n#0 /var/www/html/app.php(1)", 'failed_at' => now()->subHour()],
        ['uuid' => 'u-old', 'connection' => 'redis', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Jobs\\Other']), 'exception' => 'Oops', 'failed_at' => now()->subDays(2)],
    ]);

    $props = $this->actingAs($this->admin)->get('/admin/health')->viewData('page')['props'];

    expect(healthCheck($props, 'Failed jobs'))->toMatchArray(['status' => 'warning', 'summary' => '1 failed in 24 h'])
        ->and($props['report']['recentFailedJobs'])->toHaveCount(2)
        ->and($props['report']['recentFailedJobs'][0])->toMatchArray(['uuid' => 'u-new', 'queue' => 'deployments', 'job' => 'RunDeployment', 'error' => 'RuntimeException: Build failed']);
});
