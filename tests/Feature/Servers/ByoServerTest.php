<?php

declare(strict_types=1);

use App\Domains\Provisioning\Steps\WaitForSsh;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

beforeEach(fn () => Bus::fake([WaitForSsh::class]));

/** Create a BYO server through the API and return [server, plain token]. */
function createByo(TestCase $test, User $owner, string $ip = '127.0.0.1'): array
{
    $response = $test->actingAs($owner)->post('/servers', ['mode' => 'byo', 'name' => 'my-box', 'ipv4' => $ip]);
    $server = Server::withoutTeamScope()->latest('id')->firstOrFail();
    $response->assertRedirect("/servers/{$server->ulid}");

    $command = null;
    $test->actingAs($owner)->get("/servers/{$server->ulid}")
        ->assertInertia(function (AssertableInertia $page) use (&$command) {
            $command = $page->toArray()['flash']['byoCommand'] ?? null;
        });

    preg_match('#/byo/([A-Za-z0-9]{40})\.sh#', (string) $command, $m);

    return [$server, $m[1] ?? ''];
}

it('creates a pending BYO server and shows a one-time install command', function () {
    $owner = User::factory()->withPersonalTeam()->create();

    [$server, $token] = createByo($this, $owner);

    expect($server->mode)->toBe(ServerMode::Byo)
        ->and($server->status)->toBe(ServerStatus::Pending)
        ->and($server->ipv4)->toBe('127.0.0.1')
        ->and($token)->toHaveLength(40)
        ->and($server->fresh()->byo_token_hash)->toBe(hash('sha256', $token));
    Bus::assertNothingDispatched();
});

it('serves the bootstrap script with the public key and never the private key', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [$server, $token] = createByo($this, $owner);

    $script = $this->get("/byo/{$token}.sh")->assertOk()->assertHeader('Content-Type', 'text/x-shellscript; charset=utf-8')->getContent();

    expect($script)->toContain($server->sshKey?->public_key)
        ->not->toContain('PRIVATE KEY')
        ->toContain("/byo/{$token}/ready");
});

it('rejects unknown or expired tokens', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [, $token] = createByo($this, $owner);

    $this->get('/byo/'.str_repeat('x', 40).'.sh')->assertNotFound();

    $this->travel(61)->minutes();
    $this->get("/byo/{$token}.sh")->assertNotFound();
});

it('only accepts the ready call from the server it was issued for', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [$server, $token] = createByo($this, $owner, '198.51.100.7');

    $this->post("/byo/{$token}/ready")
        ->assertStatus(422)
        ->assertJson(['message' => 'Run the command on the server you added (198.51.100.7).']);

    expect($server->fresh()->status)->toBe(ServerStatus::Pending);
});

it('starts provisioning when the server calls in, and the token stops working', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [$server, $token] = createByo($this, $owner);

    $this->post("/byo/{$token}/ready")->assertOk();

    expect($server->fresh()->status)->toBe(ServerStatus::Connecting)
        ->and($server->fresh()->byo_token_hash)->toBeNull();
    Bus::assertDispatched(WaitForSsh::class);
    $this->get("/byo/{$token}.sh")->assertNotFound();
});

it('lets the owner check the connection after adding the key by hand', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [$server] = createByo($this, $owner);

    $this->actingAs($owner)->post("/servers/{$server->ulid}/connect")->assertRedirect();

    expect($server->fresh()->status)->toBe(ServerStatus::Connecting);
    Bus::assertDispatched(WaitForSsh::class);
});

it('can issue a new install command, which replaces the old one', function () {
    $owner = User::factory()->withPersonalTeam()->create();
    [$server, $old] = createByo($this, $owner);

    $this->actingAs($owner)->post("/servers/{$server->ulid}/byo-command")->assertRedirect();

    $this->get("/byo/{$old}.sh")->assertNotFound();
    expect($server->fresh()->byo_token_hash)->not->toBe(hash('sha256', $old));
});
