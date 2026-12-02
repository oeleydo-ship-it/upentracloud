<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\Favicon;
use App\Domains\Platform\Services\PlatformSettings;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Storage::fake('public');
    $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create();
});

function pngFavicon(string $name = 'icon.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 64, 64);
}

function svgFavicon(string $body): UploadedFile
{
    return UploadedFile::fake()->createWithContent('icon.svg', $body);
}

it('uses the Upentra default icon when none is uploaded', function () {
    expect(app(Favicon::class)->url())->toBeNull();

    $this->get('/login')
        ->assertOk()
        ->assertSee('href="/favicon.svg"', false)
        ->assertSee('href="/favicon.ico"', false);
});

it('stores an uploaded favicon on the public disk and audits it', function () {
    $this->actingAs($this->admin)
        ->post('/admin/settings/favicon', ['favicon' => pngFavicon()])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $path = app(PlatformSettings::class)->get(PlatformSettingKey::Favicon);
    expect($path)->toStartWith('branding/favicon-')->toEndWith('.png');
    Storage::disk('public')->assertExists($path);

    $log = AuditLog::query()->where('action', 'platform.setting_changed')->sole();
    expect($log->changes)->toEqual(['branding.favicon' => [null, $path]])
        ->and($log->user_id)->toBe($this->admin->id);
});

it('shows the uploaded favicon in every browser tab', function () {
    $this->actingAs($this->admin)->post('/admin/settings/favicon', ['favicon' => pngFavicon()]);
    $url = app(Favicon::class)->url();

    expect($url)->toStartWith('/storage/branding/favicon-');

    // Guest/auth page, app page and admin page all render the same root view.
    auth()->logout();
    $this->get('/login')->assertSee('href="'.$url.'"', false)->assertDontSee('href="/favicon.svg"', false);
    $this->actingAs($this->admin)->get('/dashboard')->assertSee('href="'.$url.'"', false);
    $this->actingAs($this->admin)->get('/admin/settings')
        ->assertSee('href="'.$url.'"', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('general.favicon_url', $url));
});

it('accepts svg and ico files', function () {
    $this->actingAs($this->admin)
        ->post('/admin/settings/favicon', ['favicon' => svgFavicon('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#0069ff"/></svg>')])
        ->assertSessionHasNoErrors();
    expect(app(Favicon::class)->type())->toBe('image/svg+xml');

    $ico = UploadedFile::fake()->createWithContent('icon.ico', (string) file_get_contents(public_path('favicon.ico')));
    $this->actingAs($this->admin)->post('/admin/settings/favicon', ['favicon' => $ico])->assertSessionHasNoErrors();
    expect(app(Favicon::class)->type())->toBe('image/x-icon');
});

it('replaces the previous file on a new upload', function () {
    $this->actingAs($this->admin)->post('/admin/settings/favicon', ['favicon' => pngFavicon()]);
    $first = app(Favicon::class)->path();

    $this->actingAs($this->admin)->post('/admin/settings/favicon', ['favicon' => pngFavicon('other.png')]);
    $second = app(Favicon::class)->path();

    expect($second)->not->toBe($first);
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);
});

it('rejects files that are not png, svg or ico', function (UploadedFile $file) {
    $this->actingAs($this->admin)
        ->post('/admin/settings/favicon', ['favicon' => $file])
        ->assertSessionHasErrors('favicon');

    expect(app(Favicon::class)->path())->toBeNull();
})->with([
    'jpeg' => fn () => UploadedFile::fake()->image('icon.jpg'),
    'pdf' => fn () => UploadedFile::fake()->create('icon.pdf', 10, 'application/pdf'),
    'html named svg' => fn () => UploadedFile::fake()->createWithContent('icon.svg', '<html><body>hi</body></html>'),
    'too large' => fn () => UploadedFile::fake()->image('icon.png')->size(600),
]);

it('rejects an svg that could run script', function (string $svg) {
    $this->actingAs($this->admin)
        ->post('/admin/settings/favicon', ['favicon' => svgFavicon($svg)])
        ->assertSessionHasErrors('favicon');

    expect(app(Favicon::class)->path())->toBeNull();
})->with([
    'script tag' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    'event handler' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect/></svg>',
    'foreign object' => '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><div/></foreignObject></svg>',
    'external link' => '<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)"><rect/></a></svg>',
]);

it('resets to the default icon and deletes the file', function () {
    $this->actingAs($this->admin)->post('/admin/settings/favicon', ['favicon' => pngFavicon()]);
    $path = app(Favicon::class)->path();

    $this->actingAs($this->admin)->delete('/admin/settings/favicon')->assertRedirect();

    expect(app(Favicon::class)->url())->toBeNull();
    Storage::disk('public')->assertMissing($path);
    expect(AuditLog::query()->where('action', 'platform.setting_changed')->count())->toBe(2);
});

it('blocks non super admins from changing the favicon', function () {
    $user = User::factory()->withPersonalTeam()->create();

    $this->actingAs($user)->post('/admin/settings/favicon', ['favicon' => pngFavicon()])->assertForbidden();
    $this->actingAs($user)->delete('/admin/settings/favicon')->assertForbidden();

    expect(app(Favicon::class)->path())->toBeNull();
    $this->post('/admin/settings/favicon', ['favicon' => pngFavicon()]);
    expect(app(Favicon::class)->path())->toBeNull();
});
