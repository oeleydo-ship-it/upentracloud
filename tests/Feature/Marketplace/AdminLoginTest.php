<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Enums\TeamRole;
use App\Models\User;
use Database\Seeders\TemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Yaml\Yaml;

function frappeLikeTemplate(array $overrides = []): Template
{
    return Template::factory()->create([
        'name' => 'Frappe CRM', 'slug' => 'frappe-crm', 'version' => '16.5.1', 'min_ram_mb' => 512,
        'environment_variables' => [
            ['key' => 'ADMIN_PASSWORD', 'label' => 'Administrator password', 'default' => null, 'required' => true, 'generate' => 'password'],
        ],
        'docker_template' => "services:\n  web:\n    image: ghcr.io/frappe/crm:v16.5.1\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:8080\"\n    environment:\n      P: \"{{ADMIN_PASSWORD}}\"\n",
        'admin_login' => AdminLogin::normalize(['login_path' => '/crm', 'username' => 'Administrator', 'password' => '{{ADMIN_PASSWORD}}']),
        ...$overrides,
    ]);
}

function installFor(User $owner, Server $server, string $slug): Application
{
    test()->actingAs($owner)->post("/marketplace/{$slug}/install", ['server' => $server->ulid, 'name' => 'crm'])->assertRedirect();

    $app = Application::withoutTeamScope()->latest('id')->firstOrFail();
    $app->domains()->update(['verified_at' => now(), 'certificate_status' => 'issued']);

    return $app;
}

beforeEach(function () {
    Queue::fake();
    FakeDns::install();
    $this->owner = User::factory()->withPersonalTeam()->create();
    $this->server = Server::factory()->ready()->create(['team_id' => $this->owner->current_team_id]);
});

it('generates an admin login for each install and stores it encrypted', function () {
    frappeLikeTemplate();

    $first = installFor($this->owner, $this->server, 'frappe-crm');
    $second = installFor($this->owner, $this->server, 'frappe-crm');

    $login = $first->templateInstall->admin_login;
    $password = $first->production()->variables()->where('key', 'ADMIN_PASSWORD')->value('value');
    $raw = (string) DB::table('template_installs')->where('application_id', $first->id)->value('admin_login');

    expect($login)->toMatchArray(['setup' => 'credentials', 'login_path' => '/crm', 'username' => 'Administrator'])
        ->and($login['password'])->toBe($password)->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and($second->templateInstall->admin_login['password'])->not->toBe($password)
        ->and($raw)->not->toContain($password)->not->toContain('Administrator');
});

it('shows the admin login on the app page, with the password only for members who see secrets', function () {
    frappeLikeTemplate();
    $app = installFor($this->owner, $this->server, 'frappe-crm');
    $password = $app->templateInstall->admin_login['password'];
    $host = $app->domains()->value('hostname');

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.setup', 'credentials')
        ->where('app.adminLogin.url', "https://{$host}/crm")
        ->where('app.adminLogin.username', 'Administrator')
        ->where('app.adminLogin.usernameLabel', 'Username')
        ->where('app.adminLogin.password', $password)
        ->where('app.adminLogin.hasPassword', true));

    $viewer = User::factory()->create();
    $this->owner->currentTeam->members()->attach($viewer->id, ['role' => TeamRole::Viewer->value]);
    $viewer->forceFill(['current_team_id' => $this->owner->current_team_id])->save();

    $this->actingAs($viewer)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.username', 'Administrator')
        ->where('app.adminLogin.password', null)
        ->where('app.adminLogin.hasPassword', true));
});

it('says to create the admin account on first visit when the app asks for it', function () {
    frappeLikeTemplate(['slug' => 'monica', 'admin_login' => AdminLogin::normalize([
        'first_visit' => true, 'login_path' => '/register', 'note' => 'Register your account on first visit.',
    ])]);
    $app = installFor($this->owner, $this->server, 'monica');
    $host = $app->domains()->value('hostname');

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.setup', 'first_visit')
        ->where('app.adminLogin.url', "https://{$host}/register")
        ->where('app.adminLogin.username', null)
        ->where('app.adminLogin.password', null)
        ->where('app.adminLogin.hasPassword', false)
        ->where('app.adminLogin.note', 'Register your account on first visit.'));
});

it('fills the login of an app installed before logins were stored from its variables', function () {
    $template = frappeLikeTemplate();
    $app = installFor($this->owner, $this->server, 'frappe-crm');
    TemplateInstall::withoutTeamScope()->where('application_id', $app->id)->update(['admin_login' => null]);
    $password = $app->production()->variables()->where('key', 'ADMIN_PASSWORD')->value('value');

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin.username', 'Administrator')
        ->where('app.adminLogin.password', $password));

    // Without the value the login needs (an install older than the template's admin setup), show nothing rather than guess.
    $app->production()->variables()->where('key', 'ADMIN_PASSWORD')->delete();

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin', null));
});

it('has no admin login card for apps not installed from the marketplace', function () {
    $app = Application::factory()->create(['team_id' => $this->owner->current_team_id, 'server_id' => $this->server->id]);

    $this->actingAs($this->owner)->get("/apps/{$app->ulid}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('app.adminLogin', null));
});

it('renders placeholders and refuses to guess missing values', function () {
    $login = new AdminLogin;
    $spec = AdminLogin::normalize(['username' => '{{ADMIN_EMAIL}}', 'password' => '{{ADMIN_PASSWORD}}', 'username_label' => 'Email', 'login_path' => 'admin/login']);

    expect($spec['login_path'])->toBe('/admin/login')
        ->and($login->render($spec, ['ADMIN_EMAIL' => 'me@example.com', 'ADMIN_PASSWORD' => 'pw']))
        ->toMatchArray(['username' => 'me@example.com', 'password' => 'pw', 'username_label' => 'Email'])
        ->and($login->render($spec, ['ADMIN_EMAIL' => 'me@example.com']))->toBeNull()
        ->and($login->render(null, []))->toBeNull()
        ->and(AdminLogin::normalize(null))->toBeNull()
        ->and(AdminLogin::normalize(['first_visit' => true, 'password' => 'x'])['password'])->toBeNull();
});

it('checks the admin block against the template variables', function () {
    $login = new AdminLogin;
    $variables = [['key' => 'ADMIN_PASSWORD']];

    expect($login->errors(AdminLogin::normalize(['username' => 'admin', 'password' => '{{ADMIN_PASSWORD}}']), $variables))->toBe([])
        ->and($login->errors(AdminLogin::normalize(['username' => '{{UPENTRA_DOMAIN}}', 'password' => '{{ADMIN_PASSWORD}}']), $variables))->toBe([])
        ->and($login->errors(AdminLogin::normalize(['username' => 'admin', 'password' => '{{NOPE}}']), $variables))
        ->toBe(["The admin password uses {{NOPE}}, which isn't declared."])
        ->and($login->errors(AdminLogin::normalize(['username' => 'admin']), $variables))->toHaveCount(1)
        ->and($login->errors(AdminLogin::normalize(['first_visit' => true, 'login_path' => '/ x']), $variables))->toHaveCount(1);
});

it('gives every marketplace template an admin login or a first-visit note', function () {
    $this->seed(TemplateSeeder::class);
    $login = new AdminLogin;

    foreach (Template::all() as $template) {
        $spec = $template->admin_login;

        expect($spec)->not->toBeNull("{$template->slug} has no admin block")
            ->and($login->errors($spec, $template->environment_variables))->toBe([], "{$template->slug} admin block");

        if ($spec['setup'] === AdminLogin::FIRST_VISIT) {
            expect($spec['note'])->not->toBeNull("{$template->slug} needs a first-visit note");
        } else {
            expect($spec['password'])->not->toBeNull();
        }
    }

    expect(Template::query()->where('admin_login->setup', 'credentials')->count())->toBe(21);
});

it('creates the admin with a generated password where the app supports it', function () {
    $this->seed(TemplateSeeder::class);

    foreach (['nextcloud' => 'NEXTCLOUD_ADMIN_PASSWORD', 'paperless-ngx' => 'PAPERLESS_ADMIN_PASSWORD', 'openproject' => 'OPENPROJECT_SEED_ADMIN_USER_PASSWORD'] as $slug => $setting) {
        $template = Template::query()->where('slug', $slug)->sole();
        $variable = collect($template->environment_variables)->firstWhere('key', 'ADMIN_PASSWORD');

        expect($variable['generate'])->toBe('password')
            ->and($template->docker_template)->toContain("{$setting}: \"{{ADMIN_PASSWORD}}\"")
            ->and($template->admin_login['password'])->toBe('{{ADMIN_PASSWORD}}');
    }
});

it('adds the admin block to templates seeded before it existed, and leaves set ones alone', function () {
    $this->seed(TemplateSeeder::class);
    Template::query()->where('slug', 'frappe-crm')->update(['admin_login' => null]);
    Template::query()->where('slug', 'erpnext')->update(['admin_login' => json_encode(AdminLogin::normalize(['username' => 'edited', 'password' => '{{ADMIN_PASSWORD}}']))]);

    app(SyncTemplates::class)->handle();

    expect(Template::query()->where('slug', 'frappe-crm')->sole()->admin_login)
        ->toMatchArray(['username' => 'Administrator', 'password' => '{{ADMIN_PASSWORD}}', 'login_path' => '/crm'])
        ->and(Template::query()->where('slug', 'erpnext')->sole()->admin_login['username'])->toBe('edited');
});

it('skips a template file whose admin block uses an undeclared variable', function () {
    $dir = sys_get_temp_dir().'/upentra-admin-'.uniqid();
    mkdir($dir);
    $file = Yaml::parseFile(database_path('templates/grafana.yaml'));
    $file['admin']['password'] = '{{MISSING}}';
    file_put_contents("{$dir}/grafana.yaml", Yaml::dump($file, 4));

    $result = app(SyncTemplates::class)->handle($dir);

    expect($result['added'])->toBe([])
        ->and($result['errors']['grafana.yaml'])->toContain('{{MISSING}}');

    unlink("{$dir}/grafana.yaml");
    rmdir($dir);
});

it('moves existing Nextcloud, Paperless and OpenProject templates to the admin setup', function () {
    $this->seed(TemplateSeeder::class);
    Template::query()->where('slug', 'openproject')->update([
        'docker_template' => "services:\n  web:\n    image: openproject/openproject:15.1.0\n",
        'environment_variables' => json_encode([]),
        'admin_login' => null,
    ]);

    (require database_path('migrations/2026_12_02_000100_set_up_admin_accounts_in_templates.php'))->up();

    $template = Template::query()->where('slug', 'openproject')->sole();
    expect($template->docker_template)->toContain('OPENPROJECT_SEED_ADMIN_USER_PASSWORD')
        ->and(array_column($template->environment_variables, 'key'))->toContain('ADMIN_PASSWORD')
        ->and($template->admin_login['username'])->toBe('admin')
        ->and($template->description)->not->toContain('password admin');
});
