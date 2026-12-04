<?php

declare(strict_types=1);

use App\Domains\Applications\Actions\DeleteApplication;
use App\Domains\Applications\Jobs\RemoveAppFromServer;
use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Testing\FakeSshService;
use App\Models\User;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * One site whose certificate is gone makes `nginx -t` fail for every site on the server,
 * so deleting an app, a domain or a certificate must never break another app's deploy.
 */

/** A throwaway folder standing in for `/` on the server. */
function fakeServerRoot(): string
{
    $root = str_replace('\\', '/', sys_get_temp_dir()).'/upentra-nginx-'.Str::random(8);
    File::ensureDirectoryExists("{$root}/etc/nginx/sites-enabled");
    File::ensureDirectoryExists("{$root}/etc/nginx/sites-available");
    File::ensureDirectoryExists("{$root}/etc/nginx/upentra");
    File::ensureDirectoryExists("{$root}/etc/upentra/certs");

    return $root;
}

function enabledSite(string $root, string $slug, string $config): string
{
    $path = "{$root}/etc/nginx/sites-enabled/upentra-{$slug}.conf";
    file_put_contents($path, $config);
    copy($path, "{$root}/etc/nginx/sites-available/upentra-{$slug}.conf");

    return $path;
}

function letsEncryptSite(string $root, string $host): string
{
    return "server {\n    listen 443 ssl http2;\n    server_name {$host};\n"
        ."    ssl_certificate {$root}/etc/letsencrypt/live/{$host}/fullchain.pem;\n"
        ."    ssl_certificate_key {$root}/etc/letsencrypt/live/{$host}/privkey.pem;\n}\n";
}

function issuedCertificate(string $root, string $host): void
{
    File::ensureDirectoryExists("{$root}/etc/letsencrypt/live/{$host}");
    file_put_contents("{$root}/etc/letsencrypt/live/{$host}/fullchain.pem", 'cert');
    file_put_contents("{$root}/etc/letsencrypt/live/{$host}/privkey.pem", 'key');
}

/** Runs a rendered root script with every /etc path moved into $root. */
function runOnFakeServer(string $script, string $root): ProcessResult
{
    $path = "{$root}/script.sh";
    file_put_contents($path, str_replace('/etc/', "{$root}/etc/", $script));
    // On Windows `bash` on the PATH may be WSL's, which can't see these paths.
    $gitBash = 'C:\\Program Files\\Git\\bin\\bash.exe';

    return Process::run([PHP_OS_FAMILY === 'Windows' && is_file($gitBash) ? $gitBash : 'bash', $path]);
}

afterEach(function () {
    foreach (glob(str_replace('\\', '/', sys_get_temp_dir()).'/upentra-nginx-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

it('points another site whose certificate is gone at a placeholder before nginx is tested', function () {
    $root = fakeServerRoot();
    file_put_contents("{$root}/etc/upentra/certs/placeholder.pem", 'placeholder');
    file_put_contents("{$root}/etc/upentra/certs/placeholder.key", 'placeholder');
    issuedCertificate($root, 'good.example.com');
    $broken = enabledSite($root, 'baserow-zdsyaz', letsEncryptSite($root, 'baserow-zdsyaz.upentra.com'));
    $good = enabledSite($root, 'good', letsEncryptSite($root, 'good.example.com'));
    $own = enabledSite($root, 'shop', letsEncryptSite($root, 'shop.example.com'));

    $script = "set -euo pipefail\n".app(ScriptRenderer::class)->render('deploy.heal-nginx-certificates', ['slug' => 'shop']);
    $result = runOnFakeServer($script, $root);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(file_get_contents($broken))
        ->toContain("    ssl_certificate {$root}/etc/upentra/certs/placeholder.pem;\n")
        ->toContain("    ssl_certificate_key {$root}/etc/upentra/certs/placeholder.key;\n")
        ->not->toContain('letsencrypt')
        ->and(file_get_contents($good))->toBe(letsEncryptSite($root, 'good.example.com'))
        // The site being installed keeps its own certificate: that's for its own deploy to report.
        ->and(file_get_contents($own))->toBe(letsEncryptSite($root, 'shop.example.com'))
        ->and($result->output())->toContain('upentra-baserow-zdsyaz.conf')
        ->toContain("{$root}/etc/letsencrypt/live/baserow-zdsyaz.upentra.com/fullchain.pem");
});

it('checks other sites for missing certificates before testing nginx in every deploy', function () {
    $script = app(ScriptRenderer::class)->render('deploy.install-site', ['slug' => 'shop', 'config' => 'server {}']);

    expect($script)->toContain('placeholder.pem')
        // nginx's own verdict still decides, and the previous site stays when it says no.
        ->toContain('the previous one is still active')
        ->and(strpos($script, 'placeholder.pem'))->toBeLessThan(strpos($script, 'if ! nginx -t'));
});

it('keeps a certificate an enabled nginx site still uses', function () {
    $root = fakeServerRoot();
    issuedCertificate($root, 'shop.example.com');
    enabledSite($root, 'shop', letsEncryptSite($root, 'shop.example.com'));

    $script = app(ScriptRenderer::class)->render('domains.remove-certificate', ['hostname' => 'shop.example.com']);
    $result = runOnFakeServer(str_replace('certbot delete', 'echo DELETED', $script), $root);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($result->output())->toContain('upentra-shop.conf')
        ->not->toContain('DELETED');

    unlink("{$root}/etc/nginx/sites-enabled/upentra-shop.conf");
    expect(runOnFakeServer(str_replace('certbot delete', 'echo DELETED', $script), $root)->output())->toContain('DELETED');
});

it('deletes a deleted app\'s certificates only after its nginx site is gone', function () {
    Queue::fake();
    $ssh = FakeSshService::install();
    $app = Application::factory()->create(['slug' => 'baserow-zdsyaz']);
    Domain::query()->forceCreate(['ulid' => (string) Str::ulid(), 'team_id' => $app->team_id, 'application_id' => $app->id,
        'hostname' => 'baserow-zdsyaz.example.com', 'kind' => 'custom', 'verified_at' => now(), 'certificate_status' => 'issued']);

    app(DeleteApplication::class)->handle($app, User::factory()->create());

    // Nothing is deleted while the site may still be live (a running deploy holds the lock).
    expect(collect($ssh->scripts)->pluck('script')->implode("\n"))->not->toContain('certbot delete');

    $job = null;
    Queue::assertPushed(RemoveAppFromServer::class, function (RemoveAppFromServer $pushed) use (&$job) {
        $job = $pushed;

        return $pushed->certificates === ['baserow-zdsyaz.example.com'];
    });
    app()->call([$job->withFakeQueueInteractions(), 'handle']);

    $script = collect($ssh->scripts)->pluck('script')->implode("\n");
    $siteRemoved = strpos($script, "rm -f '/etc/nginx/sites-enabled/upentra-baserow-zdsyaz.conf'");
    expect($siteRemoved)->not->toBeFalse()
        // First thing: stopping containers can be slow enough to time the script out.
        ->and($siteRemoved)->toBeLessThan(strpos($script, 'pm2 delete'))
        ->and($siteRemoved)->toBeLessThan(strpos($script, "certbot delete --cert-name 'baserow-zdsyaz.example.com'"));
});

it('repairs a server: removes sites of apps that are gone and heals missing certificates', function () {
    $ssh = FakeSshService::install();
    $server = Server::factory()->ready()->create(['name' => 'web-1']);
    Application::factory()->create(['slug' => 'modrix-crm', 'server_id' => $server->id, 'team_id' => $server->team_id]);
    Application::factory()->create(['slug' => 'baserow-zdsyaz', 'server_id' => $server->id, 'team_id' => $server->team_id])->delete();
    Application::factory()->create(['slug' => 'elsewhere']);

    $this->artisan('servers:repair-nginx', ['server' => $server->ulid])->assertSuccessful();

    $script = collect($ssh->scripts)->pluck('script')->implode("\n");
    expect($script)->toContain("'modrix-crm'")
        ->not->toContain("'baserow-zdsyaz'")
        ->not->toContain("'elsewhere'")
        ->toContain('placeholder.pem')
        ->toContain('nginx -t');

    // And on a real filesystem: the deleted app's site goes, the live one stays.
    $root = fakeServerRoot();
    $live = enabledSite($root, 'modrix-crm', "server {\n    listen 80;\n}\n");
    $orphan = enabledSite($root, 'baserow-zdsyaz', letsEncryptSite($root, 'baserow-zdsyaz.upentra.com'));
    file_put_contents("{$root}/etc/nginx/upentra/baserow-zdsyaz.upstream", 'server 127.0.0.1:3000;');
    $rendered = app(ScriptRenderer::class)->render('deploy.repair-nginx', ['slugs' => ['modrix-crm']]);
    $result = runOnFakeServer(str_replace(['nginx -t', 'systemctl reload nginx'], 'true', $rendered), $root);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(file_exists($live))->toBeTrue()
        ->and(file_exists("{$root}/etc/nginx/sites-available/upentra-modrix-crm.conf"))->toBeTrue()
        ->and(file_exists($orphan))->toBeFalse()
        ->and(file_exists("{$root}/etc/nginx/sites-available/upentra-baserow-zdsyaz.conf"))->toBeFalse()
        ->and(file_exists("{$root}/etc/nginx/upentra/baserow-zdsyaz.upstream"))->toBeFalse()
        ->and($result->output())->toContain('upentra-baserow-zdsyaz.conf');
});

it('refuses to repair a server it does not know', function () {
    FakeSshService::install();

    $this->artisan('servers:repair-nginx', ['server' => 'nope'])->assertFailed();
});
