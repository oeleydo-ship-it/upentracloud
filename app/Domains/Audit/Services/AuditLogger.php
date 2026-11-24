<?php

declare(strict_types=1);

namespace App\Domains\Audit\Services;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class AuditLogger
{
    private const REDACTED = '[redacted]';

    private const SECRET_KEY_PATTERN = '/password|secret|token|key/i';

    public function __construct(private readonly CurrentTeam $currentTeam) {}

    /**
     * Record an action. Action names are dotted, e.g. `team.member_role_changed`.
     * Values under secret-looking keys are stored as "[redacted]".
     *
     * @param  array<string, mixed>  $changes
     */
    public function record(string $action, ?Model $subject = null, array $changes = [], ?Team $team = null): AuditLog
    {
        return $this->write(($team ?? $this->currentTeam->get())?->id, $action, $subject, $changes);
    }

    /**
     * Record a super-admin action on the whole platform. It belongs to no team, whichever
     * team the admin happens to have selected, so no team's owner ever sees it.
     *
     * @param  array<string, mixed>  $changes
     */
    public function recordPlatform(string $action, ?Model $subject = null, array $changes = []): AuditLog
    {
        return $this->write(null, $action, $subject, $changes);
    }

    /** @param  array<string, mixed>  $changes */
    private function write(?int $teamId, string $action, ?Model $subject, array $changes): AuditLog
    {
        // Resolve the request at call time: this service may outlive the request it was built in.
        $request = request();
        $userId = $request->user()?->getAuthIdentifier();

        return AuditLog::query()->create([
            'team_id' => $teamId,
            'user_id' => is_int($userId) ? $userId : null,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'changes' => $changes === [] ? null : self::redact($changes),
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 509),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function redact(array $values): array
    {
        $redacted = [];

        foreach ($values as $key => $value) {
            $redacted[$key] = match (true) {
                preg_match(self::SECRET_KEY_PATTERN, (string) $key) === 1 => self::REDACTED,
                is_array($value) && ! array_is_list($value) => self::redact($value),
                default => $value,
            };
        }

        return $redacted;
    }
}
