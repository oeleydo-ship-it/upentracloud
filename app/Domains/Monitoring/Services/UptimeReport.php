<?php

declare(strict_types=1);

namespace App\Domains\Monitoring\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Monitoring\Jobs\CheckDomainUptime;
use App\Domains\Monitoring\Models\Alert;
use App\Domains\Monitoring\Models\UptimeCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Website uptime of an app for the app page (full) and the apps list (summary). */
final class UptimeReport
{
    private const DAYS = 30;

    /**
     * @return array{status: string, uptime30d: float|null, responseMs: int|null}
     */
    public function summary(Application $app): array
    {
        $domains = $this->domains($app);
        $latest = $this->checks($app)->where('up', true)->latest('checked_at')->latest('id')->first(['response_ms']);

        return [
            'status' => $this->status($domains),
            'uptime30d' => $this->percent($this->checks($app)),
            'responseMs' => $latest?->response_ms,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function full(Application $app): array
    {
        $domains = $this->domains($app);
        $since = now()->subHours(24)->startOfHour();
        $recent = $this->checks($app)->where('checked_at', '>=', $since)->get(['checked_at', 'up']);
        $hours = [];

        for ($i = 23; $i >= 0; $i--) {
            $start = now()->subHours($i)->startOfHour();
            $bucket = $recent->filter(fn (UptimeCheck $c) => $c->checked_at->copy()->startOfHour()->equalTo($start));
            $hours[] = [
                'hour' => $start->toIso8601String(),
                'checks' => $bucket->count(),
                'upPercent' => $bucket->isEmpty() ? null : round($bucket->where('up', true)->count() * 100 / $bucket->count(), 2),
            ];
        }

        $fingerprints = $domains->map(fn (Domain $d) => CheckDomainUptime::fingerprint($d))->all();
        $hostnames = $domains->mapWithKeys(fn (Domain $d) => [CheckDomainUptime::fingerprint($d) => $d->hostname]);

        return [
            ...$this->summary($app),
            'domains' => $domains->map(function (Domain $d): array {
                $last = UptimeCheck::query()->where('domain_id', $d->id)->latest('checked_at')->latest('id')->first();

                return [
                    'hostname' => $d->hostname,
                    'kind' => $d->kind,
                    'status' => $d->uptime_status ?? 'pending',
                    'checkedAt' => $d->uptime_checked_at?->toIso8601String(),
                    'statusCode' => $last?->status_code,
                    'responseMs' => $last?->response_ms,
                    'error' => $last?->error,
                    'uptime30d' => $this->percent(UptimeCheck::query()->where('domain_id', $d->id)->where('checked_at', '>=', now()->subDays(self::DAYS))),
                ];
            })->values()->all(),
            'hours' => $hours,
            'incidents' => $fingerprints === [] ? [] : Alert::withoutTeamScope()
                ->whereIn('fingerprint', $fingerprints)
                ->latest('opened_at')->limit(5)->get()
                ->map(fn (Alert $a) => [
                    'hostname' => $hostnames[$a->fingerprint] ?? null,
                    'openedAt' => $a->opened_at->toIso8601String(),
                    'resolvedAt' => $a->resolved_at?->toIso8601String(),
                    'message' => $a->message,
                ])->values()->all(),
        ];
    }

    /** @return Collection<int, Domain> */
    private function domains(Application $app): Collection
    {
        return PreviewUrl::served(Domain::withoutGlobalScopes(), $app)->where('application_id', $app->id)->whereNotNull('verified_at')
            ->orderByRaw("kind = 'platform' desc")->orderBy('id')->get();
    }

    /** @param  Collection<int, Domain>  $domains */
    private function status(Collection $domains): string
    {
        return match (true) {
            $domains->contains(fn (Domain $d) => $d->uptime_status === 'down') => 'down',
            $domains->contains(fn (Domain $d) => $d->uptime_status === 'up') => 'up',
            default => 'pending',
        };
    }

    /** @return Builder<UptimeCheck> */
    private function checks(Application $app): Builder
    {
        return UptimeCheck::query()->where('application_id', $app->id)->where('checked_at', '>=', now()->subDays(self::DAYS));
    }

    /** @param  Builder<UptimeCheck>  $checks */
    private function percent(Builder $checks): ?float
    {
        $total = (clone $checks)->count();

        return $total === 0 ? null : round((clone $checks)->where('up', true)->count() * 100 / $total, 2);
    }
}
