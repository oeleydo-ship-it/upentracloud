<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Domains\Jobs\IssueCertificate;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Monitoring\Jobs\CheckDomainUptime;
use App\Domains\Monitoring\Services\AlertManager;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Disable Upentra Preview URL": switches an app's free platform address off or back on,
 * then reinstalls its nginx site. If nginx can't take the change, the flag goes back so
 * the panel never claims a state the server isn't in. Apps that haven't deployed yet
 * just keep the flag: their first deploy renders the site with it.
 */
final class SetPreviewUrl
{
    public function __construct(
        private readonly SiteRefresher $site,
        private readonly AuditLogger $audit,
        private readonly AlertManager $alerts,
    ) {}

    /** @throws ValidationException */
    public function handle(Application $app, bool $disabled): void
    {
        if ($disabled && ($reason = PreviewUrl::reason($app)) !== null) {
            throw ValidationException::withMessages(['preview_url' => $reason]);
        }

        $previous = (bool) $app->preview_url_disabled;
        $app->forceFill(['preview_url_disabled' => $disabled])->save();

        try {
            $this->site->refresh($app);
        } catch (Throwable $e) {
            report($e);
            $app->forceFill(['preview_url_disabled' => $previous])->save();

            throw ValidationException::withMessages(['preview_url' => "The server didn't accept the change, so nothing changed. Try again in a minute."]);
        }

        $this->audit->record($disabled ? 'app.preview_url_disabled' : 'app.preview_url_enabled', $app);

        $free = Domain::withoutTeamScope()->where('application_id', $app->id)->where('kind', 'platform')->whereNotNull('verified_at')->get();

        foreach ($free as $domain) {
            if ($disabled) {
                // Its uptime is no longer checked, so a "down" alert would never resolve on its own.
                $domain->forceFill(['uptime_status' => null, 'uptime_failures' => 0])->save();
                try {
                    $this->alerts->resolve(CheckDomainUptime::fingerprint($domain), notify: false);
                } catch (Throwable $e) {
                    report($e);
                }
            } elseif (in_array($domain->certificate_status, ['none', 'failed'], true)
                && $app->deployments()->where('status', DeploymentStatus::Completed)->exists()) {
                // Renewal stays open while it's off, but a free address that never had a
                // certificate (or lost it) gets one now that it serves the app again.
                $domain->forceFill(['certificate_status' => 'pending', 'failure_reason' => null])->save();
                IssueCertificate::dispatch($domain->id);
            }
        }
    }
}
