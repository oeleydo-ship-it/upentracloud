<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Actions;

use App\Domains\Applications\Actions\CreateApplication;
use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Services\AppDatabaseProvisioner;
use App\Domains\Deployments\Actions\QueueDeployment;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Marketplace\Services\AdminLogin;
use App\Domains\Marketplace\Services\ComposeRenderer;
use App\Domains\Marketplace\Services\ServerMemory;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One-click install: a docker app created from a template, with its values (generated
 * secrets and what the customer entered) stored as encrypted environment variables,
 * and the app's admin sign-in (filled from those values) stored encrypted on the install,
 * then deployed. Authorization: ApplicationPolicy::create.
 */
final class InstallTemplate
{
    public function __construct(
        private readonly CreateApplication $createApplication,
        private readonly ComposeRenderer $renderer,
        private readonly ServerMemory $memory,
        private readonly QueueDeployment $queue,
        private readonly AuditLogger $audit,
        private readonly AppDatabaseProvisioner $dbProvisioner,
        private readonly AdminLogin $adminLogin,
    ) {}

    /**
     * @param  array{server: string, name: string, values?: array<string, mixed>}  $input
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $by, Template $template, array $input, ?Application $stagingFor = null): Application
    {
        $values = $this->renderer->values($template, $input['values'] ?? []);

        $server = Server::withoutTeamScope()->where('team_id', $team->id)->where('ulid', $input['server'])
            ->where('status', ServerStatus::Ready)->first()
            ?? throw ValidationException::withMessages(['server' => 'Choose one of your ready servers.']);

        if (! $this->memory->enough($server, $template->min_ram_mb)) {
            throw ValidationException::withMessages(['server' => sprintf(
                '%s needs at least %s GB of memory; %s has %s GB.',
                $template->name,
                ServerMemory::gigabytes($template->min_ram_mb),
                $server->name,
                ServerMemory::gigabytes((int) $this->memory->megabytes($server)),
            )]);
        }

        $app = DB::transaction(function () use ($team, $by, $template, $input, $values, $stagingFor): Application {
            $app = $this->createApplication->handle($team, $by, [
                'name' => $input['name'],
                'server' => $input['server'],
                'type' => 'docker',
                'source' => 'template',
                'repository_url' => null,
                'branch' => 'main',
                'health_check_path' => $template->ready_path,
            ]);

            if ($stagingFor !== null) {
                $app->forceFill(['staging_for_id' => $stagingFor->id])->save();
            }

            foreach ($values as $key => $value) {
                $app->production()->variables()->create(['key' => $key, 'value' => $value]);
            }

            $this->dbProvisioner->syncTemplateDatabaseEnv($app, $template, $values);

            TemplateInstall::query()->forceCreate([
                'team_id' => $team->id,
                'application_id' => $app->id,
                'template_id' => $template->id,
                'template_version' => $template->version,
                'compose' => $this->renderer->compose($template),
                'admin_login' => $this->adminLogin->render($template->admin_login, [...$values, ...$this->renderer->reserved($app)]),
            ]);

            $this->audit->record('template.installed', $app, ['template' => $template->slug, 'variables' => array_keys($values)], $team);

            return $app;
        });

        DB::afterCommit(fn () => $this->queue->handle($app, 'manual', $by, message: "{$template->name} {$template->version}"));

        return $app;
    }
}
