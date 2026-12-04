<?php

declare(strict_types=1);

use App\Domains\Monitoring\Events\ServerWentOffline;
use App\Domains\Notifications\Models\NotificationChannel;
use App\Domains\Notifications\Services\WebhookUrl;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Http::fake();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->team = Team::query()->findOrFail($this->owner->current_team_id);
    onBusinessPlan($this->team);
    $this->server = Server::factory()->ready()->create(['team_id' => $this->team->id, 'name' => 'web-1']);
});

it('accepts only the services\' own https webhook addresses', function (string $type, string $url, bool $ok) {
    expect(WebhookUrl::allowed($type, $url))->toBe($ok);
})->with([
    ['slack', 'https://hooks.slack.com/services/T000/B000/XXXX', true],
    ['slack', 'https://hooks.slack.com/workflows/T000/A000/1/abc', true],
    ['discord', 'https://discord.com/api/webhooks/1/abc', true],
    ['discord', 'https://discordapp.com/api/webhooks/1/abc', true],
    ['slack', 'http://hooks.slack.com/services/T000/B000/XXXX', false],
    ['slack', 'https://hooks.slack.com:8443/services/T000/B000/XXXX', false],
    ['slack', 'https://user:pass@hooks.slack.com/services/T000', false],
    ['slack', 'https://hooks.slack.com.evil.test/services/T000', false],
    ['slack', 'https://hooks.slack.com/api/other', false],
    ['slack', 'https://169.254.169.254/latest/meta-data/', false],
    ['discord', 'https://127.0.0.1/api/webhooks/1/abc', false],
    ['discord', 'https://hooks.slack.com/services/T000/B000/XXXX', false],
    ['telegram', 'https://api.telegram.org/bot1/sendMessage', false],
]);

it('refuses to save a webhook channel pointing anywhere else', function () {
    $this->actingAs($this->owner)->post(route('teams.notifications.webhooks.store', $this->team->ulid), [
        'type' => 'slack', 'webhook_url' => 'https://169.254.169.254/latest/meta-data/', 'events' => ['server.offline'],
    ])->assertSessionHasErrors('webhook_url');

    $this->actingAs($this->owner)->post(route('teams.notifications.webhooks.store', $this->team->ulid), [
        'type' => 'discord', 'webhook_url' => 'https://internal.example.test/api/webhooks/1/x', 'events' => ['server.offline'],
    ])->assertSessionHasErrors('webhook_url');

    expect(NotificationChannel::withoutTeamScope()->whereIn('type', ['slack', 'discord'])->count())->toBe(0);

    $this->actingAs($this->owner)->post(route('teams.notifications.webhooks.store', $this->team->ulid), [
        'type' => 'slack', 'webhook_url' => 'https://hooks.slack.com/services/T000/B000/XXXX', 'events' => ['server.offline'],
    ])->assertSessionHasNoErrors();

    ServerWentOffline::dispatch($this->server->id);

    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://hooks.slack.com/services/T000/B000/XXXX'
        && str_contains($r['text'], 'web-1'));
});

it('never sends to a disallowed address saved before the check existed', function () {
    $channel = NotificationChannel::withoutTeamScope()->create([
        'team_id' => $this->team->id, 'type' => 'slack', 'user_id' => null,
        'config' => ['label' => 'Old', 'webhook_url' => 'http://127.0.0.1:6379/'],
    ]);
    $channel->subscriptions()->create(['event' => 'server.offline']);

    ServerWentOffline::dispatch($this->server->id);

    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '127.0.0.1'));
});
