<?php

declare(strict_types=1);

use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

function templateYamlCount(): int
{
    return count(glob(database_path('templates/*.yaml')) ?: []);
}

it('fills an empty marketplace when a deploy runs migrate, even with nothing to migrate', function () {
    config(['marketplace.sync_on_migrate' => true]);
    expect(Template::query()->count())->toBe(0);

    Artisan::call('migrate', ['--force' => true]);

    expect(Template::query()->count())->toBe(templateYamlCount())
        ->and(Template::query()->where('is_active', true)->count())->toBe(templateYamlCount());
});

it('leaves the marketplace alone on migrate when the sync is turned off', function () {
    config(['marketplace.sync_on_migrate' => false]);

    Artisan::call('migrate', ['--force' => true]);

    expect(Template::query()->count())->toBe(0);
});

it('adds the templates with the artisan command and is safe to run again', function () {
    $this->artisan('upentra:sync-templates')->assertSuccessful();
    $this->artisan('upentra:sync-templates')
        ->expectsOutputToContain('0 added, 0 updated, 0 held for review, '.templateYamlCount().' unchanged, 0 skipped')
        ->assertSuccessful();

    expect(Template::query()->count())->toBe(templateYamlCount());
});

it('only adds templates that are missing and keeps admin edits', function () {
    app(SyncTemplates::class)->handle();
    Template::query()->where('slug', 'ghost')->update(['description' => 'Edited by an admin.', 'is_active' => false]);
    Template::query()->where('slug', 'wordpress')->delete();

    $result = app(SyncTemplates::class)->handle();

    $ghost = Template::query()->where('slug', 'ghost')->sole();
    expect($result['added'])->toBe(['wordpress'])
        ->and($ghost->description)->toBe('Edited by an admin.')
        ->and($ghost->is_active)->toBeFalse();
});

it('skips a broken template file without blocking the others', function () {
    $dir = storage_path('framework/testing/templates-'.uniqid());
    File::ensureDirectoryExists($dir);
    File::copy(database_path('templates/ghost.yaml'), "{$dir}/ghost.yaml");
    File::put("{$dir}/broken.yaml", "slug: broken\nname: [unclosed\n");
    File::put("{$dir}/incomplete.yaml", "slug: incomplete\nname: Incomplete\n");

    try {
        $result = app(SyncTemplates::class)->handle($dir);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result['added'])->toBe(['ghost'])
        ->and(array_keys($result['errors']))->toEqualCanonicalizing(['broken.yaml', 'incomplete.yaml'])
        ->and(Template::query()->pluck('slug')->all())->toBe(['ghost']);
});
