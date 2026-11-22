<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ComposeValidator;
use Illuminate\Database\Seeder;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Adds the marketplace templates in database/templates/*.yaml that don't exist yet.
 * Safe to re-run: existing templates (maybe edited or retired by an admin) are left
 * alone, and every template must pass ComposeValidator.
 */
class TemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach (glob(database_path('templates/*.yaml')) ?: [] as $file) {
            $data = Yaml::parseFile($file);

            if (! is_array($data) || ! isset($data['slug'], $data['compose'])) {
                throw new RuntimeException("Template file {$file} is missing its slug or compose block.");
            }

            // Only add missing templates: admins may have edited or retired the seeded ones.
            if (Template::query()->where('slug', $data['slug'])->exists()) {
                continue;
            }

            $variables = array_values(array_map(fn (array $v) => [
                'key' => (string) $v['key'],
                'label' => (string) $v['label'],
                'default' => isset($v['default']) ? (string) $v['default'] : null,
                'required' => (bool) ($v['required'] ?? false),
                'generate' => (string) ($v['generate'] ?? 'none'),
            ], $data['environment_variables'] ?? []));
            $errors = app(ComposeValidator::class)->errors($data['compose'], $variables, (int) $data['web_port']);

            if ($errors !== []) {
                throw new RuntimeException("Template {$data['slug']} isn't safe to seed: ".implode(' ', $errors));
            }

            Template::query()->create(['slug' => $data['slug'],
                'name' => $data['name'],
                'icon' => $data['icon'] ?? null,
                'category' => $data['category'],
                'description' => $data['description'],
                'docker_template' => $data['compose'],
                'environment_variables' => $variables,
                'web_port' => (int) $data['web_port'],
                'min_ram_mb' => (int) $data['min_ram_mb'],
                'version' => (string) $data['version'],
                'ready_path' => $data['ready_path'] ?? '/',
                'ready_timeout' => (int) ($data['ready_timeout'] ?? 180),
                'is_active' => true,
            ]);
        }
    }
}
