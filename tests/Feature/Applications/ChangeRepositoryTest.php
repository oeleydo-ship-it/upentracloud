<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Deployments\Support\GitCredentials;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Domains\Teams\Enums\TeamRole;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

const REPO_TOKEN = 'ghp_SuperSecretToken1234567890';

beforeEach(function () {
    confirmedIdentity();
    $this->ssh = FakeSshService::install();
});

function repoMember(Application $app, TeamRole $role): User
{
    $user = User::factory()->create();
    Team::query()->whereKey($app->team_id)->sole()->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $app->team_id])->save();

    return $user;
}

function changeRepo(Application $app, array $input, ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? appOwner($app))->from("/apps/{$app->ulid}")
        ->put("/apps/{$app->ulid}/repository", [
            'repository_url' => 'https://github.com/acme/other.git',
            'branch' => 'main',
            ...$input,
        ]);
}

it('changes the repository address, branch and token, and records it without the token', function () {
    $app = Application::factory()->create(['branch' => 'main', 'pending_commit_sha' => str_repeat('a', 40)]);

    changeRepo($app, ['repository_url' => 'https://gitlab.com/acme/shop.git', 'branch' => 'release/v2', 'repository_token' => REPO_TOKEN])
        ->assertRedirect("/apps/{$app->ulid}")->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->repository_url)->toBe('https://gitlab.com/acme/shop.git')
        ->and($app->branch)->toBe('release/v2')
        ->and($app->repository_token)->toBe(REPO_TOKEN)
        ->and($app->pending_commit_sha)->toBeNull()
        // Stored encrypted.
        ->and(DB::table('applications')->where('id', $app->id)->value('repository_token'))->not->toContain(REPO_TOKEN);

    $log = AuditLog::query()->where('action', 'app.repository_changed')->sole();
    expect($log->changes['branch'])->toEqual(['from' => 'main', 'to' => 'release/v2'])
        ->and($log->changes['access'])->toBe('token replaced')
        ->and(json_encode($log->changes))->not->toContain(REPO_TOKEN);
});

it('keeps the saved token when the field is left blank, and clears it on request', function () {
    $app = Application::factory()->create();
    $app->forceFill(['repository_token' => REPO_TOKEN])->save();

    changeRepo($app, ['repository_token' => '', 'branch' => 'develop'])->assertSessionHasNoErrors();
    expect($app->fresh()->repository_token)->toBe(REPO_TOKEN)
        ->and($app->fresh()->branch)->toBe('develop');

    changeRepo($app, ['clear_token' => true])->assertSessionHasNoErrors();
    expect($app->fresh()->repository_token)->toBeNull()
        ->and(AuditLog::query()->where('action', 'app.repository_changed')->latest('id')->first()->changes['access'])->toBe('token removed');
});

it('never sends the token to the browser', function () {
    $app = Application::factory()->create();
    $app->forceFill(['repository_token' => REPO_TOKEN])->save();

    $this->actingAs(appOwner($app))->get("/apps/{$app->ulid}?tab=settings")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('app.hasRepositoryToken', true))
        ->assertDontSee(REPO_TOKEN)
        ->assertDontSee(rawurlencode(REPO_TOKEN));

    changeRepo($app, [])->assertDontSee(REPO_TOKEN);
    expect(json_encode($app->fresh()->toArray()))->not->toContain(REPO_TOKEN);
});

it('rejects addresses, branches and tokens git could misread', function (array $input, string $field) {
    $app = Application::factory()->create(['repository_url' => 'https://github.com/acme/shop.git', 'branch' => 'main']);

    changeRepo($app, $input)->assertSessionHasErrors($field);

    expect($app->fresh()->repository_url)->toBe('https://github.com/acme/shop.git')
        ->and($app->fresh()->branch)->toBe('main');
})->with([
    'http address' => [['repository_url' => 'http://github.com/acme/shop.git'], 'repository_url'],
    'local path' => [['repository_url' => '/srv/repos/shop'], 'repository_url'],
    'file protocol' => [['repository_url' => 'file:///etc'], 'repository_url'],
    'option' => [['repository_url' => '--upload-pack=touch /tmp/x'], 'repository_url'],
    'credentials in the url' => [['repository_url' => 'https://user:pass@github.com/acme/shop.git'], 'repository_url'],
    'missing branch' => [['branch' => ''], 'branch'],
    'branch option' => [['branch' => '--upload-pack=x'], 'branch'],
    'branch with dots' => [['branch' => 'a..b'], 'branch'],
    'branch ending in .lock' => [['branch' => 'main.lock'], 'branch'],
    'branch with a dot part' => [['branch' => 'feature/.hidden'], 'branch'],
    'branch ending in a slash' => [['branch' => 'feature/'], 'branch'],
    'branch with spaces' => [['branch' => 'my branch'], 'branch'],
    'short token' => [['repository_token' => 'abc'], 'repository_token'],
    'token with spaces' => [['repository_token' => 'ghp_abc def ghi'], 'repository_token'],
    'token with an ssh address' => [['repository_url' => 'git@github.com:acme/shop.git', 'repository_token' => REPO_TOKEN], 'repository_token'],
]);

it('accepts git@ addresses, and drops a saved token for them', function () {
    $app = Application::factory()->create();
    $app->forceFill(['repository_token' => REPO_TOKEN])->save();

    changeRepo($app, ['repository_url' => 'git@gitlab.com:acme/shop.git'])->assertSessionHasNoErrors();

    expect($app->fresh()->repository_url)->toBe('git@gitlab.com:acme/shop.git')
        ->and($app->fresh()->repository_token)->toBeNull();
});

it('lets developers change it but not viewers or other teams', function () {
    $app = Application::factory()->create(['branch' => 'main']);

    changeRepo($app, ['branch' => 'dev'], repoMember($app, TeamRole::Viewer))->assertForbidden();
    changeRepo($app, ['branch' => 'dev'], User::factory()->withPersonalTeam()->create())->assertNotFound();
    expect($app->fresh()->branch)->toBe('main');

    changeRepo($app, ['branch' => 'dev'], repoMember($app, TeamRole::Developer))->assertSessionHasNoErrors();
    expect($app->fresh()->branch)->toBe('dev');
});

it('refuses marketplace apps', function () {
    $app = Application::factory()->create(['source' => 'template', 'repository_url' => null]);

    changeRepo($app, [])->assertSessionHasErrors('repository_url');
});

it('keeps a GitHub-linked app linked while the address names the same repository', function () {
    Http::fake();
    $app = Application::factory()->create([
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_provider' => 'github', 'repository_full_name' => 'acme/shop',
    ]);
    $app->forceFill(['github_deploy_key_id' => 7, 'github_hook_id' => 8])->save();

    changeRepo($app, ['repository_url' => 'https://github.com/acme/shop.git', 'branch' => 'dev'])->assertSessionHasNoErrors();

    Http::assertNothingSent();
    expect($app->fresh())->repository_full_name->toBe('acme/shop')->github_hook_id->toBe(8);
});

it('moves the GitHub deploy key and webhook to the new repository', function () {
    $app = Application::factory()->create([
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_provider' => 'github', 'repository_full_name' => 'acme/shop',
    ]);
    $app->forceFill(['github_deploy_key_id' => 7, 'github_hook_id' => 8])->save();
    $owner = appOwner($app);
    SourceControlAccount::query()->create([
        'user_id' => $owner->id, 'provider' => 'github', 'provider_user_id' => '42',
        'username' => 'octo', 'token' => 'gho_secret', 'scopes' => 'repo,admin:repo_hook',
    ]);
    Http::fake([
        'api.github.com/repos/acme/shop/keys/7' => Http::response(null, 204),
        'api.github.com/repos/acme/shop/hooks/8' => Http::response(null, 204),
        'api.github.com/repos/acme/next/keys' => Http::response(['id' => 70], 201),
        'api.github.com/repos/acme/next/hooks' => Http::response(['id' => 80], 201),
    ]);

    changeRepo($app, ['repository_url' => 'git@github.com:acme/next.git'], $owner)->assertSessionHasNoErrors();

    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/keys/7'));
    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/repos/acme/shop/hooks/8'));
    expect($app->fresh())->repository_full_name->toBe('acme/next')->repository_provider->toBe('github')
        ->github_deploy_key_id->toBe(70)->github_hook_id->toBe(80);
});

it('turns a GitHub-linked app into a plain Git app when pointed elsewhere', function () {
    Http::fake();
    $app = Application::factory()->create([
        'repository_url' => 'git@github.com:acme/shop.git', 'repository_provider' => 'github', 'repository_full_name' => 'acme/shop',
    ]);

    changeRepo($app, ['repository_url' => 'https://gitlab.com/acme/shop.git'])->assertSessionHasNoErrors();

    expect($app->fresh())->repository_full_name->toBeNull()->repository_provider->toBe('git')->github_hook_id->toBeNull();
});

it('clones with the new address, branch and token, without the token on a command line or in the log', function () {
    $ssh = FakeSshService::install()
        ->respondTo('/git clone/', new CommandResult(0, 'fatal: could not read from https://x-access-token:'.REPO_TOKEN."@gitlab.com\n::sha:: 3f2a9c1d\n::message:: Ship it\n", false))
        ->respondTo('/echo "::files::/', new CommandResult(0, '::files:: '.base64_encode("artisan\ncomposer.json\n")."\n", false))
        ->respondTo('/http_code/', new CommandResult(0, "::http:: 200\n", false));
    $app = Application::factory()->type(AppType::Laravel)->create();
    changeRepo($app, ['repository_url' => 'https://gitlab.com/acme/next.git', 'branch' => 'release/v2', 'repository_token' => REPO_TOKEN])
        ->assertSessionHasNoErrors();

    app(QueueDeployment::class)->handle($app->fresh(), 'manual', appOwner($app));

    $clone = collect($ssh->scripts)->pluck('script')->first(fn (string $s) => str_contains($s, 'git clone'));
    expect($clone)->toContain("git clone --depth 50 --branch 'release/v2' -- 'https://gitlab.com/acme/next.git'")
        ->toContain("export UPENTRA_GIT_USER='oauth2'")
        ->toContain('credential.helper=!f()');
    // Only the environment variable carries it, never a git argument or the remote URL.
    foreach (explode("\n", $clone) as $line) {
        if (str_contains($line, REPO_TOKEN)) {
            expect($line)->toStartWith('export UPENTRA_GIT_TOKEN=');
        }
    }
    expect(DeploymentStage::query()->pluck('output')->implode("\n"))->not->toContain(REPO_TOKEN)
        ->toContain(SecretRedactor::MASK);
});

it('renders the clone scripts with a token as valid bash, and without one unchanged', function (string $script) {
    $data = [
        'release' => '/home/upentra/apps/shop/releases/01J', 'repositoryUrl' => 'https://github.com/acme/shop.git',
        'branch' => 'main', 'commitSha' => str_repeat('a', 40), 'keyFile' => '/home/upentra/apps/shop/.deploy_key', 'pin' => null,
    ];
    $with = app(ScriptRenderer::class)->render($script, [...$data, 'gitUser' => 'x-access-token', 'gitToken' => "to'k\$en`x"]);
    $without = app(ScriptRenderer::class)->render($script, [...$data, 'gitUser' => null, 'gitToken' => null]);

    expect($with)->toContain("export UPENTRA_GIT_TOKEN='to'\\''k\$en`x'")
        ->and($without)->not->toContain('UPENTRA_GIT')->not->toContain('credential.helper');

    foreach ([$with, $without] as $rendered) {
        $path = storage_path('framework/testing-'.uniqid().'.sh');
        file_put_contents($path, $rendered);
        try {
            $result = Process::path(dirname($path))->run(['bash', '-n', basename($path)]);
            expect($result->successful())->toBeTrue($result->errorOutput());
        } finally {
            @unlink($path);
        }
    }
})->with(['deploy.clone', 'build-machine.prepare']);

it('uses the token for https addresses only, with each host\'s username', function () {
    $app = Application::factory()->make(['repository_url' => 'https://bitbucket.org/acme/shop.git']);
    $app->repository_token = REPO_TOKEN;
    expect(GitCredentials::scriptData($app))->toBe(['gitUser' => 'x-token-auth', 'gitToken' => REPO_TOKEN]);

    $app->repository_url = 'git@github.com:acme/shop.git';
    expect(GitCredentials::scriptData($app))->toBe(['gitUser' => null, 'gitToken' => null]);
});
