<?php

declare(strict_types=1);

use App\Domains\Ai\Services\AiConfig;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('allows superadmin to save encrypted AI API settings and test connection', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)
        ->put('/admin/settings/ai', [
            'enabled' => true,
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'api_key' => 'sk-test-secret-key-123456',
            'base_url' => '',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $config = app(AiConfig::class);
    $rawStored = app(PlatformSettings::class)->get(PlatformSettingKey::AiApiKey);

    expect($config->enabled())->toBeTrue()
        ->and($config->provider())->toBe('openai')
        ->and($config->model())->toBe('gpt-4o-mini')
        ->and($config->apiKey())->toBe('sk-test-secret-key-123456')
        ->and($config->isReady())->toBeTrue()
        ->and($rawStored)->not->toBe('sk-test-secret-key-123456');

    Http::fake([
        'https://api.openai.com/v1/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'OK']]],
        ], 200),
    ]);

    $this->actingAs($admin)
        ->post('/admin/settings/ai/test', [
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
});

it('forbids non-superadmin users from updating AI settings', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)
        ->put('/admin/settings/ai', [
            'enabled' => true,
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'api_key' => 'sk-nope',
        ])
        ->assertForbidden();
});
