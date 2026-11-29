<?php

declare(strict_types=1);

namespace App\Http\Controllers\Teams;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Teams\Models\IpRestriction;
use App\Domains\Teams\Models\Team;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class IpRestrictionController extends Controller
{
    public function index(Request $request, Team $team, PlanLimitGuard $limits): Response
    {
        Gate::authorize('manageMembers', $team);

        $rules = IpRestriction::withoutTeamScope()
            ->where('team_id', $team->id)
            ->latest('id')
            ->get()
            ->map(fn (IpRestriction $rule): array => [
                'ulid' => $rule->ulid,
                'ipOrCidr' => $rule->ip_or_cidr,
                'label' => $rule->label,
                'createdAt' => $rule->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        $available = $limits->features($team)['ipAllowlist'];

        return Inertia::render('teams/ip-restrictions', [
            'team' => ['ulid' => $team->ulid, 'name' => $team->name],
            'rules' => $rules,
            'currentIp' => $request->ip(),
            // Without the feature, existing rules stay enforced and deletable; none can be added.
            'available' => $available,
            'upgradeMessage' => $available ? null : PlanLimitGuard::featureMessage('ip_allowlist'),
        ]);
    }

    public function store(Request $request, Team $team, AuditLogger $audit, PlanLimitGuard $limits): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);
        $limits->ensureFeature($team, 'ip_allowlist');

        $data = $request->validate([
            'ip_or_cidr' => ['required', 'string', 'max:64'],
            'label' => ['nullable', 'string', 'max:100'],
        ]);

        $ipOrCidr = trim($data['ip_or_cidr']);
        if (! self::isValidIpOrCidr($ipOrCidr)) {
            throw ValidationException::withMessages([
                'ip_or_cidr' => 'Enter a valid IPv4/IPv6 address or CIDR range (e.g. 203.0.113.10 or 10.0.0.0/24).',
            ]);
        }

        $rule = IpRestriction::withoutTeamScope()->create([
            'team_id' => $team->id,
            'ip_or_cidr' => $ipOrCidr,
            'label' => $data['label'] ?? null,
        ]);

        $audit->record('team.ip_restriction_added', $rule, ['ip_or_cidr' => $ipOrCidr], $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Added {$ipOrCidr} to the allowlist."]);

        return back();
    }

    public function destroy(Team $team, IpRestriction $ipRestriction, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manageMembers', $team);
        abort_unless($ipRestriction->team_id === $team->id, 404);

        $ip = $ipRestriction->ip_or_cidr;
        $ipRestriction->delete();

        $audit->record('team.ip_restriction_removed', null, ['ip_or_cidr' => $ip], $team);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$ip} from the allowlist."]);

        return back();
    }

    private static function isValidIpOrCidr(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        if (! str_contains($value, '/')) {
            return false;
        }

        [$ip, $prefix] = explode('/', $value, 2);
        if (! ctype_digit($prefix)) {
            return false;
        }

        $bits = (int) $prefix;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $bits >= 0 && $bits <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $bits >= 0 && $bits <= 128;
        }

        return false;
    }
}
