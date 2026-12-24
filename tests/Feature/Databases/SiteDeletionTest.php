<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('retries failed cleanup, drops owned data, and ignores delayed duplicate deletions', function (AppType $type, DatabaseEngine $engine) {
    Queue::fake();
    $ssh = FakeSshService::install();
    $owner = User::factory()->withPersonalTeam()->create();
    $server = Server::factory()->ready()->create(['team_id' => $owner->current_team_id, 'postgres_installed_at' => now()]);
    $site = Application::factory()->type($type)->create(['server_id' => $server->id, 'team_id' => $server->team_id]);
    $other = DatabaseInstance::factory()->create(['server_id' => $server->id, 'team_id' => $server->team_id]);
    app(AppDatabaseProvisioner::class)->createAndAttach($site, $type, $engine, $owner, enforcePlan: false);
    expect(DatabaseInstance::withoutTeamScope()->where('application_id', $site->id)->count())->toBe(1)
        ->and(DatabaseUser::withoutTeamScope()->where('application_id', $site->id)->count())->toBe(1);
    app(DeleteApplication::class)->handle($site, $owner);
    $job = Queue::pushed(RemoveAppFromServer::class)->sole();
    $ssh->respondTo('/Inventory by exact Compose/', new CommandResult(1, 'cleanup incomplete', false));
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Server cleanup failed');
    expect($site->fresh()->trashed())->toBeTrue();

    $ssh->clearResponses();
    app()->call([$job, 'handle']);
    expect(Application::withoutTeamScope()->withTrashed()->find($site->id))->toBeNull()
        ->and(DatabaseInstance::withoutTeamScope()->where('application_id', $site->id)->exists())->toBeFalse()
        ->and(DatabaseUser::withoutTeamScope()->where('application_id', $site->id)->exists())->toBeFalse()
        ->and($other->fresh())->not->toBeNull();
    $calls = count($ssh->scripts);
    app()->call([$job, 'handle']);
    expect($ssh->scripts)->toHaveCount($calls);
})->with([
    'Laravel and MySQL' => [AppType::Laravel, DatabaseEngine::MySql],
    'Laravel and PostgreSQL' => [AppType::Laravel, DatabaseEngine::PostgreSql],
    'Node and PostgreSQL' => [AppType::Node, DatabaseEngine::PostgreSql],
]);
