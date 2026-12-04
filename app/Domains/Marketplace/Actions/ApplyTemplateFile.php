<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Marketplace\Models\Template;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Replaces an admin-edited template with its file in database/templates, for an update the
 * sync held back (`update_available`). Retired templates stay retired. Existing installs
 * keep their compose until their owners re-apply the template.
 */
final class ApplyTemplateFile
{
    public function __construct(private readonly SyncTemplates $sync, private readonly AuditLogger $audit) {}

    /** @throws ValidationException under `file` */
    public function handle(Template $template, ?string $directory = null): void
    {
        $path = $template->source_file === null ? null : ($directory ?? database_path('templates')).'/'.$template->source_file;

        if ($path === null || ! is_file($path)) {
            throw ValidationException::withMessages(['file' => "{$template->slug}'s template file isn't in this release any more."]);
        }

        try {
            $attributes = $this->sync->attributesFromFile($path);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if ($attributes['slug'] !== $template->slug) {
            throw ValidationException::withMessages(['file' => "{$template->source_file} now describes {$attributes['slug']}, not {$template->slug}."]);
        }

        $template->forceFill([...$attributes, 'edited_at' => null, 'update_available' => false])->save();

        $this->audit->record('template.file_applied', $template, ['slug' => $template->slug, 'version' => $template->version]);
    }
}
