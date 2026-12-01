<?php

declare(strict_types=1);

use App\Domains\Marketplace\Models\Template;
use Database\Seeders\TemplateSeeder;
use Symfony\Component\Yaml\Yaml;

beforeEach(fn () => $this->seed(TemplateSeeder::class));

/** @return array<string, mixed> */
function seededCompose(string $slug): array
{
    return Yaml::parse(Template::query()->where('slug', $slug)->value('docker_template'));
}

dataset('open source apps', [
    'wikijs' => ['wikijs', 'cms', 3000, 'ghcr.io/requarks/wiki:2.5.314'],
    'hedgedoc' => ['hedgedoc', 'cms', 3000, 'quay.io/hedgedoc/hedgedoc:1.12.3'],
    'joomla' => ['joomla', 'cms', 80, 'joomla:5.4.10-php8.3-apache'],
    'drupal' => ['drupal', 'cms', 80, 'drupal:11.3.23-apache'],
    'listmonk' => ['listmonk', 'crm', 9000, 'listmonk/listmonk:v6.2.0'],
    'espocrm' => ['espocrm', 'crm', 80, 'espocrm/espocrm:10.1.4-apache'],
    'dolibarr' => ['dolibarr', 'erp', 80, 'dolibarr/dolibarr:24.0.4'],
    'kimai' => ['kimai', 'erp', 8001, 'kimai/kimai2:2.74.0'],
    'mattermost' => ['mattermost', 'dev_tools', 8065, 'mattermost/mattermost-team-edition:12.1.0'],
    'healthchecks' => ['healthchecks', 'dev_tools', 8000, 'healthchecks/healthchecks:v5.0.3'],
    'hoppscotch' => ['hoppscotch', 'dev_tools', 80, 'hoppscotch/hoppscotch:2026.11.0'],
    'baserow' => ['baserow', 'dev_tools', 80, 'baserow/baserow:2.4.3'],
    'frappe-crm' => ['frappe-crm', 'crm', 8080, 'ghcr.io/frappe/crm:v16.5.1'],
    'monica' => ['monica', 'crm', 80, 'monica:4.1.2-apache'],
    'corteza' => ['corteza', 'crm', 80, 'cortezaproject/corteza:2026.9.0'],
]);

it('publishes the official image on its web port', function (string $slug, string $category, int $port, string $image) {
    $template = Template::query()->where('slug', $slug)->sole();
    $published = collect(seededCompose($slug)['services'])->first(fn (array $s) => isset($s['ports']));

    expect($template->is_active)->toBeTrue()
        ->and($template->category->value)->toBe($category)
        ->and($template->web_port)->toBe($port)
        ->and($published['image'])->toBe($image)
        ->and($published['ports'])->toBe(["127.0.0.1:{{UPENTRA_PORT}}:{$port}"]);
})->with('open source apps');

it('keeps every database password generated, never typed in', function (string $slug) {
    $variables = collect(Template::query()->where('slug', $slug)->sole()->environment_variables)->keyBy('key');

    foreach ($variables as $key => $variable) {
        if (str_contains($key, 'PASSWORD') || str_contains($key, 'SECRET') || str_ends_with($key, '_KEY')) {
            expect($variable['generate'])->not->toBe('none', "{$slug} asks for {$key}");
        }
    }
})->with('open source apps');

it('installs Joomla without the browser installer', function () {
    $env = seededCompose('joomla')['services']['joomla']['environment'];

    expect($env)->toHaveKeys(['JOOMLA_SITE_NAME', 'JOOMLA_ADMIN_USER', 'JOOMLA_ADMIN_USERNAME', 'JOOMLA_ADMIN_PASSWORD', 'JOOMLA_ADMIN_EMAIL'])
        ->and($env['JOOMLA_DB_HOST'])->toBe('db');
});

it('installs and upgrades the Listmonk schema before it starts', function () {
    $listmonk = seededCompose('listmonk')['services']['listmonk'];

    expect($listmonk['command'][2])->toContain('--install --idempotent --yes')->toContain('--upgrade --yes')
        ->and($listmonk['environment']['LISTMONK_app__address'])->toBe('0.0.0.0:9000');
});

it('runs the EspoCRM daemon on the same files as the web app', function () {
    $services = seededCompose('espocrm')['services'];

    expect($services['daemon']['entrypoint'])->toBe('docker-daemon.sh')
        ->and($services['daemon']['image'])->toBe($services['espocrm']['image'])
        ->and($services['daemon']['volumes'])->toBe($services['espocrm']['volumes']);
});

it('lets Kimai answer the health check and the app domain', function () {
    $env = seededCompose('kimai')['services']['kimai']['environment'];

    // Kimai splits TRUSTED_HOSTS on "|": a comma list is read as one regex and trusts nothing.
    expect($env['TRUSTED_HOSTS'])->toBe('localhost|127.0.0.1|{{UPENTRA_DOMAIN}}')
        ->and($env['DATABASE_URL'])->toStartWith('mysql://kimai:{{DB_PASSWORD}}@db:3306/kimai');
});

it('creates the Healthchecks admin after migrating and before the web server starts', function () {
    $services = seededCompose('healthchecks')['services'];
    $setup = implode(' ', (array) $services['setup']['command']);

    expect($services['web']['depends_on']['setup']['condition'])->toBe('service_completed_successfully')
        ->and($setup)->toContain('manage.py migrate &&')->toContain('create_superuser')
        ->and($services['web']['environment']['REGISTRATION_OPEN'])->toBe('False')
        ->and($services['web']['environment']['ALLOWED_HOSTS'])->toContain('127.0.0.1')->toContain('{{UPENTRA_DOMAIN}}');
});

it('lets Baserow answer the ready check on 127.0.0.1 as well as its domain', function () {
    $env = seededCompose('baserow')['services']['baserow']['environment'];

    expect($env['BASEROW_PUBLIC_URL'])->toBe('{{UPENTRA_URL}}')
        ->and($env['BASEROW_EXTRA_PUBLIC_URLS'])->toBe('http://127.0.0.1:{{UPENTRA_PORT}}');
});

it('runs the Hoppscotch migrations before the app starts and serves everything on one port', function () {
    $services = seededCompose('hoppscotch')['services'];

    expect($services['hoppscotch']['depends_on']['migrate']['condition'])->toBe('service_completed_successfully')
        ->and($services['migrate']['command'])->toBe(['pnpm exec prisma migrate deploy'])
        ->and($services['hoppscotch']['environment']['ENABLE_SUBPATH_BASED_ACCESS'])->toBe('true');
});

it('points Mattermost at its own Postgres and public URL', function () {
    $env = seededCompose('mattermost')['services']['mattermost']['environment'];

    expect($env['MM_SQLSETTINGS_DRIVERNAME'])->toBe('postgres')
        ->and($env['MM_SQLSETTINGS_DATASOURCE'])->toStartWith('postgres://mattermost:{{DB_PASSWORD}}@db:5432/mattermost')
        ->and($env['MM_SERVICESETTINGS_SITEURL'])->toBe('{{UPENTRA_URL}}');
});

it('creates the Frappe CRM site with the crm app before serving it', function () {
    $services = seededCompose('frappe-crm')['services'];
    $createSite = implode(' ', (array) $services['create-site']['command']);

    // gunicorn preloads the site: started before the site exists, it stays broken ("Module Core not found").
    foreach (['backend', 'queue', 'scheduler', 'websocket'] as $service) {
        expect($services[$service]['depends_on']['create-site']['condition'])->toBe('service_completed_successfully');
    }

    expect($createSite)->toContain('--install-app crm')->toContain('--admin-password={{ADMIN_PASSWORD}}')
        ->and($services['frontend']['environment']['BACKEND'])->toBe('backend:8000')
        ->and($services['frontend']['environment']['SOCKETIO'])->toBe('websocket:9000');
});

it('starts the ERPNext app services only after its site exists', function () {
    $services = seededCompose('erpnext')['services'];

    foreach (['backend', 'queue-long', 'queue-short', 'scheduler', 'websocket'] as $service) {
        expect($services[$service]['depends_on']['create-site']['condition'])->toBe('service_completed_successfully', $service);
    }

    // bench in ERPNext v15 has no --mariadb-user-host-login-scope: it fails with "No such option".
    expect(implode(' ', (array) $services['create-site']['command']))
        ->toContain('bench new-site --no-mariadb-socket')->not->toContain('--mariadb-user-host-login-scope');
});

it('runs Monica in production behind the proxy with its own key', function () {
    $env = seededCompose('monica')['services']['monica']['environment'];

    expect($env['APP_ENV'])->toBe('production')
        ->and($env['APP_KEY'])->toBe('{{APP_KEY}}')
        ->and($env['APP_URL'])->toBe('{{UPENTRA_URL}}')
        ->and($env['APP_TRUSTED_PROXIES'])->toBe('*');
});

it('keeps Corteza sign-ins across restarts and points it at its own Postgres', function () {
    $env = seededCompose('corteza')['services']['corteza']['environment'];

    expect($env['AUTH_JWT_SECRET'])->toBe('{{AUTH_JWT_SECRET}}')
        ->and($env['DB_DSN'])->toStartWith('postgres://corteza:{{DB_PASSWORD}}@db:5432/corteza')
        ->and($env['DOMAIN'])->toBe('{{UPENTRA_DOMAIN}}');
});
