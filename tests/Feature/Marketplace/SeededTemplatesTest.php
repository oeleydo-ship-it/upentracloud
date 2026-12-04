<?php

declare(strict_types=1);

use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ComposeValidator;
use Database\Seeders\TemplateSeeder;
use Symfony\Component\Yaml\Yaml;

beforeEach(fn () => $this->seed(TemplateSeeder::class));

it('seeds the marketplace apps', function () {
    expect(Template::query()->active()->orderBy('slug')->pluck('slug')->all())->toBe([
        'activepieces', 'appsmith', 'bagisto', 'baserow', 'bookstack', 'chatwoot', 'corteza', 'directus', 'dolibarr',
        'drupal', 'erpnext', 'espocrm', 'evershop', 'flarum', 'forgejo', 'frappe-crm', 'freshrss', 'ghost',
        'gitea', 'glitchtip', 'grafana', 'healthchecks', 'hedgedoc', 'hoppscotch', 'invoice-ninja', 'joomla',
        'kimai', 'listmonk', 'matomo', 'mattermost', 'mautic', 'meilisearch', 'metabase', 'minio',
        'modrix-commerce', 'monica', 'n8n', 'nextcloud', 'nocodb', 'nopcommerce', 'odoo', 'openproject', 'paperless-ngx', 'penpot',
        'plausible', 'pocketbase', 'prestashop', 'saleor', 'spree', 'strapi', 'twenty', 'umami', 'uptime-kuma', 'vaultwarden',
        'vikunja', 'wikijs', 'woocommerce', 'wordpress',
    ]);
});

it('only seeds templates that pass the safety checks', function () {
    $validator = new ComposeValidator;

    foreach (Template::all() as $template) {
        expect($validator->errors($template->docker_template, $template->environment_variables, $template->web_port))
            ->toBe([], "{$template->slug} failed validation");
    }
});

it('pins every image to an exact version', function () {
    foreach (Template::all() as $template) {
        preg_match_all('/image:\s*(\S+)/', $template->docker_template, $images);

        foreach ($images[1] as $image) {
            expect($image)->toMatch('/:([a-z]+-)?(v?\d+(\.\d+)+)(-[a-z0-9.-]+)?$/', "{$template->slug} uses {$image}");
        }
    }
});

it('asks customers only for what can not be generated', function () {
    foreach (Template::all() as $template) {
        foreach ($template->environment_variables as $variable) {
            if ($variable['required'] && $variable['generate'] === 'none' && $variable['default'] === null) {
                expect($variable['key'])->toEndWith('EMAIL', "{$template->slug} asks for {$variable['key']}");
            }
        }

        expect($template->description)->not->toBe('')
            ->and($template->min_ram_mb)->toBeGreaterThanOrEqual(256)
            ->and($template->ready_timeout)->toBeBetween(60, 1200);
    }
});

it('is safe to run twice', function () {
    $this->seed(TemplateSeeder::class);

    expect(Template::query()->count())->toBe(58);
});

it('never overwrites templates an admin has changed or retired', function () {
    Template::query()->where('slug', 'ghost')->update(['description' => 'Edited by an admin.', 'is_active' => false]);

    $this->seed(TemplateSeeder::class);

    $ghost = Template::query()->where('slug', 'ghost')->sole();
    expect($ghost->description)->toBe('Edited by an admin.')->and($ghost->is_active)->toBeFalse();
});

it('points the Penpot frontend at its backend and exporter services', function () {
    $compose = Yaml::parse(Template::query()->where('slug', 'penpot')->value('docker_template'));
    $frontend = collect($compose['services'])->first(fn (array $s) => str_starts_with($s['image'], 'penpotapp/frontend'));
    $services = array_keys($compose['services']);

    expect($services)->toContain('penpot-backend')->toContain('penpot-exporter')
        ->and($frontend['environment']['PENPOT_BACKEND_URI'])->toBe('http://penpot-backend:6060')
        ->and($frontend['environment']['PENPOT_EXPORTER_URI'])->toBe('http://penpot-exporter:6061');
});

it('serves Invoice Ninja through its own nginx in front of php-fpm', function () {
    $compose = Yaml::parse(Template::query()->where('slug', 'invoice-ninja')->value('docker_template'));

    expect($compose['services']['nginx']['ports'])->toBe(['127.0.0.1:{{UPENTRA_PORT}}:80'])
        ->and($compose['services']['app'])->not->toHaveKey('ports')
        ->and($compose['configs']['site']['content'])->toContain('fastcgi_pass app:9000;')
        ->and($compose['services'])->toHaveKey('redis');
});
