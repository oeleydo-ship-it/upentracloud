<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

beforeEach(function () {
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
    $this->shop = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);
    $this->blog = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'blog']);
});

/** The one-time password flashed to the requester on their next page load. */
function flashedPassword(TestCase $test, User $user, Server $server): ?array
{
    $flash = null;
    $test->actingAs($user)->get("/servers/{$server->ulid}")
        ->assertInertia(function (AssertableInertia $page) use (&$flash) {
            $flash = $page->toArray()['flash']['databasePassword'] ?? null;
        });

    return $flash;
}

function userScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

it('creates a MySQL user with access to chosen databases and shows the password once', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", [
        'username' => 'shop_app', 'databases' => [$this->shop->ulid],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $user = DatabaseUser::withoutTeamScope()->sole();
    $password = $user->password;
    expect($password)->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and($user->databases()->pluck('name')->all())->toBe(['shop'])
        ->and(userScripts($this->ssh))
        ->toContain("CREATE USER 'shop_app'@'%' IDENTIFIED BY '{$password}';")
        ->not->toContain('IF NOT EXISTS')
        ->toContain("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'shop_app'@'%';")
        ->toContain("GRANT ALL PRIVILEGES ON `shop`.* TO 'shop_app'@'%';")
        ->not->toContain('ON `blog`')
        ->toContain('FLUSH PRIVILEGES;');

    expect(flashedPassword($this, $this->owner, $this->server))->toBe(['username' => 'shop_app', 'password' => $password])
        ->and(flashedPassword($this, $this->owner, $this->server))->toBeNull();
});

it('keeps the password out of commands, task output, audit and page props', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", ['username' => 'shop_app', 'databases' => []]);
    $password = DatabaseUser::withoutTeamScope()->sole()->password;
    flashedPassword($this, $this->owner, $this->server);

    $page = $this->actingAs($this->owner)->get("/servers/{$this->server->ulid}")->getContent();
    expect(json_encode($this->ssh->commands))->not->toContain($password)
        ->and(ServerTask::query()->pluck('output')->implode(''))->not->toContain($password)
        ->and(AuditLog::query()->pluck('changes')->toJson())->not->toContain($password)
        ->and($page)->not->toContain($password);
});

it('refuses bad usernames, duplicates and databases from another server', function () {
    $elsewhere = DatabaseInstance::factory()->create(['team_id' => $this->server->team_id]);
    DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'taken']);
    $url = "/servers/{$this->server->ulid}/database-users";

    $this->actingAs($this->owner)->post($url, ['username' => "x' OR '1", 'databases' => []])
        ->assertSessionHasErrors(['username' => 'Use lowercase letters, numbers and underscores, starting with a letter.']);
    $this->actingAs($this->owner)->post($url, ['username' => 'root', 'databases' => []])
        ->assertSessionHasErrors(['username' => 'root is reserved. Choose another name.']);
    $this->actingAs($this->owner)->post($url, ['username' => 'taken', 'databases' => []])
        ->assertSessionHasErrors(['username' => 'taken already exists on this server.']);
    $this->actingAs($this->owner)->post($url, ['username' => 'ok_user', 'databases' => [$elsewhere->ulid]])
        ->assertSessionHasErrors(['databases' => 'Choose databases on this server that use the same engine.']);

    expect(DatabaseUser::withoutTeamScope()->count())->toBe(1)
        ->and($this->ssh->scripts)->toBe([]);
});

it('removes the user row when creating it on the server fails', function () {
    $this->ssh->respondTo('/CREATE USER/', new CommandResult(1, "ERROR 1396\n", false));

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", ['username' => 'shop_app', 'databases' => []])
        ->assertSessionHasErrors(['username' => "Couldn't create shop_app on the server. It may already exist there; see the activity log for details."]);

    expect(DatabaseUser::withoutTeamScope()->count())->toBe(0)
        ->and(flashedPassword($this, $this->owner, $this->server))->toBeNull();
});

it('re-renders all grants when access changes', function () {
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app']);
    $user->databases()->attach($this->shop);

    $this->actingAs($this->owner)->put("/servers/{$this->server->ulid}/database-users/{$user->ulid}", ['databases' => [$this->blog->ulid]])
        ->assertRedirect()->assertSessionHasNoErrors();

    $script = userScripts($this->ssh);
    expect($user->databases()->pluck('name')->all())->toBe(['blog'])
        ->and($script)->toContain("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'shop_app'@'%';")
        ->toContain("GRANT ALL PRIVILEGES ON `blog`.* TO 'shop_app'@'%';")
        ->not->toContain('ON `shop`')
        ->not->toContain('IDENTIFIED BY');
});

it('keeps stored access unchanged when the server rejects new grants', function () {
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app']);
    $user->databases()->attach($this->shop);
    $this->ssh->respondTo('/GRANT/', new CommandResult(1, "ERROR\n", false));

    $this->actingAs($this->owner)->put("/servers/{$this->server->ulid}/database-users/{$user->ulid}", ['databases' => [$this->blog->ulid]])
        ->assertSessionHasErrors('databases');

    expect($user->databases()->pluck('name')->all())->toBe(['shop']);
});

it('rotates the password, stores the new one encrypted and shows it once', function () {
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app', 'password' => 'old-password']);
    $before = DB::table('database_users')->value('password');

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users/{$user->ulid}/rotate")
        ->assertRedirect()->assertSessionHasNoErrors();

    $new = $user->fresh()->password;
    expect($new)->not->toBe('old-password')->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and(DB::table('database_users')->value('password'))->not->toBe($before)->not->toContain($new)
        ->and(userScripts($this->ssh))->toContain("ALTER USER 'shop_app'@'%' IDENTIFIED BY '{$new}';")
        ->and(flashedPassword($this, $this->owner, $this->server))->toBe(['username' => 'shop_app', 'password' => $new])
        ->and(AuditLog::query()->where('action', 'database_user.password_rotated')->exists())->toBeTrue();
});

it('keeps the old password when rotation fails on the server', function () {
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app', 'password' => 'old-password']);
    $this->ssh->respondTo('/ALTER USER/', new CommandResult(1, "ERROR\n", false));

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users/{$user->ulid}/rotate")
        ->assertSessionHasErrors(['password' => "Couldn't change the password on the server. The old one still works."]);

    expect($user->fresh()->password)->toBe('old-password')
        ->and(flashedPassword($this, $this->owner, $this->server))->toBeNull();
});

it('deletes a user only when the username is typed', function () {
    $user = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app']);
    $user->databases()->attach($this->shop);
    $url = "/servers/{$this->server->ulid}/database-users/{$user->ulid}";

    $this->actingAs($this->owner)->delete($url, ['confirm' => 'nope'])->assertSessionHasErrors(['confirm' => 'Type the username to delete it.']);
    expect($user->fresh())->not->toBeNull();

    $this->actingAs($this->owner)->delete($url, ['confirm' => 'shop_app'])->assertRedirect()->assertSessionHasNoErrors();
    expect(DatabaseUser::withoutTeamScope()->count())->toBe(0)
        ->and(DB::table('database_user_grants')->count())->toBe(0)
        ->and(userScripts($this->ssh))->toContain("DROP USER IF EXISTS 'shop_app'@'%';");
});

it('hides other teams users and blocks viewers from every change', function () {
    $theirs = DatabaseUser::factory()->create();
    $mine = DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app']);
    $viewer = serverMember($this->server, TeamRole::Viewer);
    $base = "/servers/{$this->server->ulid}/database-users";

    $this->actingAs($this->owner)->post("/servers/{$theirs->server->ulid}/database-users/{$theirs->ulid}/rotate")->assertNotFound();
    $this->actingAs($this->owner)->post("{$base}/{$theirs->ulid}/rotate")->assertNotFound();
    $this->actingAs($viewer)->post($base, ['username' => 'x_user', 'databases' => []])->assertForbidden();
    $this->actingAs($viewer)->put("{$base}/{$mine->ulid}", ['databases' => []])->assertForbidden();
    $this->actingAs($viewer)->post("{$base}/{$mine->ulid}/rotate")->assertForbidden();
    $this->actingAs($viewer)->delete("{$base}/{$mine->ulid}", ['confirm' => 'shop_app'])->assertForbidden();

    expect($this->ssh->scripts)->toBe([]);
});

it('escapes the underscore wildcard in database grants', function () {
    $db = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'a_b']);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/database-users", ['username' => 'ab_user', 'databases' => [$db->ulid]])
        ->assertSessionHasNoErrors();

    expect(userScripts($this->ssh))->toContain("GRANT ALL PRIVILEGES ON `a\\_b`.* TO 'ab_user'@'%';");
});
