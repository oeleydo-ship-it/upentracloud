<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Databases\Enums\DatabaseEngine;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerTask;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;

beforeEach(function () {
    confirmedIdentity(); // these tests are about other things than the step-up check
    $this->ssh = FakeSshService::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

function opsScripts(FakeSshService $ssh): string
{
    return collect($ssh->scripts)->pluck('script')->implode("\n#----\n");
}

it('creates a MySQL database on the team server as a task', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $db = DatabaseInstance::withoutTeamScope()->sole();
    expect($db->name)->toBe('shop')
        ->and($db->engine)->toBe(DatabaseEngine::MySql)
        ->and($db->server_id)->toBe($this->server->id)
        ->and(opsScripts($this->ssh))->toContain('CREATE DATABASE `shop` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;')
        ->not->toContain('IF NOT EXISTS')
        ->toContain('mysql --protocol=socket')
        ->and(ServerTask::query()->where('server_id', $this->server->id)->value('name'))->toBe('Create database shop')
        ->and(AuditLog::query()->where('action', 'database.created')->exists())->toBeTrue();
});

it('sends SQL only inside the uploaded script, never as a command', function () {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop']);

    expect($this->ssh->commands)->toBe([])
        ->and(ServerTask::query()->value('output'))->not->toContain('CREATE DATABASE');
});

it('refuses invalid and reserved names', function (string $name, string $error) {
    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => $name])
        ->assertSessionHasErrors(['name' => $error]);

    expect(DatabaseInstance::withoutTeamScope()->count())->toBe(0)
        ->and($this->ssh->scripts)->toBe([]);
})->with([
    'uppercase' => ['Shop', 'Use lowercase letters, numbers and underscores, starting with a letter.'],
    'starts with digit' => ['1shop', 'Use lowercase letters, numbers and underscores, starting with a letter.'],
    'backtick' => ['shop`; DROP DATABASE mysql; --', 'Use lowercase letters, numbers and underscores, starting with a letter.'],
    'newline' => ["shop\nx", 'Use lowercase letters, numbers and underscores, starting with a letter.'],
    'too long' => [str_repeat('a', 33), 'Use lowercase letters, numbers and underscores, starting with a letter.'],
    'reserved mysql' => ['mysql', 'mysql is reserved. Choose another name.'],
    'reserved schema' => ['information_schema', 'information_schema is reserved. Choose another name.'],
    'reserved upentra' => ['upentra', 'upentra is reserved. Choose another name.'],
]);

it('refuses a database that already exists on the server', function () {
    DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop'])
        ->assertSessionHasErrors(['name' => 'shop already exists on this server.']);
});

it('refuses servers that are not ready', function () {
    $this->server->forceFill(['status' => ServerStatus::Provisioning])->save();

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop'])
        ->assertSessionHasErrors(['name' => 'The server must be ready before you can add databases.']);
});

it('removes the row and explains when the server task fails', function () {
    $this->ssh->respondTo('/CREATE DATABASE/', new CommandResult(1, "ERROR 1045 (28000): Access denied\n", false));

    $this->actingAs($this->owner)->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop'])
        ->assertSessionHasErrors(['name' => "Couldn't create shop on the server. It may already exist there; see the activity log for details."]);

    expect(DatabaseInstance::withoutTeamScope()->count())->toBe(0);
});

it('hides another team server and blocks viewers', function () {
    $other = Server::factory()->ready()->create();

    $this->actingAs($this->owner)->post("/servers/{$other->ulid}/databases", ['name' => 'shop'])->assertNotFound();
    $this->actingAs(serverMember($this->server, TeamRole::Viewer))->post("/servers/{$this->server->ulid}/databases", ['name' => 'shop'])->assertForbidden();

    expect(DatabaseInstance::withoutTeamScope()->count())->toBe(0);
});

it('drops a database only when its name is typed', function () {
    $db = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);
    $url = "/servers/{$this->server->ulid}/databases/{$db->ulid}";

    $this->actingAs($this->owner)->delete($url, ['confirm' => 'shopp'])->assertSessionHasErrors(['confirm' => 'Type the database name to delete it.']);
    expect($db->fresh())->not->toBeNull()->and($this->ssh->scripts)->toBe([]);

    $this->actingAs($this->owner)->delete($url, ['confirm' => 'shop'])->assertRedirect()->assertSessionHasNoErrors();
    expect(DatabaseInstance::withoutTeamScope()->count())->toBe(0)
        ->and(opsScripts($this->ssh))->toContain('DROP DATABASE IF EXISTS `shop`;')
        ->and(AuditLog::query()->where('action', 'database.deleted')->exists())->toBeTrue();
});

it('keeps the database when dropping it on the server fails', function () {
    $db = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);
    $this->ssh->respondTo('/DROP DATABASE/', new CommandResult(1, "ERROR\n", false));

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/databases/{$db->ulid}", ['confirm' => 'shop'])
        ->assertSessionHasErrors(['confirm' => "Couldn't delete shop on the server. See the activity log for details."]);

    expect($db->fresh())->not->toBeNull();
});

it('does not delete another server database through this server', function () {
    $otherServer = Server::factory()->ready()->create(['team_id' => $this->server->team_id]);
    $db = DatabaseInstance::factory()->create(['server_id' => $otherServer->id, 'team_id' => $this->server->team_id, 'name' => 'shop']);

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/databases/{$db->ulid}", ['confirm' => 'shop'])->assertNotFound();
    $this->actingAs(serverMember($this->server, TeamRole::Viewer))->delete("/servers/{$otherServer->ulid}/databases/{$db->ulid}", ['confirm' => 'shop'])->assertForbidden();

    expect($db->fresh())->not->toBeNull();
});

it('revokes every user\'s access before dropping a database, so a new one with that name starts clean', function () {
    $db = DatabaseInstance::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'name' => 'shop_db']);
    DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'shop_app']);
    DatabaseUser::factory()->create(['server_id' => $this->server->id, 'team_id' => $this->server->team_id, 'username' => 'other', 'engine' => DatabaseEngine::PostgreSql]);

    $this->actingAs($this->owner)->delete("/servers/{$this->server->ulid}/databases/{$db->ulid}", ['confirm' => 'shop_db'])->assertSessionHasNoErrors();

    expect(opsScripts($this->ssh))
        ->toContain("REVOKE IF EXISTS ALL PRIVILEGES ON `shop\\_db`.* FROM 'shop_app'@'%' IGNORE UNKNOWN USER;\nDROP DATABASE IF EXISTS `shop_db`;")
        ->not->toContain("FROM 'other'");
});
