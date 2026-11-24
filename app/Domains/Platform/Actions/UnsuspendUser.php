<?php

declare(strict_types=1);

namespace App\Domains\Platform\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Models\User;

/** Lets a suspended account sign in again. Revoked API tokens stay revoked. */
final class UnsuspendUser
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SecurityEventRecorder $security,
    ) {}

    public function handle(User $admin, User $user): void
    {
        $user->forceFill(['suspended_at' => null, 'suspension_reason' => null])->save();

        $this->audit->recordPlatform('admin.user_unsuspended', $user);
        $this->security->record('account.unsuspended', $user, ['by' => $admin->email]);
    }
}
