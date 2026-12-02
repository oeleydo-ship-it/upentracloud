<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeValidator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Adds the marketplace templates in database/templates/*.yaml that the database doesn't have yet.
 *
 * Runs on every deploy (after `migrate`), so new template files reach production without a
 * manual seed. Safe to re-run: existing templates, which an admin may have edited or retired,
 * are left alone, except that one without an admin login gets the file's `admin` block (a
 * field added after it was seeded; it only says how to sign in, and the block is checked
 * against the template's own variables). A file that is unreadable or fails ComposeValidator is skipped and reported,
 * so one bad template never blocks a deploy or the other templates.
 */
final class SyncTemplates
{
    public function __construct(private readonly ComposeValidator $validator, private readonly AdminLogin $adminLogin) {}

    /**
     * @return array{added: list<string>, skipped: list<string>, errors: array<string, string>}
     */
    public function handle(?string $directory = null): array
    {
        $added = [];
        $skipped = [];
        $errors = [];
        $files = glob(($directory ?? database_path('templates')).'/*.yaml') ?: [];
        $existing = array_flip(Template::query()->pluck('slug')->all());

        foreach ($files as $file) {
            $name = basename($file);

            try {
                $data = Yaml::parseFile($file);
            } catch (ParseException $e) {
                $errors[$name] = 'Not valid YAML: '.$e->getMessage();

                continue;
            }

            if (! is_array($data)) {
                $errors[$name] = 'Not a template definition.';

                continue;
            }

            $missing = array_diff(['slug', 'name', 'category', 'description', 'compose', 'web_port', 'min_ram_mb', 'version'], array_keys($data));

            if ($missing !== []) {
                $errors[$name] = 'Missing '.implode(', ', $missing).'.';

                continue;
            }

            $slug = (string) $data['slug'];

            $admin = AdminLogin::normalize($data['admin'] ?? null);

            if (isset($existing[$slug])) {
                $this->backfillAdminLogin($slug, $admin);
                $skipped[] = $slug;

                continue;
            }

            $variables = array_values(array_map(fn (array $v) => [
                'key' => (string) $v['key'],
                'label' => (string) $v['label'],
                'default' => isset($v['default']) ? (string) $v['default'] : null,
                'required' => (bool) ($v['required'] ?? false),
                'generate' => (string) ($v['generate'] ?? 'none'),
            ], $data['environment_variables'] ?? []));

            $problems = [
                ...$this->validator->errors($data['compose'], $variables, (int) $data['web_port']),
                ...$this->adminLogin->errors($admin, $variables),
            ];

            if ($problems !== []) {
                $errors[$name] = "{$slug} isn't safe to add: ".implode(' ', $problems);

                continue;
            }

            Template::query()->create([
                'slug' => $slug,
                'name' => $data['name'],
                'icon' => $data['icon'] ?? null,
                'category' => $data['category'],
                'description' => $data['description'],
                'docker_template' => $data['compose'],
                'environment_variables' => $variables,
                'admin_login' => $admin,
                'web_port' => (int) $data['web_port'],
                'min_ram_mb' => (int) $data['min_ram_mb'],
                'version' => (string) $data['version'],
                'ready_path' => $data['ready_path'] ?? '/',
                'ready_timeout' => (int) ($data['ready_timeout'] ?? 180),
                'is_active' => true,
            ]);

            $existing[$slug] = true;
            $added[] = $slug;
        }

        return ['added' => $added, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * @param  array<string, mixed>|null  $admin
     */
    private function backfillAdminLogin(string $slug, ?array $admin): void
    {
        $template = Template::query()->where('slug', $slug)->whereNull('admin_login')->first();

        if ($admin === null || $template === null || $this->adminLogin->errors($admin, $template->environment_variables) !== []) {
            return;
        }

        $template->forceFill(['admin_login' => $admin])->saveQuietly();
    }
}
