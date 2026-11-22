<?php

declare(strict_types=1);

use App\Domains\SourceControl\Exceptions\SourceControlException;
use App\Domains\SourceControl\Services\GitHubClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function repoPayload(int $n): array
{
    return ['full_name' => "acme/repo-{$n}", 'private' => $n % 2 === 0, 'default_branch' => 'main'];
}

it('lists repositories across pages with the token', function () {
    Http::fake([
        'api.github.com/user/repos*' => Http::sequence()
            ->push(array_map(repoPayload(...), range(1, 100)))
            ->push(array_map(repoPayload(...), range(101, 105))),
    ]);

    $repos = (new GitHubClient('gho_token'))->repositories();

    expect($repos)->toHaveCount(105)
        ->and($repos[0])->toBe(['fullName' => 'acme/repo-1', 'private' => false, 'defaultBranch' => 'main']);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer gho_token')
        && str_contains($r->url(), 'per_page=100') && str_contains($r->url(), 'page=1'));
    Http::assertSentCount(2);
});

it('stops listing repositories at 300', function () {
    Http::fake(['api.github.com/user/repos*' => Http::response(array_map(repoPayload(...), range(1, 100)))]);

    expect((new GitHubClient('t'))->repositories())->toHaveCount(300);
    Http::assertSentCount(3);
});

it('lists branch names', function () {
    Http::fake(['api.github.com/repos/acme/shop/branches*' => Http::response([['name' => 'main'], ['name' => 'dev']])]);

    expect((new GitHubClient('t'))->branches('acme/shop'))->toBe(['main', 'dev']);
});

it('adds a read-only deploy key', function () {
    Http::fake(['api.github.com/repos/acme/shop/keys' => Http::response(['id' => 77], 201)]);

    expect((new GitHubClient('t'))->addDeployKey('acme/shop', 'Upentra: shop', 'ssh-ed25519 AAA'))->toBe(77);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r['title'] === 'Upentra: shop' && $r['key'] === 'ssh-ed25519 AAA' && $r['read_only'] === true);
});

it('creates a push webhook with a secret', function () {
    Http::fake(['api.github.com/repos/acme/shop/hooks' => Http::response(['id' => 99], 201)]);

    expect((new GitHubClient('t'))->createPushWebhook('acme/shop', 'https://upentra.test/webhooks/github/x', 'sekret'))->toBe(99);
    Http::assertSent(fn (Request $r) => $r['events'] === ['push'] && $r['active'] === true
        && $r['config'] === ['url' => 'https://upentra.test/webhooks/github/x', 'content_type' => 'json', 'secret' => 'sekret', 'insecure_ssl' => '0']);
});

it('removes deploy keys and webhooks', function () {
    Http::fake(['api.github.com/*' => Http::response(null, 204)]);

    $client = new GitHubClient('t');
    $client->removeDeployKey('acme/shop', 77);
    $client->deleteWebhook('acme/shop', 99);

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/keys/77'));
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/hooks/99'));
});

it('reads the latest commit of a branch', function () {
    Http::fake(['api.github.com/repos/acme/shop/commits/main' => Http::response(['sha' => 'abc123', 'commit' => ['message' => "Fix cart\n\nlong body"]])]);

    expect((new GitHubClient('t'))->latestCommit('acme/shop', 'main'))->toBe(['sha' => 'abc123', 'message' => 'Fix cart']);
});

it('asks the customer to reconnect when the token is rejected', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401)]);

    (new GitHubClient('t'))->branches('acme/shop');
})->throws(SourceControlException::class, 'Reconnect GitHub: the connection expired.');

it('explains a missing repository', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    (new GitHubClient('t'))->addDeployKey('acme/gone', 't', 'k');
})->throws(SourceControlException::class, "GitHub can't find acme/gone, or your connection can't manage it.");

it('treats an unreachable GitHub as a temporary failure', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    (new GitHubClient('t'))->branches('acme/shop');
})->throws(SourceControlException::class, "Couldn't reach GitHub. Try again in a minute.");
