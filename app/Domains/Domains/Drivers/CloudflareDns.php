<?php

declare(strict_types=1);

namespace App\Domains\Domains\Drivers;

use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Exceptions\DnsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** A records in the platform's Cloudflare zone, proxied when free addresses go through Cloudflare. */
final class CloudflareDns implements DnsProvider
{
    public function __construct(private readonly string $token, private readonly string $zoneId) {}

    public function upsertA(string $name, string $ipv4, bool $proxied = false): void
    {
        $record = ['type' => 'A', 'name' => $name, 'content' => $ipv4, 'ttl' => 1, 'proxied' => $proxied];
        $existing = $this->find($name);

        $existing === null
            ? $this->send($name, fn (PendingRequest $http) => $http->post("/zones/{$this->zoneId}/dns_records", $record))
            : $this->send($name, fn (PendingRequest $http) => $http->put("/zones/{$this->zoneId}/dns_records/{$existing}", $record));
    }

    public function delete(string $name): void
    {
        $existing = $this->find($name);

        if ($existing !== null) {
            $this->send($name, fn (PendingRequest $http) => $http->delete("/zones/{$this->zoneId}/dns_records/{$existing}"));
        }
    }

    private function find(string $name): ?string
    {
        $id = $this->send($name, fn (PendingRequest $http) => $http->get("/zones/{$this->zoneId}/dns_records", ['type' => 'A', 'name' => $name]))
            ->json('result.0.id');

        return is_string($id) ? $id : null;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws DnsException
     */
    private function send(string $name, callable $call): Response
    {
        $http = Http::baseUrl('https://api.cloudflare.com/client/v4')->withToken($this->token)->acceptJson()->timeout(15)->connectTimeout(5);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new DnsException("Couldn't update DNS for {$name}. Try again in a minute.");
        }

        if (! $response->successful() || $response->json('success') !== true) {
            report(new DnsException('Cloudflare: '.json_encode($response->json('errors'))));

            throw new DnsException("Couldn't update DNS for {$name}. Try again in a minute.");
        }

        return $response;
    }
}
