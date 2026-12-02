<?php

declare(strict_types=1);

use App\Domains\Marketplace\Services\AdminLogin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

/**
 * Nextcloud, Paperless-ngx and OpenProject now create their admin account at install with a
 * generated ADMIN_PASSWORD, so the app's page can show how to sign in. SyncTemplates only
 * adds missing templates, so push the new compose, variables and admin login to the existing
 * rows. Rows that already set up an admin (fixed, or edited by an admin) are left alone.
 * Apps installed before keep their own compose and the admin account they made themselves.
 */
return new class extends Migration
{
    /** @var array<string, string> slug => what the new compose sets */
    private const MARKERS = [
        'nextcloud' => 'NEXTCLOUD_ADMIN_PASSWORD',
        'paperless-ngx' => 'PAPERLESS_ADMIN_PASSWORD',
        'openproject' => 'OPENPROJECT_SEED_ADMIN_USER_PASSWORD',
    ];

    public function up(): void
    {
        foreach (self::MARKERS as $slug => $marker) {
            $file = database_path("templates/{$slug}.yaml");
            $template = DB::table('templates')->where('slug', $slug)->first(['id', 'docker_template']);

            if (! is_file($file) || $template === null || str_contains((string) $template->docker_template, $marker)) {
                continue;
            }

            $data = Yaml::parseFile($file);

            DB::table('templates')->where('id', $template->id)->update([
                'description' => (string) $data['description'],
                'docker_template' => (string) $data['compose'],
                'environment_variables' => json_encode(array_values(array_map(fn (array $v) => [
                    'key' => (string) $v['key'],
                    'label' => (string) $v['label'],
                    'default' => isset($v['default']) ? (string) $v['default'] : null,
                    'required' => (bool) ($v['required'] ?? false),
                    'generate' => (string) ($v['generate'] ?? 'none'),
                ], $data['environment_variables'] ?? []))),
                'admin_login' => json_encode(AdminLogin::normalize($data['admin'] ?? null)),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Not reversed: installs made since rely on the admin account the new compose sets up.
    }
};
