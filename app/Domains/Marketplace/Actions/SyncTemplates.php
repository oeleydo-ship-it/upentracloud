<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Marketplace\Enums\TemplateCategory;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeValidator;
use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-import-type Spec from AdminLogin
 *
 * Brings the marketplace in line with database/templates/*.yaml.
 *
 * Runs on every deploy (after `migrate`). A new file adds its template. A changed file (by
 * sha256) updates its template when no admin has edited it; an edited template is held and
 * flagged `update_available` for Admin → Templates. Retiring a template is kept either way.
 * Existing installs never change here: their owners re-apply the template (ReapplyTemplate).
 * A held template without an admin login still gets the file's `admin` block (it only says
 * how to sign in, and is checked against the template's own variables). A file that is
 * unreadable or fails ComposeValidator is skipped and reported, so one bad template never
 * blocks a deploy or the other templates.
 */
final class SyncTemplates
{
    private const REQUIRED = ['slug', 'name', 'category', 'description', 'compose', 'web_port', 'min_ram_mb', 'version'];

    public function __construct(private readonly ComposeValidator $validator, private readonly AdminLogin $adminLogin) {}

    /**
     * @return array{added: list<string>, updated: list<string>, held: list<string>, skipped: list<string>, errors: array<string, string>}
     */
    public function handle(?string $directory = null): array
    {
        $result = ['added' => [], 'updated' => [], 'held' => [], 'skipped' => [], 'errors' => []];
        $files = glob(($directory ?? database_path('templates')).'/*.yaml') ?: [];

        foreach ($files as $file) {
            $name = basename($file);

            try {
                $attributes = $this->attributesFromFile($file);
            } catch (InvalidArgumentException $e) {
                $result['errors'][$name] = $e->getMessage();

                continue;
            }

            $slug = $attributes['slug'];
            $template = Template::query()->where('slug', $slug)->first();

            if ($template === null) {
                Template::query()->forceCreate([...$attributes, 'is_active' => true]);
                $result['added'][] = $slug;

                continue;
            }

            if ($template->source_hash === $attributes['source_hash']) {
                $this->backfillAdminLogin($template, $attributes['admin_login']);
                $result['skipped'][] = $slug;

                continue;
            }

            if ($template->edited_at === null) {
                $template->forceFill([...$attributes, 'update_available' => false])->save();
                $result['updated'][] = $slug;

                continue;
            }

            // The file name lets an admin apply the update; the hash stays the last one applied.
            $template->forceFill(['update_available' => true, 'source_file' => $attributes['source_file']])->save();
            $this->backfillAdminLogin($template, $attributes['admin_login']);
            $result['held'][] = $slug;
        }

        return $result;
    }

    /**
     * The template attributes a file describes (everything but `is_active`), with its file
     * name and hash. Checked as strictly as an admin's form.
     *
     * @return array{slug: string, name: string, icon: string|null, category: string, description: string, docker_template: string, environment_variables: list<array{key: string, label: string, default: string|null, required: bool, generate: string}>, admin_login: Spec|null, web_port: int, min_ram_mb: int, version: string, ready_path: string, ready_timeout: int, source_file: string, source_hash: string}
     *
     * @throws InvalidArgumentException with a message saying what is wrong
     */
    public function attributesFromFile(string $path): array
    {
        try {
            $data = Yaml::parseFile($path);
        } catch (ParseException $e) {
            throw new InvalidArgumentException('Not valid YAML: '.$e->getMessage());
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException('Not a template definition.');
        }

        $missing = array_diff(self::REQUIRED, array_keys($data));

        if ($missing !== []) {
            throw new InvalidArgumentException('Missing '.implode(', ', $missing).'.');
        }

        $slug = (string) $data['slug'];

        if (TemplateCategory::tryFrom((string) $data['category']) === null) {
            throw new InvalidArgumentException("{$slug} has an unknown category: {$data['category']}.");
        }

        $admin = AdminLogin::normalize($data['admin'] ?? null);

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
            throw new InvalidArgumentException("{$slug} isn't safe to add: ".implode(' ', $problems));
        }

        return [
            'slug' => $slug,
            'name' => (string) $data['name'],
            'icon' => isset($data['icon']) ? (string) $data['icon'] : null,
            'category' => (string) $data['category'],
            'description' => (string) $data['description'],
            'docker_template' => (string) $data['compose'],
            'environment_variables' => $variables,
            'admin_login' => $admin,
            'web_port' => (int) $data['web_port'],
            'min_ram_mb' => (int) $data['min_ram_mb'],
            'version' => (string) $data['version'],
            'ready_path' => (string) ($data['ready_path'] ?? '/'),
            'ready_timeout' => (int) ($data['ready_timeout'] ?? 180),
            'source_file' => basename($path),
            'source_hash' => (string) hash_file('sha256', $path),
        ];
    }

    /**
     * @param  Spec|null  $admin
     */
    private function backfillAdminLogin(Template $template, ?array $admin): void
    {
        if ($admin === null || $template->admin_login !== null || $this->adminLogin->errors($admin, $template->environment_variables) !== []) {
            return;
        }

        $template->forceFill(['admin_login' => $admin])->saveQuietly();
    }
}
