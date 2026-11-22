<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Marketplace\Enums\TemplateCategory;
use App\Domains\Marketplace\Models\Template;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Template>
 */
class TemplateFactory extends Factory
{
    protected $model = Template::class;

    public function definition(): array
    {
        $slug = 'app-'.fake()->unique()->numberBetween(1, 99999);

        return [
            'name' => ucfirst($slug),
            'slug' => $slug,
            'icon' => 'box',
            'category' => TemplateCategory::DevTools,
            'description' => 'A test app.',
            'docker_template' => <<<'YAML'
                services:
                  web:
                    image: nginx:1.27-alpine
                    ports:
                      - "127.0.0.1:{{UPENTRA_PORT}}:80"
                    environment:
                      SECRET: "{{APP_SECRET}}"
                YAML,
            'environment_variables' => [
                ['key' => 'APP_SECRET', 'label' => 'App secret', 'default' => null, 'required' => true, 'generate' => 'secret'],
            ],
            'web_port' => 80,
            'min_ram_mb' => 256,
            'version' => '1.27',
            'ready_path' => '/',
            'ready_timeout' => 180,
            'is_active' => true,
        ];
    }
}
