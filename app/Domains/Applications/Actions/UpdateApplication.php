<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Services\PortAllocator;
use App\Domains\Audit\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Changes how an app deploys. A new type takes effect on the next deploy; switching to
 * a proxied type gets the app its blue/green ports. Authorization: ApplicationPolicy::update.
 */
final class UpdateApplication
{
    public function __construct(private readonly PortAllocator $ports, private readonly AuditLogger $audit) {}

    /**
     * @param  array{branch: string, auto_deploy: bool, health_check_path: string, type: string}  $input
     */
    public function handle(Application $app, array $input): void
    {
        $type = AppType::from($input['type']);

        DB::transaction(function () use ($app, $input, $type): void {
            if ($type->needsPorts() && $app->port_blue === null) {
                [$blue, $green] = $this->ports->allocate($app->server);
                $app->forceFill(['port_blue' => $blue, 'port_green' => $green]);
            }

            $app->forceFill([
                'branch' => $input['branch'],
                'auto_deploy' => $input['auto_deploy'],
                'health_check_path' => $input['health_check_path'],
                'type' => $type,
                // An explicit type replaces what detection found; Auto detects again on deploy.
                'detected_type' => $type === AppType::Auto ? $app->detected_type : $type,
            ])->save();
        });

        $this->audit->record('app.updated', $app, $app->getChanges());
    }
}
