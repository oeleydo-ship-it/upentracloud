<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\SecurityEvent;
use App\Domains\Deployments\Jobs\RunDeployment;
use App\Domains\Deployments\Models\Deployment;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function pushPayload(array $overrides = []): array
{
    return [
        'ref' => 'refs/heads/main',
        'after' => '3f2a9c1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39',
        'deleted' => false,
        'head_commit' => ['message' => "Fix cart totals\n\nLonger description"],
        ...$overrides,
    ];
}

/** A fresh delivery ID per call unless one is given; '' sends no delivery header. */
function sendHook(Application $app, array $payload, string $event = 'push', ?string $secret = null, ?string $signature = null, ?string $delivery = null): TestResponse
{
    $body = json_encode($payload);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, $secret ?? $app->webhook_secret);

    return test()->call('POST', "/webhooks/github/{$app->ulid}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => $event,
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ...($delivery === '' ? [] : ['HTTP_X_GITHUB_DELIVERY' => $delivery ?? (string) Str::uuid()]),
    ], $body);
}

beforeEach(fn () => Queue::fake());

it('queues a deploy for a signed push to the app branch', function () {
    $app = Application::factory()->create(['branch' => 'main']);

    sendHook($app, pushPayload())->assertStatus(202)->assertJson(['status' => 'queued']);

    $deployment = Deployment::withoutTeamScope()->sole();
    expect($deployment->application_id)->toBe($app->id)
        ->and($deployment->trigger)->toBe('push')
        ->and($deployment->commit_sha)->toBe('3f2a9c1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39')
        ->and($deployment->commit_message)->toBe('Fix cart totals');
    Queue::assertPushed(RunDeployment::class);
});

it('rejects a push with a wrong or missing signature', function (?string $signature) {
    $app = Application::factory()->create();

    sendHook($app, pushPayload(), signature: $signature ?? '')->assertStatus(401);

    expect(Deployment::withoutTeamScope()->exists())->toBeFalse()
        ->and(SecurityEvent::query()->where('type', 'webhook.rejected')->exists())->toBeTrue();
})->with([
    'wrong' => ['sha256='.str_repeat('0', 64)],
    'missing' => [null],
    'sha1 style' => ['sha1=abc'],
]);

it("rejects a push signed with another app's secret", function () {
    $app = Application::factory()->create();
    $other = Application::factory()->create();

    sendHook($app, pushPayload(), secret: $other->webhook_secret)->assertStatus(401);
    expect(Deployment::withoutTeamScope()->exists())->toBeFalse();
});

it('ignores pushes that should not deploy', function (array $payload) {
    $app = Application::factory()->create(['branch' => 'main']);

    sendHook($app, pushPayload($payload))->assertStatus(202)->assertJson(['status' => 'ignored']);
    expect(Deployment::withoutTeamScope()->exists())->toBeFalse();
})->with([
    'another branch' => [['ref' => 'refs/heads/dev']],
    'a tag' => [['ref' => 'refs/tags/main']],
    'a deleted branch' => [['deleted' => true, 'after' => str_repeat('0', 40)]],
    'a branch that only ends in main' => [['ref' => 'refs/heads/not-main']],
]);

it('records but does not deploy pushes when auto-deploy is off', function () {
    $app = Application::factory()->create(['auto_deploy' => false]);

    sendHook($app, pushPayload())->assertStatus(202)->assertJson(['status' => 'recorded']);
    expect(Deployment::withoutTeamScope()->exists())->toBeFalse();
});

it('answers pings and ignores other events', function () {
    $app = Application::factory()->create();

    sendHook($app, ['zen' => 'Keep it simple.'], 'ping')->assertOk();
    sendHook($app, ['action' => 'opened'], 'pull_request')->assertStatus(202)->assertJson(['status' => 'ignored']);
    expect(Deployment::withoutTeamScope()->exists())->toBeFalse();
});

it('returns 404 for an unknown app', function () {
    $this->postJson('/webhooks/github/01JNOTAREALAPP000000000000', pushPayload())->assertNotFound();
});

it('does not need a session or CSRF token', function () {
    $app = Application::factory()->create();
    $this->app['env'] = 'production';

    sendHook($app, pushPayload())->assertStatus(202);
});

it('rate limits each app on its own, not everyone behind GitHub', function () {
    $busy = Application::factory()->create(['auto_deploy' => false]);
    $quiet = Application::factory()->create(['auto_deploy' => false]);

    for ($i = 0; $i < 60; $i++) {
        sendHook($busy, pushPayload())->assertStatus(202);
    }

    sendHook($busy, pushPayload())->assertStatus(429);
    sendHook($quiet, pushPayload())->assertStatus(202);
});

it('answers a repeated delivery without deploying', function () {
    $app = Application::factory()->create(['branch' => 'main']);
    $id = '72d3162e-cc78-11e3-81ab-4c9367dc0958';

    sendHook($app, pushPayload(), delivery: $id)->assertStatus(202);
    sendHook($app, pushPayload(), delivery: $id)->assertOk()->assertExactJson([
        'status' => 'duplicate',
        'message' => "Already received this delivery. GitHub's Redeliver reuses the delivery ID, so push again or deploy from the panel.",
    ]);

    expect(Deployment::withoutTeamScope()->count())->toBe(1);
});

it('rejects a signed push without a delivery id', function () {
    $app = Application::factory()->create(['branch' => 'main']);

    sendHook($app, pushPayload(), delivery: '')->assertStatus(400)->assertExactJson(['message' => 'Missing delivery ID.']);

    expect(Deployment::withoutTeamScope()->exists())->toBeFalse();
});

it('treats the same delivery id for two apps as separate', function () {
    $one = Application::factory()->create(['branch' => 'main']);
    $two = Application::factory()->create(['branch' => 'main']);

    sendHook($one, pushPayload(), delivery: 'same-id')->assertStatus(202);
    sendHook($two, pushPayload(), delivery: 'same-id')->assertStatus(202);

    expect(Deployment::withoutTeamScope()->count())->toBe(2);
});

it('lets GitHub redeliver a push that failed or was over the plan limit', function () {
    $app = Application::factory()->create(['branch' => 'main']);
    $id = 'a1b2c3d4-0000-11e3-81ab-4c9367dc0958';

    // The database or queue is down: GitHub sees a 500.
    $fail = true;
    Deployment::creating(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('database down');
        }
    });
    sendHook($app, pushPayload(), delivery: $id)->assertServerError();
    $fail = false;

    // The plan's monthly deploys are used up.
    Deployment::factory()->count(50)->create(['application_id' => $app->id]);
    sendHook($app, pushPayload(), delivery: $id)->assertStatus(202)->assertJson(['status' => 'skipped']);

    // After an upgrade (or next month), Redeliver deploys it.
    Deployment::withoutTeamScope()->delete();
    sendHook($app, pushPayload(), delivery: $id)->assertStatus(202)->assertJson(['status' => 'queued']);
});
