<?php

declare(strict_types=1);

use App\Domains\Marketplace\Actions\ApplyTemplateFile;
use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use App\Models\User;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = storage_path('framework/testing/templates-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    File::copy(database_path('templates/ghost.yaml'), "{$this->dir}/ghost.yaml");
    $this->path = "{$this->dir}/ghost.yaml";
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** Rewrites the copied ghost.yaml with $replace applied to its text. */
function editTemplateFile(string $path, string $search, string $replace): void
{
    $text = File::get($path);
    expect($text)->toContain($search);
    File::put($path, str_replace($search, $replace, $text));
}

it('records the source file and hash when adding', function () {
    app(SyncTemplates::class)->handle($this->dir);

    $ghost = Template::query()->where('slug', 'ghost')->sole();
    expect($ghost->source_file)->toBe('ghost.yaml')
        ->and($ghost->source_hash)->toBe(hash_file('sha256', $this->path));
});

it('updates an unedited template when its file changes', function () {
    app(SyncTemplates::class)->handle($this->dir);
    Template::query()->where('slug', 'ghost')->update(['is_active' => false]);
    editTemplateFile($this->path, "version: '5.105.0'", "version: '99.0.0'");

    $result = app(SyncTemplates::class)->handle($this->dir);

    $ghost = Template::query()->where('slug', 'ghost')->sole();
    expect($result['updated'])->toBe(['ghost'])
        ->and($ghost->version)->toBe('99.0.0')
        ->and($ghost->is_active)->toBeFalse()
        ->and($ghost->source_hash)->toBe(hash_file('sha256', $this->path));
});

it('leaves an unchanged file alone', function () {
    app(SyncTemplates::class)->handle($this->dir);
    $before = Template::query()->where('slug', 'ghost')->sole()->updated_at;
    $this->travel(1)->minutes();

    $result = app(SyncTemplates::class)->handle($this->dir);

    expect($result['skipped'])->toBe(['ghost'])
        ->and($result['updated'])->toBe([])
        ->and(Template::query()->where('slug', 'ghost')->sole()->updated_at->equalTo($before))->toBeTrue();
});

it('holds an edited template and flags the update', function () {
    app(SyncTemplates::class)->handle($this->dir);
    $ghost = Template::query()->where('slug', 'ghost')->sole();
    $ghost->forceFill(['edited_at' => now(), 'description' => 'Edited by an admin.'])->save();
    $version = $ghost->version;
    File::append($this->path, "\n# a newer file\n");

    $result = app(SyncTemplates::class)->handle($this->dir);

    $ghost->refresh();
    expect($result['held'])->toBe(['ghost'])
        ->and($ghost->update_available)->toBeTrue()
        ->and($ghost->description)->toBe('Edited by an admin.')
        ->and($ghost->version)->toBe($version);
});

it('leaves a template alone when its new file is invalid', function () {
    app(SyncTemplates::class)->handle($this->dir);
    $before = Template::query()->where('slug', 'ghost')->sole()->docker_template;
    // A raw $ variable is refused by ComposeValidator.
    editTemplateFile($this->path, '    services:', '    services: # $HOME');

    $result = app(SyncTemplates::class)->handle($this->dir);

    expect($result['errors'])->toHaveKey('ghost.yaml')
        ->and($result['updated'])->toBe([])
        ->and(Template::query()->where('slug', 'ghost')->sole()->docker_template)->toBe($before);
});

it('marks a template edited when an admin saves it', function () {
    app(SyncTemplates::class)->handle($this->dir);
    $ghost = Template::query()->where('slug', 'ghost')->sole();
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();

    $this->actingAs($admin)->put(route('admin.templates.update', $ghost), [
        'name' => $ghost->name,
        'slug' => $ghost->slug,
        'icon' => $ghost->icon,
        'category' => $ghost->category->value,
        'description' => 'Edited by an admin.',
        'version' => $ghost->version,
        'web_port' => $ghost->web_port,
        'min_ram_mb' => $ghost->min_ram_mb,
        'ready_path' => $ghost->ready_path,
        'ready_timeout' => $ghost->ready_timeout,
        'is_active' => true,
        'environment_variables' => $ghost->environment_variables,
        'docker_template' => $ghost->docker_template,
    ])->assertSessionHasNoErrors();

    expect($ghost->fresh()->edited_at)->not->toBeNull();
});

it('records the file of a template held on its first sync, so its update can be applied', function () {
    $attributes = app(SyncTemplates::class)->attributesFromFile($this->path);
    $ghost = Template::query()->forceCreate([...$attributes, 'description' => 'Edited by an admin.', 'is_active' => true,
        'source_file' => null, 'source_hash' => null, 'edited_at' => now()]);

    $result = app(SyncTemplates::class)->handle($this->dir);

    $ghost->refresh();
    expect($result['held'])->toBe(['ghost'])
        ->and($ghost->source_file)->toBe('ghost.yaml')
        ->and($ghost->source_hash)->toBeNull();

    app(ApplyTemplateFile::class)->handle($ghost, $this->dir);
    expect($ghost->fresh()->description)->not->toBe('Edited by an admin.');
});

it('reports a file with an unknown category and goes on with the others', function () {
    File::put("{$this->dir}/aaa-bad.yaml", str_replace(['slug: ghost', 'category: cms'], ['slug: bad', 'category: nonsense'], File::get($this->path)));

    $result = app(SyncTemplates::class)->handle($this->dir);

    expect($result['errors'])->toHaveKey('aaa-bad.yaml')
        ->and($result['errors']['aaa-bad.yaml'])->toContain('nonsense')
        ->and($result['added'])->toBe(['ghost']);
});

it('never overwrites a template an admin created with a file of the same slug', function () {
    $admin = User::factory()->withPersonalTeam()->superAdmin()->create();
    $this->actingAs($admin)->post('/admin/templates', [
        'name' => 'My Ghost', 'slug' => 'ghost', 'icon' => null, 'category' => 'cms', 'description' => 'Ours.',
        'version' => '1.0.0', 'web_port' => 2368, 'min_ram_mb' => 512, 'ready_path' => '/', 'ready_timeout' => 180, 'is_active' => true,
        'environment_variables' => [],
        'docker_template' => "services:\n  web:\n    image: ghost:5.105.0\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:2368\"\n",
    ])->assertSessionHasNoErrors();

    $result = app(SyncTemplates::class)->handle($this->dir);

    expect($result['held'])->toBe(['ghost'])
        ->and(Template::query()->where('slug', 'ghost')->sole()->name)->toBe('My Ghost');
});
