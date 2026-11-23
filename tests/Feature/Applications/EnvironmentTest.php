<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\EnvRenderer;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/** @return array{0: User, 1: Application} */
function ownerWithApp(): array
{
    $owner = User::factory()->withPersonalTeam()->create();
    $app = Application::factory()->create([
        'server_id' => Server::factory()->ready()->create(['team_id' => $owner->current_team_id])->id,
    ]);

    return [$owner, $app];
}

it('saves variables encrypted and audits only the keys', function () {
    [$owner, $app] = ownerWithApp();

    $this->actingAs($owner)->put("/apps/{$app->ulid}/environment", ['variables' => [
        ['key' => 'APP_ENV', 'value' => 'production'],
        ['key' => 'DB_PASSWORD', 'value' => 's3cr3t'],
    ]])->assertRedirect();

    expect($app->production()->variables()->pluck('value', 'key')->all())->toBe(['APP_ENV' => 'production', 'DB_PASSWORD' => 's3cr3t']);
    $audit = AuditLog::query()->where('action', 'app.env_updated')->sole();
    expect(json_encode($audit->changes))->toContain('DB_PASSWORD')->not->toContain('s3cr3t');
});

it('keeps an existing value when the browser sends null', function () {
    [$owner, $app] = ownerWithApp();
    $app->production()->variables()->create(['key' => 'API_KEY', 'value' => 'keep-me']);

    $this->actingAs($owner)->put("/apps/{$app->ulid}/environment", ['variables' => [['key' => 'API_KEY', 'value' => null]]]);

    expect($app->production()->variables()->sole()->value)->toBe('keep-me');
});

it('removes variables that are no longer sent', function () {
    [$owner, $app] = ownerWithApp();
    $app->production()->variables()->create(['key' => 'OLD', 'value' => 'x']);

    $this->actingAs($owner)->put("/apps/{$app->ulid}/environment", ['variables' => [['key' => 'NEW', 'value' => 'y']]]);

    expect($app->production()->variables()->pluck('key')->all())->toBe(['NEW']);
});

it('rejects invalid keys and duplicates', function () {
    [$owner, $app] = ownerWithApp();

    $this->actingAs($owner)->put("/apps/{$app->ulid}/environment", ['variables' => [['key' => 'bad-key', 'value' => 'x']]])
        ->assertSessionHasErrors('variables.0.key');
    $this->actingAs($owner)->put("/apps/{$app->ulid}/environment", ['variables' => [['key' => 'A', 'value' => '1'], ['key' => 'A', 'value' => '2']]])
        ->assertSessionHasErrors('variables.1.key');
});

it('shows values to developers and masks them for viewers', function () {
    [$owner, $app] = ownerWithApp();
    $app->production()->variables()->create(['key' => 'SECRET', 'value' => 'top']);
    $viewer = User::factory()->withPersonalTeam()->create();
    $owner->currentTeam->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $owner->current_team_id])->save();

    $this->actingAs($owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('environment.0.key', 'SECRET')->where('environment.0.value', 'top'));
    $this->actingAs($viewer)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('environment.0.key', 'SECRET')->where('environment.0.value', null)->where('environment.0.masked', true))
        ->assertDontSee('top');
    $this->actingAs($viewer)->put("/apps/{$app->ulid}/environment", ['variables' => []])->assertForbidden();
});

it('renders a dotenv file that escapes quotes, newlines and dollar signs', function () {
    [, $app] = ownerWithApp();
    $app->production()->variables()->createMany([
        ['key' => 'PLAIN', 'value' => 'hello'],
        ['key' => 'TRICKY', 'value' => "a \"quoted\" \$HOME\nnext line \\ end"],
    ]);

    expect(app(EnvRenderer::class)->render($app))->toBe(
        "PLAIN=\"hello\"\nTRICKY=\"a \\\"quoted\\\" \\\$HOME\\nnext line \\\\ end\"\n",
    );
});

it('writes a dotenv file Node can read without leftover escapes', function () {
    [, $app] = ownerWithApp();
    $app->production()->variables()->createMany([
        ['key' => 'PLAIN', 'value' => 'hello'],
        ['key' => 'TRICKY', 'value' => "a \"quoted\" \$HOME\nnext \ end"],
        ['key' => 'APOSTROPHE', 'value' => "it's"],
        ['key' => 'EVERYTHING', 'value' => "it's \"all\" `here`"],
    ]);

    $files = app(EnvRenderer::class)->formats($app);

    // Variables come back in key order.
    expect($files['node'])->toBe("APOSTROPHE=`it's`\nPLAIN='hello'\nTRICKY='a \"quoted\" \$HOME\nnext \ end'\n")
        ->and(EnvRenderer::unwritable($app, 'node'))->toBe(['EVERYTHING']);
});

it('writes literal KEY=value lines for docker run, leaving out values with line breaks', function () {
    [, $app] = ownerWithApp();
    $app->production()->variables()->createMany([
        ['key' => 'PLAIN', 'value' => 'hello "world" $HOME'],
        ['key' => 'MULTI', 'value' => "two\nlines"],
    ]);

    expect(app(EnvRenderer::class)->formats($app)['docker'])->toBe("PLAIN=hello \"world\" \$HOME\n")
        ->and(EnvRenderer::unwritable($app, 'docker'))->toBe(['MULTI']);
});

it('writes compose interpolation values single-quoted, leaving out what compose can not hold', function () {
    [, $app] = ownerWithApp();
    $app->production()->variables()->createMany([
        ['key' => 'PLAIN', 'value' => 'p@ss $word'],
        ['key' => 'QUOTE', 'value' => "it's"],
    ]);

    expect(app(EnvRenderer::class)->formats($app)['compose'])->toBe("PLAIN='p@ss \$word'\n")
        ->and(EnvRenderer::unwritable($app, 'compose'))->toBe(['QUOTE']);
});
