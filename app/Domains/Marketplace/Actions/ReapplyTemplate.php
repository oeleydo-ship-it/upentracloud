<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Re-renders a marketplace app's compose from its template as it is now, and redeploys.
 * The app keeps its values and volumes: variables it already has are left as they are (even
 * ones the template no longer declares), and new ones are generated or take their default.
 * A new required value with no default has to be set in the app's environment first.
 * Authorization: ApplicationPolicy::deploy.
 */
final class ReapplyTemplate
{
    public function __construct(
        private readonly ComposeRenderer $renderer,
        private readonly AppDatabaseProvisioner $dbProvisioner,
        private readonly QueueDeployment $queue,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws ValidationException under `template` */
    public function handle(Application $app, ?User $by): Deployment
    {
        $install = $app->isTemplate() ? $app->templateInstall : null;

        if ($install === null) {
            throw ValidationException::withMessages(['template' => "{$app->name} wasn't installed from the marketplace."]);
        }

        $template = $install->template;

        DB::transaction(function () use ($app, $install, $template): void {
            $environment = $app->production();
            /** @var array<string, string> $values */
            $values = $environment->variables()->pluck('value', 'key')->all();
            $added = [];
            $missing = [];

            foreach ($template->environment_variables as $variable) {
                $key = $variable['key'];

                if (array_key_exists($key, $values)) {
                    continue;
                }

                $value = $variable['generate'] !== 'none' ? ComposeRenderer::random() : (string) ($variable['default'] ?? '');

                if ($value === '' && $variable['required']) {
                    $missing[] = $key;

                    continue;
                }

                $added[$key] = $value;
            }

            if ($missing !== []) {
                throw ValidationException::withMessages(['template' => 'Set '.implode(', ', $missing)." in the app's environment first, then re-apply."]);
            }

            foreach ($added as $key => $value) {
                $environment->variables()->create(['key' => $key, 'value' => $value]);
            }

            $this->dbProvisioner->syncTemplateDatabaseEnv($app, $template, [...$values, ...$added]);

            $install->forceFill([
                'compose' => $this->renderer->compose($template),
                'template_version' => $template->version,
            ])->save();

            $this->audit->record('app.template_reapplied', $app, [
                'template' => $template->slug,
                'version' => $template->version,
                'added_variables' => array_keys($added),
            ]);
        });

        return $this->queue->handle($app, 'manual', $by, message: "Re-applied {$template->name} {$template->version}");
    }
}
