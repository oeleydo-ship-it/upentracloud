<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\ComposeValidator;
use App\Domains\Servers\Models\Server;
use App\Models\User;
use Database\Seeders\TemplateSeeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function ecommerceCompose(string $slug): array
{
    return Yaml::parse(ComposeRenderer::placeholdersToVariables(
        Template::query()->where('slug', $slug)->value('docker_template'),
    ));
}

dataset('ecommerce templates', [
    // slug, published image, web port, min RAM (MB), login path, username
    'woocommerce' => ['woocommerce', 'wordpress:7.1.5-php8.3-apache', 80, 1024, '/wp-admin/', 'admin'],
    'bagisto' => ['bagisto', 'webkul/bagisto:2.5.2', 80, 1536, '/admin/login', 'owner@example.com'],
    'saleor' => ['saleor', 'nginx:1.27.3-alpine', 80, 2048, '/dashboard/', 'owner@example.com'],
    'nopcommerce' => ['nopcommerce', 'nopcommerceteam/nopcommerce:5.00.1', 80, 1536, '/login', 'owner@example.com'],
]);

describe('syncing and validating', function () {
    beforeEach(fn () => $this->seed(TemplateSeeder::class));

    it('lists the store under ecommerce, publishing only its web port', function (string $slug, string $image, int $port, int $ram) {
        $template = Template::query()->where('slug', $slug)->sole();
        $published = collect(ecommerceCompose($slug)['services'])->filter(fn (array $s) => isset($s['ports']));

        expect($template->is_active)->toBeTrue()
            ->and($template->category->value)->toBe('ecommerce')
            ->and($template->web_port)->toBe($port)
            ->and($template->min_ram_mb)->toBe($ram)
            ->and($published)->toHaveCount(1)
            ->and($published->first()['image'])->toBe($image)
            ->and($published->first()['ports'])->toBe(['127.0.0.1:${UPENTRA_PORT}:'.$port]);
    })->with('ecommerce templates');

    it('passes the compose safety checks', function (string $slug) {
        $template = Template::query()->where('slug', $slug)->sole();

        expect((new ComposeValidator)->errors($template->docker_template, $template->environment_variables, $template->web_port))->toBe([])
            ->and((new AdminLogin)->errors($template->admin_login, $template->environment_variables))->toBe([]);
    })->with('ecommerce templates');

    it('generates every secret and only asks for the admin email', function (string $slug) {
        $variables = collect(Template::query()->where('slug', $slug)->sole()->environment_variables)->keyBy('key');

        expect($variables['ADMIN_EMAIL']['generate'])->toBe('none')
            ->and($variables['ADMIN_PASSWORD']['generate'])->toBe('password');

        foreach ($variables->except('ADMIN_EMAIL') as $key => $variable) {
            expect($variable['generate'])->not->toBe('none', "{$slug} asks for {$key}");
        }
    })->with('ecommerce templates');

    it('sets up the admin account itself, so the login is known before the first visit', function (string $slug, string $image, int $port, int $ram, string $path, string $username) {
        $login = Template::query()->where('slug', $slug)->sole()->admin_login;

        expect($login['setup'])->toBe(AdminLogin::CREDENTIALS)
            ->and($login['login_path'])->toBe($path)
            ->and($login['password'])->toBe('{{ADMIN_PASSWORD}}')
            ->and($login['username'])->toBe($username === 'admin' ? 'admin' : '{{ADMIN_EMAIL}}');
    })->with('ecommerce templates');

    it('adds each store once from its template file', function () {
        Template::query()->whereIn('slug', ['woocommerce', 'bagisto', 'saleor', 'nopcommerce'])->delete();

        $result = app(SyncTemplates::class)->handle();
        $again = app(SyncTemplates::class)->handle();

        expect($result['added'])->toEqualCanonicalizing(['woocommerce', 'bagisto', 'saleor', 'nopcommerce'])
            ->and($result['errors'])->toBe([])
            ->and($again['added'])->toBe([])
            ->and($again['skipped'])->toContain('woocommerce', 'bagisto', 'saleor', 'nopcommerce');
    });
});

describe('how each store installs', function () {
    beforeEach(fn () => $this->seed(TemplateSeeder::class));

    it('installs WordPress and WooCommerce with WP-CLI on the same files', function () {
        $services = ecommerceCompose('woocommerce')['services'];
        $script = $services['setup']['command'][2];

        expect($services['setup']['image'])->toBe('wordpress:cli-3.0.1-php8.3')
            ->and($services['setup']['user'])->toBe('33:33')
            ->and($services['setup']['restart'])->toBe('on-failure')
            ->and($services['setup']['volumes'])->toBe($services['wordpress']['volumes'])
            ->and($services['setup']['environment']['WORDPRESS_DB_PASSWORD'])->toBe($services['wordpress']['environment']['WORDPRESS_DB_PASSWORD'])
            ->and($script)->toContain('wp core is-installed')
            ->and($script)->toContain('--admin_user=admin --admin_password="$$ADMIN_PASSWORD"')
            ->and($script)->toContain('wp plugin install woocommerce --version=11.3.1')
            ->and($script)->toContain('wp plugin activate woocommerce');
    });

    it('replaces only the default Bagisto admin password, and keeps one changed later', function () {
        $bagisto = ecommerceCompose('bagisto')['services']['bagisto'];
        $script = $bagisto['command'][2];

        expect($bagisto['environment']['APP_KEY'])->toBe('${APP_KEY}')
            ->and($bagisto['environment']['APP_URL'])->toBe('${UPENTRA_URL}')
            ->and($script)->toContain('password_verify("admin123"')
            ->and($script)->toContain('password_hash(getenv("ADMIN_PASSWORD")')
            ->and($script)->toEndWith("exec /usr/bin/supervisord -n -c /etc/supervisor/supervisord.conf\n")
            ->and($bagisto['volumes'])->toBe(['mysql:/var/lib/mysql', 'storage:/var/www/bagisto/storage']);
    });

    it('routes Saleor through nginx and creates its admin once', function () {
        $compose = ecommerceCompose('saleor');
        $services = $compose['services'];
        $site = $compose['configs']['site']['content'];
        $init = $services['init']['command'][2];

        expect(array_keys($services))->toEqualCanonicalizing(['proxy', 'api', 'worker', 'init', 'dashboard', 'db', 'redis'])
            ->and($services['api']['depends_on']['init']['condition'])->toBe('service_completed_successfully')
            ->and($services['api']['environment']['DEBUG'])->toBe('False')
            ->and($services['api']['environment']['PUBLIC_URL'])->toBe('${UPENTRA_URL}')
            ->and($services['dashboard']['environment']['API_URL'])->toBe('${UPENTRA_URL}/graphql/')
            ->and($services['api']['command'][2])->toContain('RSA_PRIVATE_KEY="$$(cat /keys/jwt.pem)"')
            ->and($init)->toContain('python manage.py migrate --no-input')
            ->and($init)->toContain('python manage.py createsuperuser --no-input')
            ->and($site)->toContain('proxy_pass http://api:8000;')
            ->and($site)->toContain('proxy_pass http://dashboard:80;')
            ->and($site)->toContain('absolute_redirect off;');
    });

    it('fills in the nopCommerce installer once and lets Docker restart it', function () {
        $services = ecommerceCompose('nopcommerce')['services'];
        $script = $services['setup']['command'][2];

        expect($services['nopcommerce']['restart'])->toBe('unless-stopped')
            ->and($services['nopcommerce']['volumes'])->toContain('app_data:/app/App_Data')
            ->and($services['setup']['image'])->toBe('curlimages/curl:8.23.0')
            ->and($script)->toContain('already installed')
            ->and($script)->toContain('--data-urlencode "AdminPassword=$$ADMIN_PASSWORD"')
            ->and($script)->toContain('DataProvider=2')
            ->and($script)->toContain('/install/restartapplication');
    });
});

describe('the admin login on the app page', function () {
    beforeEach(function () {
        Queue::fake();
        FakeDns::install();
        $this->seed(TemplateSeeder::class);
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id, 'size' => null]);
    });

    it('shows the generated admin login once the store is installed', function (string $slug, string $image, int $port, int $ram, string $path, string $username) {
        $this->actingAs($this->owner)->post("/marketplace/{$slug}/install", [
            'server' => $this->server->ulid,
            'name' => 'shop',
            'values' => ['ADMIN_EMAIL' => 'owner@example.com'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $app = Application::withoutTeamScope()->latest('id')->firstOrFail();
        $app->domains()->update(['verified_at' => now(), 'certificate_status' => 'issued']);
        $host = $app->domains()->value('hostname');
        $password = $app->production()->variables()->where('key', 'ADMIN_PASSWORD')->value('value');

        expect($password)->toMatch('/^[A-Za-z0-9]{32}$/');

        $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('app.adminLogin.setup', 'credentials')
            ->where('app.adminLogin.url', "https://{$host}{$path}")
            ->where('app.adminLogin.username', $username)
            ->where('app.adminLogin.password', $password)
            ->where('app.adminLogin.hasPassword', true));
    })->with('ecommerce templates');
});
