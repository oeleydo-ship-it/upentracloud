<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Ai\Exceptions\AiException;
use App\Domains\Ai\Services\AiClient;
use App\Domains\Ai\Services\AiConfig;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Superadmin configuration for the AI Deployment Assistant.
 * API keys are encrypted at rest and never sent back to the browser.
 */
class AiSettingsController extends Controller
{
    public function update(Request $request, PlatformSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'provider' => ['required', 'string', Rule::in(array_keys(AiConfig::PROVIDERS))],
            'model' => ['nullable', 'string', 'max:120'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'clear_api_key' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $provider = (string) $validated['provider'];
        $model = trim((string) ($validated['model'] ?? ''));
        if ($model === '') {
            $model = AiConfig::PROVIDERS[$provider]['defaultModel'];
        }
        $baseUrl = trim((string) ($validated['base_url'] ?? ''));
        $apiKey = trim((string) ($validated['api_key'] ?? ''));

        $settings->set(PlatformSettingKey::AiEnabled, (bool) $validated['enabled'], $user);
        $settings->set(PlatformSettingKey::AiProvider, $provider, $user);
        $settings->set(PlatformSettingKey::AiModel, $model, $user);
        $settings->set(PlatformSettingKey::AiBaseUrl, $baseUrl !== '' ? rtrim($baseUrl, '/') : '', $user);

        if ((bool) ($validated['clear_api_key'] ?? false)) {
            $settings->set(PlatformSettingKey::AiApiKey, '', $user);
        } elseif ($apiKey !== '') {
            $settings->set(PlatformSettingKey::AiApiKey, Crypt::encryptString($apiKey), $user);
        }

        $config = app(AiConfig::class);
        if ((bool) $validated['enabled'] && ! $config->isReady()) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => 'AI settings saved, but the assistant stays inactive until an API key is provided.']);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'AI Assistant settings saved.']);
        }

        return back();
    }

    public function test(Request $request, AiConfig $config, AiClient $client): RedirectResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(array_keys(AiConfig::PROVIDERS))],
            'model' => ['nullable', 'string', 'max:120'],
            'base_url' => ['nullable', 'url', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
        ]);

        $provider = (string) $validated['provider'];
        $apiKey = trim((string) ($validated['api_key'] ?? ''));
        if ($apiKey === '') {
            $apiKey = $config->apiKey();
        }

        if ($apiKey === '' && $provider !== 'openai_compatible') {
            throw ValidationException::withMessages(['api_key' => 'Enter an API key (or save one first) before testing.']);
        }

        $model = trim((string) ($validated['model'] ?? ''));
        if ($model === '') {
            $model = AiConfig::PROVIDERS[$provider]['defaultModel'];
        }
        $baseUrl = trim((string) ($validated['base_url'] ?? ''));

        try {
            $client->testConnection(
                provider: $provider,
                apiKey: $apiKey,
                model: $model,
                baseUrl: $baseUrl !== '' ? $baseUrl : null,
            );
        } catch (AiException $e) {
            throw ValidationException::withMessages(['api_key' => $e->getMessage()]);
        }

        $label = AiConfig::PROVIDERS[$provider]['label'];
        Inertia::flash('toast', ['type' => 'success', 'message' => "Connected to {$label} ({$model})."]);

        return back();
    }

    /** @return array<string, mixed> */
    public static function props(PlatformSettings $settings): array
    {
        $config = new AiConfig($settings);

        return [
            'enabled' => $config->enabled(),
            'provider' => $config->provider(),
            'model' => $config->model(),
            'base_url' => $config->customBaseUrl(),
            'has_api_key' => $config->hasApiKey(),
            'api_key_preview' => $config->apiKeyPreview(),
            'ready' => $config->isReady(),
            'providers' => collect(AiConfig::PROVIDERS)->map(fn (array $meta, string $key) => [
                'key' => $key,
                'label' => $meta['label'],
                'defaultModel' => $meta['defaultModel'],
                'baseUrl' => $meta['baseUrl'],
                'models' => $meta['models'],
            ])->values()->all(),
        ];
    }
}
