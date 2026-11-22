<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Application>
 */
class ApplicationFactory extends Factory
{
    protected $model = Application::class;

    public function definition(): array
    {
        $name = 'app-'.fake()->unique()->numberBetween(1, 99999);

        return [
            'server_id' => Server::factory()->ready(),
            'team_id' => fn (array $attributes) => Server::withoutTeamScope()->whereKey($attributes['server_id'])->value('team_id'),
            'name' => $name,
            'slug' => $name,
            'type' => AppType::Laravel,
            'repository_url' => 'https://github.com/acme/'.$name.'.git',
            'repository_provider' => 'git',
            'branch' => 'main',
            'auto_deploy' => true,
            'health_check_path' => '/',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Application $app): void {
            $app->forceFill([
                'webhook_secret' => Str::random(40),
                'deploy_key_public' => 'ssh-ed25519 AAAATEST upentra '.$app->slug,
                'deploy_key_private' => 'test-private-key',
            ]);
        });
    }

    public function type(AppType $type): static
    {
        return $this->state(fn () => [
            'type' => $type,
            'port_blue' => $type->needsPorts() ? 3000 + fake()->unique()->numberBetween(0, 400) * 2 : null,
            'port_green' => fn (array $a) => $a['port_blue'] !== null ? $a['port_blue'] + 1 : null,
        ]);
    }
}
