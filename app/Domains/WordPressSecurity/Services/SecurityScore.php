<?php

declare(strict_types=1);

namespace App\Domains\WordPressSecurity\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Models\Domain;
use App\Domains\WordPressSecurity\Enums\FindingStatus;
use App\Domains\WordPressSecurity\Enums\Severity;
use App\Domains\WordPressSecurity\Models\WpSecurityFinding;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use Illuminate\Support\Facades\Date;

/**
 * The 0–100 security score. It starts at 100 and loses points only for checks that actually
 * ran; checks that haven't run yet are listed with ran=false so the page can say what the
 * score is based on. Callers store it only after a vulnerability scan completed.
 *
 * @phpstan-type Check array{key: string, label: string, ran: bool, deduction: int, detail: string}
 */
final class SecurityScore
{
    public const LOGIN_PLUGINS = ['wordfence', 'better-wp-security', 'limit-login-attempts-reloaded'];

    private const SEVERITY_POINTS = ['critical' => 25, 'high' => 15, 'medium' => 6, 'low' => 2, 'info' => 0];

    private const VULNERABILITY_CAP = 70;

    /** @return array{score: int, rating: string, checks: list<Check>} */
    public function compute(Application $app): array
    {
        $state = WpSecurityState::for($app);
        $checks = [
            $this->vulnerabilities($app),
            $this->core($state),
            $this->pluginUpdates($state),
            $this->ssl($app),
            $this->loginProtection($state),
            ...array_map(fn (array $c) => [...$c, 'ran' => false, 'deduction' => 0, 'detail' => 'Not checked yet.'], [
                ['key' => 'malware', 'label' => 'Malware scan'],
                ['key' => 'integrity', 'label' => 'File integrity'],
                ['key' => 'hardening', 'label' => 'Configuration hardening'],
                ['key' => 'permissions', 'label' => 'File permissions'],
            ]),
        ];

        $score = max(0, min(100, 100 - array_sum(array_column($checks, 'deduction'))));

        return ['score' => $score, 'rating' => self::rating($score), 'checks' => $checks];
    }

    public static function rating(int $score): string
    {
        return match (true) {
            $score >= 90 => 'Excellent',
            $score >= 75 => 'Good',
            $score >= 50 => 'Needs Attention',
            $score >= 25 => 'High Risk',
            default => 'Critical',
        };
    }

    /** @return Check */
    private function vulnerabilities(Application $app): array
    {
        $open = WpSecurityFinding::withoutTeamScope()->where('application_id', $app->id)
            ->where('status', FindingStatus::Open)->pluck('severity');

        $points = min(self::VULNERABILITY_CAP, $open->sum(fn (Severity $s) => self::SEVERITY_POINTS[$s->value]));
        $count = $open->count();

        return $this->check('vulnerabilities', 'Known vulnerabilities', $points,
            $count === 0 ? 'No open vulnerabilities.' : "{$count} open ".($count === 1 ? 'vulnerability' : 'vulnerabilities').'.');
    }

    /** @return Check */
    private function core(WpSecurityState $state): array
    {
        if (($state->core_update['checked'] ?? true) === false) {
            return ['key' => 'core', 'label' => 'WordPress core', 'ran' => false, 'deduction' => 0,
                'detail' => "WordPress couldn't reach WordPress.org to check for updates."];
        }

        $update = $state->core_update['version'] ?? null;

        return $this->check('core', 'WordPress core', $update !== null ? 5 : 0,
            $update !== null ? "WordPress {$update} is available (installed: {$state->wp_version})." : "WordPress {$state->wp_version} is up to date.");
    }

    /** @return Check */
    private function pluginUpdates(WpSecurityState $state): array
    {
        $outdated = collect($state->plugins ?? [])->filter(fn (array $p) => ($p['update_version'] ?? null) !== null)->count();

        return $this->check('plugin_updates', 'Plugin updates', min(10, $outdated * 2),
            $outdated === 0 ? 'All plugins are up to date.' : "{$outdated} ".($outdated === 1 ? 'plugin has' : 'plugins have').' an update.');
    }

    /** @return Check */
    private function ssl(Application $app): array
    {
        $now = Date::now();
        $valid = Domain::withoutTeamScope()->where('application_id', $app->id)
            ->whereNotNull('verified_at')->where('certificate_status', 'issued')
            ->where(fn ($q) => $q->whereNull('certificate_expires_at')->orWhere('certificate_expires_at', '>', $now))
            ->get();

        if ($valid->isEmpty()) {
            return $this->check('ssl', 'SSL certificate', 15, 'No verified domain has a valid certificate.');
        }

        $expiring = $valid->contains(fn (Domain $d) => $d->certificate_expires_at !== null && $d->certificate_expires_at->lte($now->copy()->addDays(14)));

        return $this->check('ssl', 'SSL certificate', $expiring ? 5 : 0, $expiring ? 'A certificate expires within 14 days.' : 'HTTPS certificates are valid.');
    }

    /** @return Check */
    private function loginProtection(WpSecurityState $state): array
    {
        $active = collect($state->plugins ?? [])->first(fn (array $p) => in_array($p['slug'], self::LOGIN_PLUGINS, true) && $p['status'] === 'active');

        return $this->check('login_protection', 'Login protection', $active === null ? 5 : 0,
            $active === null ? 'No plugin limits login attempts.' : "{$active['name']} protects the login.");
    }

    /** @return Check */
    private function check(string $key, string $label, int $deduction, string $detail): array
    {
        return ['key' => $key, 'label' => $label, 'ran' => true, 'deduction' => $deduction, 'detail' => $detail];
    }
}
