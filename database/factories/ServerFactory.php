<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    protected $model = Server::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'mode' => ServerMode::OwnProvider,
            'provider_type' => ProviderType::Fake,
            'name' => 'web-'.fake()->unique()->numberBetween(1, 99999),
            'region' => 'fake-1',
            'size' => 'small',
            'status' => ServerStatus::Pending,
        ];
    }

    public function byo(string $ip = '198.51.100.7'): static
    {
        return $this->state(fn () => [
            'mode' => ServerMode::Byo,
            'provider_type' => null,
            'region' => null,
            'size' => null,
            'ipv4' => $ip,
        ]);
    }

    public function ready(string $ip = '203.0.113.10'): static
    {
        return $this->state(fn () => ['status' => ServerStatus::Ready, 'ipv4' => $ip]);
    }
}
