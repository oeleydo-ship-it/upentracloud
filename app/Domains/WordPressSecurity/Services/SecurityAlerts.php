<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Monitoring\Enums\AlertSeverity;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Services\AlertManager;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;

/**
 * WordPress Security's alerts, through the existing AlertManager (dedupe, acknowledge,
 * resolve, notifications). Critical and High findings raise a critical alert and Medium a
 * warning; Low and Info stay in the Security tab. Two failed scans in a row raise a warning.
 */
final class SecurityAlerts
{
    public function __construct(private readonly AlertManager $alerts) {}

    /** Opens an alert per open Medium-or-worse finding and closes the rest. */
    public function sync(Application $app): void
    {
        $findings = WpSecurityFinding::withoutTeamScope()->with('vulnerability')->where('application_id', $app->id)->get();

        foreach ($findings as $finding) {
            $level = $finding->status === FindingStatus::Open ? self::level($finding->severity) : null;

            if ($level === null) {
                $this->alerts->resolve($finding->alertFingerprint());

                continue;
            }

            $component = $finding->component_type === 'core' ? 'WordPress core' : ($finding->component_name ?? $finding->component_slug);
            $this->alerts->trigger($app->server, $finding->alertFingerprint(), [
                'type' => Alert::TYPE_WORDPRESS_SECURITY,
                'severity' => $level,
                'title' => "{$app->name}: {$component} {$finding->installed_version} has a {$finding->severity->label()} vulnerability",
                'message' => $finding->vulnerability?->title,
            ]);
        }
    }

    public function scanFailed(Application $app, string $reason): void
    {
        $lastTwo = WpSecurityScan::withoutTeamScope()->where('application_id', $app->id)
            ->whereIn('status', [ScanStatus::Completed->value, ScanStatus::Failed->value])
            ->latest('id')->limit(2)->pluck('status');

        if ($lastTwo->count() === 2 && $lastTwo->every(fn (ScanStatus $s) => $s === ScanStatus::Failed)) {
            $this->alerts->trigger($app->server, self::failedFingerprint($app), [
                'type' => Alert::TYPE_WORDPRESS_SECURITY,
                'severity' => AlertSeverity::Warning,
                'title' => "{$app->name}: security scans are failing",
                'message' => $reason,
            ]);
        }
    }

    public function scanSucceeded(Application $app): void
    {
        $this->alerts->resolve(self::failedFingerprint($app));
    }

    private static function level(Severity $severity): ?AlertSeverity
    {
        return match ($severity) {
            Severity::Critical, Severity::High => AlertSeverity::Critical,
            Severity::Medium => AlertSeverity::Warning,
            Severity::Low, Severity::Info => null,
        };
    }

    private static function failedFingerprint(Application $app): string
    {
        return "wp-scan-failed:{$app->id}";
    }
}
