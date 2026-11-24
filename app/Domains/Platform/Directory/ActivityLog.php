<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Models\SecurityEvent;
use App\Domains\Teams\Models\Team;
use App\Models\User;

/**
 * The audit log and security events of the whole platform, newest first. Audit changes are
 * already redacted when recorded (AuditLogger), and security events never hold passwords.
 */
final class ActivityLog
{
    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function audit(?string $q, ?string $teamUlid): array
    {
        $query = AuditLog::query()->with(['user', 'team'])->latest('created_at')->latest('id');

        if ($teamUlid !== null) {
            $query->where('team_id', Team::query()->where('ulid', $teamUlid)->value('id') ?? 0);
        }

        if ($q !== null) {
            $query->where(fn ($w) => $w->where('action', 'like', Page::prefix($q))
                ->orWhereIn('user_id', User::query()->where('email', 'like', Page::like($q))->select('id')));
        }

        return Page::paginate($query, fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'team' => $log->team?->name,
            'teamUlid' => $log->team?->ulid,
            'user' => $log->user?->email,
            // Type and id only: loading each subject would go through its team scope.
            'subject' => $log->subject_type !== null ? class_basename($log->subject_type).' #'.$log->subject_id : null,
            'changes' => $log->changes,
            'ip' => $log->ip,
            'at' => $log->created_at->toIso8601String(),
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}} */
    public function security(?string $q): array
    {
        $query = SecurityEvent::query()->with('user')->latest('created_at')->latest('id');

        if ($q !== null) {
            $query->where(fn ($w) => $w->where('type', 'like', Page::prefix($q))
                ->orWhereIn('user_id', User::query()->where('email', 'like', Page::like($q))->select('id')));
        }

        return Page::paginate($query, fn (SecurityEvent $event): array => [
            'id' => $event->id,
            'type' => $event->type,
            'user' => $event->user?->email,
            'ip' => $event->ip,
            'userAgent' => $event->user_agent,
            'meta' => $event->meta,
            'at' => $event->created_at->toIso8601String(),
        ]);
    }
}
