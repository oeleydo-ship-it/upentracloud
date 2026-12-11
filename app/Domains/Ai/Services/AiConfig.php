<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Reads the platform-wide AI Deployment Assistant configuration stored in Superadmin settings.
 */
final class AiConfig
{
    public const PROVIDERS = [
        'openai' => [
            'label' => 'OpenAI',
            'defaultModel' => 'gpt-4o-mini',
            'baseUrl' => 'https://api.openai.com/v1',
            'models' => ['gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini', 'gpt-4.1', 'o4-mini'],
        ],
        'anthropic' => [
            'label' => 'Anthropic (Claude)',
            'defaultModel' => 'claude-3-5-haiku-latest',
            'baseUrl' => 'https://api.anthropic.com/v1',
            'models' => ['claude-3-5-haiku-latest', 'claude-3-7-sonnet-latest', 'claude-sonnet-4-20250514'],
        ],
        'gemini' => [
            'label' => 'Google Gemini',
            'defaultModel' => 'gemini-2.5-flash',
            'baseUrl' => 'https://generativelanguage.googleapis.com/v1beta',
            'models' => ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'],
        ],
        'openai_compatible' => [
            'label' => 'OpenAI-Compatible (OpenRouter, Groq, Ollama, etc.)',
            'defaultModel' => 'gpt-4o-mini',
            'baseUrl' => 'https://openrouter.ai/api/v1',
            'models' => [],
        ],
    ];

    public function __construct(private readonly PlatformSettings $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(PlatformSettingKey::AiEnabled);
    }

    public function provider(): string
    {
        $value = $this->settings->get(PlatformSettingKey::AiProvider);

        return is_string($value) && array_key_exists($value, self::PROVIDERS) ? $value : 'openai';
    }

    public function model(): string
    {
        $value = $this->settings->get(PlatformSettingKey::AiModel);

        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return self::PROVIDERS[$this->provider()]['defaultModel'];
    }

    public function baseUrl(): string
    {
        $value = $this->settings->get(PlatformSettingKey::AiBaseUrl);

        if (is_string($value) && trim($value) !== '') {
            return rtrim(trim($value), '/');
        }

        return self::PROVIDERS[$this->provider()]['baseUrl'];
    }

    public function customBaseUrl(): string
    {
        $value = $this->settings->get(PlatformSettingKey::AiBaseUrl);

        return is_string($value) ? trim($value) : '';
    }

    public function apiKey(): string
    {
        $raw = $this->settings->get(PlatformSettingKey::AiApiKey);
        if (! is_string($raw) || trim($raw) === '') {
            return '';
        }

        try {
            return trim(Crypt::decryptString($raw));
        } catch (Throwable) {
            return '';
        }
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey() !== '';
    }

    public function apiKeyPreview(): string
    {
        $key = $this->apiKey();
        if (strlen($key) <= 8) {
            return $key !== '' ? '••••' : '';
        }

        return substr($key, 0, 5).'••••'.substr($key, -4);
    }

    /** True when Superadmin has enabled AI and provided a valid key (or a custom local base URL). */
    public function isReady(): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        return $this->hasApiKey() || ($this->provider() === 'openai_compatible' && $this->customBaseUrl() !== '');
    }
}
