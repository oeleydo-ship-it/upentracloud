<?php

declare(strict_types=1);

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Marketplace\Actions\SyncTemplates;
use App\Domains\Marketplace\Models\Template;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/** Ghost from its real file, then edited by an admin after its file changed. */
function heldGhost(): Template
{
    $attributes = app(SyncTemplates::class)->attributesFromFile(database_path('templates/ghost.yaml'));

    return Template::query()->forceCreate([
        ...$attributes,
        'description' => 'Edited by an admin.',
        'version' => '1.0.0',
        'is_active' => false,
        'source_hash' => str_repeat('0', 64),
        'edited_at' => now()->subDay(),
        'update_available' => true,
    ]);
}

beforeEach(fn () => $this->admin = User::factory()->withPersonalTeam()->superAdmin()->create());

it('applies the file over an admin\'s edits', function () {
    $ghost = heldGhost();

    $this->actingAs($this->admin)->post(route('admin.templates.apply-file', $ghost))
        ->assertRedirect()
        ->assertInertiaFlash('toast.message', 'Updated Ghost from its template file.');

    $ghost->refresh();
    expect($ghost->description)->not->toBe('Edited by an admin.')
        ->and($ghost->version)->not->toBe('1.0.0')
        ->and($ghost->edited_at)->toBeNull()
        ->and($ghost->update_available)->toBeFalse()
        ->and($ghost->is_active)->toBeFalse()
        ->and($ghost->source_hash)->toBe(hash_file('sha256', database_path('templates/ghost.yaml')))
        ->and(AuditLog::query()->where('action', 'template.file_applied')->exists())->toBeTrue();
});

it('refuses when the file is gone', function () {
    $ghost = heldGhost();
    $ghost->forceFill(['source_file' => 'gone.yaml'])->save();

    $this->actingAs($this->admin)->post(route('admin.templates.apply-file', $ghost))
        ->assertSessionHasErrors(['file' => "ghost's template file isn't in this release any more."]);

    expect($ghost->fresh()->update_available)->toBeTrue();
});

it('is for super admins only', function () {
    $owner = User::factory()->withPersonalTeam()->create();

    $this->actingAs($owner)->post(route('admin.templates.apply-file', heldGhost()))->assertForbidden();
});

it('lists update available on the index', function () {
    heldGhost();

    $this->actingAs($this->admin)->get('/admin/templates')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('templates.0.updateAvailable', true));
});
