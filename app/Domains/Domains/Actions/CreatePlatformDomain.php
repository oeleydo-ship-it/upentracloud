<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Contracts\DnsProvider;
use App\Domains\Domains\Exceptions\DnsException;
use App\Domains\Domains\Models\Domain;
use Illuminate\Validation\ValidationException;

/**
 * The app's free address, {slug}-{6 ulid chars}.{platform domain}, with an A record to
 * its server. Runs inside CreateApplication's transaction; a DNS failure rolls the app back.
 */
final class CreatePlatformDomain
{
    public function __construct(private readonly DnsProvider $dns) {}

    /** @throws ValidationException */
    public function handle(Application $app): Domain
    {
        $label = rtrim(substr($app->slug, 0, 56), '-').'-'.strtolower(substr($app->ulid, -6));
        $hostname = $label.'.'.config('domains.platform_domain');

        $domain = new Domain([
            'team_id' => $app->team_id,
            'application_id' => $app->id,
            'hostname' => $hostname,
            'kind' => 'platform',
            'verified_at' => now(),
        ]);
        $domain->save();

        try {
            $this->dns->upsertA($hostname, (string) $app->server->ipv4);
        } catch (DnsException $e) {
            throw ValidationException::withMessages(['name' => "Couldn't create the app's address. {$e->getMessage()}"]);
        }

        return $domain;
    }
}
