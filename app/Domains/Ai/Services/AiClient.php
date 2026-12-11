<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Ai\Exceptions\AiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Multi-provider LLM client supporting OpenAI, Anthropic, Google Gemini,
 * and any OpenAI-compatible API endpoint configured in Superadmin settings.
 */
final class AiClient
{
    public const TIMEOUT = 45;

    public function __construct(private readonly AiConfig $config) {}

    /**
     * Sends a system prompt + message list and returns the assistant's text response.
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     */
    public function chat(
        string $systemPrompt,
        array $messages,
        ?string $provider = null,
        ?string $apiKey = null,
        ?string $model = null,
        ?string $baseUrl = null,
        int $maxTokens = 1400,
    ): string {
        $provider = $provider ?? $this->config->provider();
        $apiKey = $apiKey ?? $this->config->apiKey();
        $model = $model !== null && trim($model) !== '' ? trim($model) : $this->config->model();
        $baseUrl = $baseUrl !== null && trim($baseUrl) !== ''
            ? rtrim(trim($baseUrl), '/')
            : (AiConfig::PROVIDERS[$provider]['baseUrl'] ?? $this->config->baseUrl());

        if ($apiKey === '' && $provider !== 'openai_compatible') {
            throw new AiException('AI API key is not configured. Ask a Superadmin to configure it in Platform Settings → AI Assistant.');
        }

        return match ($provider) {
            'anthropic' => $this->callAnthropic($baseUrl, $apiKey, $model, $systemPrompt, $messages, $maxTokens),
            'gemini' => $this->callGemini($baseUrl, $apiKey, $model, $systemPrompt, $messages, $maxTokens),
            default => $this->callOpenAiCompatible($baseUrl, $apiKey, $model, $systemPrompt, $messages, $maxTokens),
        };
    }

    /**
     * Verifies the given (or saved) AI credentials with a minimal request.
     */
    public function testConnection(?string $provider = null, ?string $apiKey = null, ?string $model = null, ?string $baseUrl = null): string
    {
        return $this->chat(
            systemPrompt: 'You are a connection check. Reply with a brief confirmation.',
            messages: [['role' => 'user', 'content' => 'Reply with OK.']],
            provider: $provider,
            apiKey: $apiKey,
            model: $model,
            baseUrl: $baseUrl,
            maxTokens: 32,
        );
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     */
    private function callOpenAiCompatible(
        string $baseUrl,
        string $apiKey,
        string $model,
        string $systemPrompt,
        array $messages,
        int $maxTokens,
    ): string {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ...$messages,
            ],
            'max_tokens' => $maxTokens,
            'temperature' => 0.2,
        ];

        try {
            $request = Http::timeout(self::TIMEOUT)->acceptJson();
            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }
            $response = $request->post("{$baseUrl}/chat/completions", $payload);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach the AI provider: '.$e->getMessage(), 0, $e);
        }

        $this->assertOk($response);

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw new AiException('The AI provider returned an empty response.');
        }

        return trim($content);
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     */
    private function callAnthropic(
        string $baseUrl,
        string $apiKey,
        string $model,
        string $systemPrompt,
        array $messages,
        int $maxTokens,
    ): string {
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->withHeaders([
                    'x-api-key' => $apiKey,
                    'anthropic-version' => '2023-06-01',
                ])
                ->post("{$baseUrl}/messages", [
                    'model' => $model,
                    'max_tokens' => $maxTokens,
                    'system' => $systemPrompt,
                    'messages' => $messages,
                ]);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach Anthropic: '.$e->getMessage(), 0, $e);
        }

        $this->assertOk($response);

        $content = $response->json('content.0.text');
        if (! is_string($content) || trim($content) === '') {
            throw new AiException('Anthropic returned an empty response.');
        }

        return trim($content);
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     */
    private function callGemini(
        string $baseUrl,
        string $apiKey,
        string $model,
        string $systemPrompt,
        array $messages,
        int $maxTokens,
    ): string {
        $contents = array_map(fn (array $m) => [
            'role' => $m['role'] === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => $m['content']]],
        ], $messages);

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->post("{$baseUrl}/models/{$model}:generateContent", [
                    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => $contents,
                    'generationConfig' => [
                        'maxOutputTokens' => $maxTokens,
                        'temperature' => 0.2,
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiException('Could not reach Google Gemini: '.$e->getMessage(), 0, $e);
        }

        $this->assertOk($response);

        $content = $response->json('candidates.0.content.parts.0.text');
        if (! is_string($content) || trim($content) === '') {
            throw new AiException('Google Gemini returned an empty response.');
        }

        return trim($content);
    }

    private function assertOk(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $error = $response->json('error.message')
            ?? $response->json('message')
            ?? "HTTP {$response->status()}";

        throw new AiException('AI provider error: '.(is_string($error) ? $error : "HTTP {$response->status()}"));
    }
}
