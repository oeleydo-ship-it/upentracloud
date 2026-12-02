<?php

declare(strict_types=1);

use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use Symfony\Component\Yaml\Yaml;

function runCortezaFix(): void
{
    $migration = require database_path('migrations/2026_12_02_210000_fix_corteza_https_redirect.php');
    $migration->up();
}

it('tells Corteza it is served over https so its sign-in redirect is accepted', function () {
    $compose = Yaml::parseFile(database_path('templates/corteza.yaml'))['compose'];
    $env = Yaml::parse($compose)['services']['corteza']['environment'];

    expect($env['HTTP_SSL_TERMINATED'])->toBe('true')
        ->and($env['AUTH_BASE_URL'])->toBe('{{UPENTRA_URL}}/auth')
        ->and($env['DOMAIN'])->toBe('{{UPENTRA_DOMAIN}}');
});

it('adds the https settings to an already stored Corteza template, keeping admin edits', function () {
    app(SyncTemplates::class)->handle();
    $template = Template::query()->where('slug', 'corteza')->sole();

    // As it was stored before the fix, plus an admin's own change.
    $old = preg_replace('/^[ \t]*(HTTP_SSL_TERMINATED|AUTH_BASE_URL|AUTH_SESSION_COOKIE_SECURE|#)[^\n]*\n/m', '', $template->docker_template);
    $old = str_replace('ACTIONLOG_ENABLED: "false"', 'ACTIONLOG_ENABLED: "true"', $old);
    $template->forceFill(['docker_template' => $old])->saveQuietly();
    expect($template->fresh()->docker_template)->not->toContain('HTTP_SSL_TERMINATED');

    runCortezaFix();
    runCortezaFix(); // safe to run twice

    $fixed = $template->fresh()->docker_template;
    $env = Yaml::parse($fixed)['services']['corteza']['environment'];

    expect(substr_count($fixed, 'HTTP_SSL_TERMINATED'))->toBe(1)
        ->and($env['HTTP_SSL_TERMINATED'])->toBe('true')
        ->and($env['AUTH_BASE_URL'])->toBe('{{UPENTRA_URL}}/auth')
        ->and($env['AUTH_SESSION_COOKIE_SECURE'])->toBe('true')
        ->and($env['ACTIONLOG_ENABLED'])->toBe('true');
});
