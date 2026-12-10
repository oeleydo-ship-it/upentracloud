<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Presenters;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use App\Domains\WordPressSecurity\Enums\ActionStatus;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Models\WpSecurityAction;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Models\WpVulnerabilitySoftware;
use App\Domains\WordPressSecurity\Plugins\PluginDirectory;
use App\Domains\WordPressSecurity\Plugins\SecurityPluginCatalog;
use App\Domains\WordPressSecurity\Services\SecurityScore;
use Illuminate\Support\Facades\Date;

/** The Security tab's JSON. Only stored, checked data: no secrets, nothing estimated. */
final class SecurityPresenter
{
    public const ATTRIBUTION = [
        'text' => 'Vulnerability data © Defiant Inc. (Wordfence Intelligence), used under its community licence.',
        'url' => 'https://www.wordfence.com/wti-community-edition-terms-and-conditions/',
    ];

    public function __construct(
        private readonly SecurityPluginCatalog $catalog,
        private readonly PluginDirectory $directory,
    ) {}

    /**
     * @param  array{state: string, message: string, checks: list<array{key: string, label: string, ok: bool}>}  $readiness
     * @return array<string, mixed>
     */
    public function overview(Application $app, array $readiness, bool $canManage): array
    {
        $state = WpSecurityState::for($app);
        $open = WpSecurityFinding::withoutTeamScope()->where('application_id', $app->id)->where('status', FindingStatus::Open)->pluck('severity');
        $plugins = collect($state->plugins ?? []);
        $catalogSlugs = array_column($this->catalog->all(), 'slug');
        $installed = $plugins->whereIn('slug', $catalogSlugs);
        $firewall = $plugins->first(fn (array $p) => in_array($p['slug'], ['wordfence', 'better-wp-security'], true) && $p['status'] === 'active');
        $lastScan = WpSecurityScan::withoutTeamScope()->where('application_id', $app->id)
            ->whereIn('status', [ScanStatus::Completed->value, ScanStatus::Failed->value])->latest('id')->first();
        $checks = $state->score_breakdown['checks'] ?? [];

        return [
            'readiness' => $readiness,
            'canManage' => $canManage,
            'score' => [
                'value' => $state->score,
                'rating' => $state->score !== null ? SecurityScore::rating($state->score) : null,
                'basedOn' => collect($checks)->where('ran', true)->count(),
                'of' => count($checks),
                'checks' => $checks,
                'scannedAt' => $state->scanned_at?->toIso8601String(),
            ],
            'cards' => [
                'activeThreats' => $open->filter(fn (Severity $s) => $s->rank() >= Severity::High->rank())->count(),
                'malwareScanned' => false,
                'vulnerabilities' => [
                    'open' => $open->count(),
                    'bySeverity' => $open->countBy(fn (Severity $s) => $s->value)->all(),
                ],
                'plugins' => ['installed' => $installed->count(), 'active' => $installed->where('status', 'active')->count(), 'of' => count($catalogSlugs)],
                'lastScan' => $lastScan !== null ? $this->scan($lastScan) : null,
                'firewall' => ['active' => $firewall !== null, 'plugin' => $firewall['name'] ?? null],
                'ssl' => $this->ssl($app),
                'core' => [
                    'version' => $state->wp_version,
                    'update' => $state->core_update['version'] ?? null,
                    'checked' => $state->core_update['checked'] ?? true,
                ],
            ],
            'inventoryAt' => $state->inventory_at?->toIso8601String(),
            'runningScan' => ($running = $this->activeScan($app)) !== null ? $this->scan($running) : null,
            'runningAction' => ($action = $this->activeAction($app)) !== null ? $this->action($action) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function scan(WpSecurityScan $scan): array
    {
        return [
            'id' => $scan->ulid,
            'type' => $scan->type,
            'trigger' => $scan->trigger,
            'status' => $scan->status->value,
            'progress' => $scan->progress,
            'stage' => $scan->stage,
            'summary' => $scan->summary,
            'error' => $scan->error,
            'createdAt' => $scan->created_at->toIso8601String(),
            'startedAt' => $scan->started_at?->toIso8601String(),
            'finishedAt' => $scan->finished_at?->toIso8601String(),
            'durationSeconds' => $scan->durationSeconds(),
        ];
    }

    /** @return array<string, mixed> */
    public function action(WpSecurityAction $action): array
    {
        return [
            'id' => $action->ulid,
            'kind' => $action->kind,
            'target' => $action->target,
            'status' => $action->status->value,
            'message' => $action->message,
            'createdAt' => $action->created_at->toIso8601String(),
            'finishedAt' => $action->finished_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function finding(WpSecurityFinding $finding): array
    {
        $advisory = $finding->vulnerability;
        $software = WpVulnerabilitySoftware::query()->where('vulnerability_uuid', $finding->vulnerability_uuid)
            ->where('type', $finding->component_type)->where('slug', $finding->component_slug)->first();

        return [
            'id' => $finding->ulid,
            'title' => $advisory->title ?? 'Advisory no longer in the feed',
            'component' => $finding->component_type === 'core' ? 'WordPress core' : ($finding->component_name ?? $finding->component_slug),
            'componentType' => $finding->component_type,
            'componentSlug' => $finding->component_slug,
            'installedVersion' => $finding->installed_version,
            'affected' => array_keys($software->affected_versions ?? []),
            'severity' => $finding->severity->value,
            'cve' => $advisory?->cve,
            'cveLink' => $advisory?->cve_link,
            'cvssScore' => $advisory?->cvss_score !== null ? (float) $advisory->cvss_score : null,
            'description' => $advisory?->description,
            'remediation' => $software?->remediation,
            'fixedVersion' => $finding->fixed_version,
            'references' => $advisory->references ?? [],
            'advisoryUrl' => $advisory?->advisoryUrl(),
            'copyright' => array_values($advisory->copyright ?? []),
            'status' => $finding->status->value,
            'ignoreReason' => $finding->ignore_reason,
            'detectedAt' => $finding->first_detected_at->toIso8601String(),
            'lastSeenAt' => $finding->last_seen_at->toIso8601String(),
            'resolvedAt' => $finding->resolved_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function plugins(Application $app): array
    {
        $installed = collect(WpSecurityState::for($app)->plugins ?? [])->keyBy('slug');
        $active = $installed->where('status', 'active')->keys()->all();
        $base = $this->siteUrl($app);
        $latest = $this->directory->latestVersions(array_column($this->catalog->all(), 'slug'));

        return array_map(function (array $plugin) use ($installed, $active, $base, $latest): array {
            $row = $installed->get($plugin['slug']);

            return [
                ...$plugin,
                'status' => $row === null ? 'not_installed' : ($row['status'] === 'active' ? 'active' : 'inactive'),
                'installedVersion' => $row['version'] ?? null,
                'updateVersion' => $row['update_version'] ?? null,
                'availableVersion' => $row['update_version'] ?? $latest[$plugin['slug']] ?? ($row['version'] ?? null),
                'settingsUrl' => $base !== null && $row !== null ? $base.$plugin['settings_path'] : null,
                'conflicts' => $this->catalog->conflicts($plugin['slug'], $active),
            ];
        }, $this->catalog->all());
    }

    public function activeScan(Application $app): ?WpSecurityScan
    {
        return WpSecurityScan::withoutTeamScope()->where('application_id', $app->id)->whereIn('status', ScanStatus::activeValues())->latest('id')->first();
    }

    public function activeAction(Application $app): ?WpSecurityAction
    {
        return WpSecurityAction::withoutTeamScope()->where('application_id', $app->id)
            ->whereIn('status', [ActionStatus::Queued->value, ActionStatus::Running->value])->latest('id')->first();
    }

    /** @return array{status: string, expiresAt: string|null} */
    private function ssl(Application $app): array
    {
        $now = Date::now();
        $domain = Domain::withoutTeamScope()->where('application_id', $app->id)->whereNotNull('verified_at')
            ->where('certificate_status', 'issued')
            ->where(fn ($q) => $q->whereNull('certificate_expires_at')->orWhere('certificate_expires_at', '>', $now))
            ->orderBy('certificate_expires_at')->first();

        if ($domain === null) {
            return ['status' => 'missing', 'expiresAt' => null];
        }

        $expiring = $domain->certificate_expires_at !== null && $domain->certificate_expires_at->lte($now->copy()->addDays(14));

        return ['status' => $expiring ? 'expiring' : 'valid', 'expiresAt' => $domain->certificate_expires_at?->toIso8601String()];
    }

    private function siteUrl(Application $app): ?string
    {
        $domain = Domain::withoutTeamScope()->where('application_id', $app->id)->orderByDesc('is_primary')->orderBy('id')->first();

        return $domain !== null ? 'https://'.$domain->hostname : null;
    }
}
