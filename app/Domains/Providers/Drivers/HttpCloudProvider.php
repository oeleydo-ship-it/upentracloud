<?php

declare(strict_types=1);

namespace App\Domains\Providers\Drivers;

use App\Domains\Providers\Contracts\CloudProvider;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Exceptions\ProviderRateLimited;
use App\Domains\Providers\Exceptions\ProviderServerNotFound;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Shared HTTP plumbing for REST provider drivers: bearer auth, timeouts and
 * customer-readable errors that never contain the token.
 */
abstract class HttpCloudProvider implements CloudProvider
{
    public function __construct(protected readonly string $token) {}

    abstract protected function baseUrl(): string;

    abstract protected function label(): string;

    protected function tokenRejectedMessage(): string
    {
        return "The {$this->label()} token was rejected. Check it has read and write access.";
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withToken($this->token)
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->connectTimeout(5);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ProviderException
     */
    protected function send(string $method, string $path, array $data = []): array
    {
        try {
            $response = match ($method) {
                // Only reads are retried: repeating a POST/DELETE after a timeout could act twice
                // (e.g. create a second VM). Callers handle those failures explicitly.
                'GET' => $this->http()
                    ->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false)
                    ->get($path, $data),
                'POST' => $this->http()->post($path, $data),
                'DELETE' => $this->http()->delete($path, $data),
                default => throw new ProviderException("Unsupported HTTP method {$method}."),
            };
        } catch (ConnectionException) {
            throw new ProviderException("Couldn't reach {$this->label()}. Try again in a few minutes.");
        }

        $this->throwIfFailed($response);

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];

        return $json;
    }

    /**
     * @throws ProviderException
     */
    protected function throwIfFailed(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw match (true) {
            $response->status() === 429 => new ProviderRateLimited(
                "{$this->label()} is limiting requests. We'll retry shortly.",
                $this->retryAfter($response),
            ),
            $response->status() === 401, $response->status() === 403 => new ProviderException($this->tokenRejectedMessage()),
            $response->status() === 404 => new ProviderServerNotFound("That server no longer exists at {$this->label()}."),
            $response->status() === 409, $response->status() === 422 => new ProviderException("{$this->label()} refused the request: {$this->providerMessage($response)}"),
            default => new ProviderException("{$this->label()} is having trouble (HTTP {$response->status()}). Try again in a few minutes."),
        };
    }

    protected function retryAfter(Response $response): int
    {
        $retryAfter = $response->header('Retry-After');

        if (is_numeric($retryAfter)) {
            return max(1, (int) $retryAfter);
        }

        return 30;
    }

    private function providerMessage(Response $response): string
    {
        $message = $response->json('message') ?? $response->json('error.message') ?? 'unknown error';

        return str_replace($this->token, '[token]', (string) $message);
    }

    protected static function decimal(mixed $value, int $places): string
    {
        return number_format((float) $value, $places, '.', '');
    }
}
