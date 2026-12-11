<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\Environment;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

function appWithOwner(): array
{
    $app = Application::factory()->create(['name' => 'modrixcms']);
    $user = $app->team->owner;
    $user->forceFill(['current_team_id' => $app->team_id])->save();

    return [$app, $user];
}

it('returns 503 when AI assistant is not configured in superadmin', function () {
    [$app, $user] = appWithOwner();

    $this->actingAs($user)
        ->postJson("/apps/{$app->ulid}/ai/analyze")
        ->assertStatus(503)
        ->assertJsonPath('configured', false);
});

it('analyzes deployment errors and never sends secret env values to the AI provider', function () {
    [$app, $user] = appWithOwner();

    $env = Environment::query()->firstOrCreate([
        'application_id' => $app->id,
        'name' => 'production',
    ]);

    EnvironmentVariable::query()->create([
        'environment_id' => $env->id,
        'key' => 'DB_PASSWORD',
        'value' => 'super-secret-db-pass-999',
        'is_secret' => true,
    ]);

    $deployment = Deployment::factory()->create([
        'application_id' => $app->id,
        'status' => DeploymentStatus::Failed,
        'failure_reason' => 'Composer install failed: ext-intl missing',
    ]);

    $settings = app(PlatformSettings::class);
    $settings->set(PlatformSettingKey::AiEnabled, true, $user);
    $settings->set(PlatformSettingKey::AiProvider, 'openai', $user);
    $settings->set(PlatformSettingKey::AiModel, 'gpt-4o-mini', $user);
    $settings->set(PlatformSettingKey::AiApiKey, Crypt::encryptString('sk-test-key'), $user);

    Http::fake([
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'summary' => 'Composer failed because PHP ext-intl is not installed.',
                        'detectedError' => 'ext-intl missing',
                        'category' => 'dependency',
                        'rootCause' => 'The Laravel app requires the PHP intl extension.',
                        'steps' => ['Install php-intl from Server Tools → PHP Extensions', 'Click Redeploy'],
                        'commands' => ['composer install --no-dev'],
                        'deployGuide' => ['Set DB_* env vars', 'Click Deploy'],
                    ]),
                ],
            ]],
        ], 200),
    ]);

    $response = $this->actingAs($user)
        ->postJson("/apps/{$app->ulid}/ai/analyze", ['deployment' => $deployment->ulid]);

    $response->assertOk()
        ->assertJsonPath('analysis.detectedError', 'ext-intl missing')
        ->assertJsonPath('analysis.category', 'dependency')
        ->assertJsonPath('analysis.steps.0', 'Install php-intl from Server Tools → PHP Extensions');

    Http::assertSent(function ($request) {
        $body = $request->body();

        return str_contains($body, 'DB_PASSWORD')
            && ! str_contains($body, 'super-secret-db-pass-999');
    });
});

it('serves the platform documentation page', function () {
    $this->get('/docs')->assertOk();
});
