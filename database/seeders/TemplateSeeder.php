<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Marketplace\Models\Template;
use Illuminate\Database\Seeder;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the marketplace templates in database/templates/*.yaml. Safe to re-run:
 * templates are matched by slug and updated in place.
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

            Template::query()->updateOrCreate(['slug' => $data['slug']], [
                'name' => $data['name'],
                'icon' => $data['icon'] ?? null,
                'category' => $data['category'],
                'description' => $data['description'],
                'docker_template' => $data['compose'],
                'environment_variables' => array_map(fn (array $v) => [
                    'key' => (string) $v['key'],
                    'label' => (string) $v['label'],
                    'default' => isset($v['default']) ? (string) $v['default'] : null,
                    'required' => (bool) ($v['required'] ?? false),
                    'generate' => (string) ($v['generate'] ?? 'none'),
                ], $data['environment_variables'] ?? []),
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
