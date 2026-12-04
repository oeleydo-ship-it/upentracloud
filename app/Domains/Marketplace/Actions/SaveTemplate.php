<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ComposeValidator;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a marketplace template (super admins). The compose file must pass
 * ComposeValidator; once anyone has installed a template its slug is fixed, because
 * installs and links refer to it. Existing installs keep their own compose snapshot.
 */
final class SaveTemplate
{
    public function __construct(private readonly ComposeValidator $validator, private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, slug: string, icon: string|null, category: string, description: string, version: string, web_port: int, min_ram_mb: int, ready_path: string, ready_timeout: int, is_active: bool, environment_variables: list<array{key: string, label: string, default: string|null, required: bool, generate: string}>, docker_template: string}  $data
     *
     * @throws ValidationException
     */
    public function handle(?Template $template, array $data): Template
    {
        $errors = $this->validator->errors($data['docker_template'], $data['environment_variables'], $data['web_port']);

        if ($errors !== []) {
            // Inertia shares one message per field; the form shows every problem from the list.
            throw ValidationException::withMessages(['docker_template' => $errors, 'docker_template_list' => implode("\n", $errors)]);
        }

        if ($template !== null && $template->slug !== $data['slug'] && $template->installs()->exists()) {
            throw ValidationException::withMessages(['slug' => "The slug can't change once the app has been installed."]);
        }

        $template ??= new Template;
        $creating = ! $template->exists;
        $template->fill($data);

        if (! $creating) {
            // Sync now holds this template's file changes for an admin to apply.
            $template->forceFill(['edited_at' => now()]);
        }

        $template->save();

        $this->audit->record($creating ? 'template.created' : 'template.updated', $template, [
            'slug' => $template->slug,
            'version' => $template->version,
        ]);

        return $template;
    }

    public function toggle(Template $template): void
    {
        $template->forceFill(['is_active' => ! $template->is_active])->save();
        $this->audit->record($template->is_active ? 'template.restored' : 'template.retired', $template, ['slug' => $template->slug]);
    }
}
