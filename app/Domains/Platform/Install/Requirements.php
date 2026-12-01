<?php

declare(strict_types=1);

namespace App\Domains\Platform\Install;

/**
 * Server checks shown before the database step: PHP version, extensions and the
 * folders Laravel writes to. Shared hosts often miss one of these.
 */
final class Requirements
{
    public const MIN_PHP = '8.3.0';

    /** @var list<string> */
    public const EXTENSIONS = [
        'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'intl', 'mbstring',
        'openssl', 'pdo', 'session', 'tokenizer', 'xml', 'zip',
    ];

    /** @var list<string> */
    public const WRITABLE = ['storage', 'storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'];

    /**
     * @return list<array{group: string, name: string, ok: bool, detail: string, required: bool}>
     */
    public function checks(): array
    {
        $checks = [[
            'group' => 'PHP',
            'name' => 'PHP '.self::MIN_PHP.' or newer',
            'ok' => version_compare(PHP_VERSION, self::MIN_PHP, '>='),
            'detail' => 'Running '.PHP_VERSION,
            'required' => true,
        ]];

        foreach (self::EXTENSIONS as $extension) {
            $checks[] = $this->extension($extension, true);
        }

        $checks[] = [
            'group' => 'Extensions',
            'name' => 'pdo_mysql or pdo_pgsql',
            'ok' => extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql'),
            'detail' => 'Database driver',
            'required' => true,
        ];
        $checks[] = $this->extension('gd', false, 'Image handling (optional)');

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $checks[] = [
            'group' => 'Functions',
            'name' => 'proc_open',
            'ok' => function_exists('proc_open') && ! in_array('proc_open', $disabled, true),
            'detail' => 'Optional; used for SSH to managed servers and some background tasks',
            'required' => false,
        ];

        foreach (self::WRITABLE as $path) {
            $checks[] = [
                'group' => 'Writable folders',
                'name' => $path,
                'ok' => is_dir(base_path($path)) && is_writable(base_path($path)),
                'detail' => 'Must be writable by the web server',
                'required' => true,
            ];
        }

        $checks[] = [
            'group' => 'Writable folders',
            'name' => 'Project folder (for .env)',
            'ok' => is_writable(base_path()),
            'detail' => 'The installer creates .env here',
            'required' => true,
        ];

        return $checks;
    }

    public function passes(): bool
    {
        foreach ($this->checks() as $check) {
            if ($check['required'] && ! $check['ok']) {
                return false;
            }
        }

        return true;
    }

    /** @return array{group: string, name: string, ok: bool, detail: string, required: bool} */
    private function extension(string $name, bool $required, string $detail = ''): array
    {
        return [
            'group' => 'Extensions',
            'name' => $name,
            'ok' => extension_loaded($name),
            'detail' => $detail,
            'required' => $required,
        ];
    }
}
