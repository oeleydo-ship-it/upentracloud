<?php

declare(strict_types=1);

namespace App\Domains\Platform\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stops an account from using Upentra (abuse, fraud). Sign-in is refused, live sessions end
 * on their next request (EnsureAccountActive) and API tokens are revoked. Teams, servers and
 * billing are left as they are: suspending a person isn't deleting their customers' sites.
 */
final class SuspendUser
{
    public const SIGN_IN_MESSAGE = 'This account is suspended. Contact support if you think this is a mistake.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SecurityEventRecorder $security,
    ) {}

    /** @throws ValidationException */
    public function handle(User $admin, User $user, string $reason): void
    {
        if ($admin->is($user)) {
            throw ValidationException::withMessages(['user' => "You can't suspend your own account."]);
        }

        if ($user->is_super_admin) {
            throw ValidationException::withMessages(['user' => 'Remove super admin from this account before suspending it.']);
        }

        if ($user->suspended_at !== null) {
            throw ValidationException::withMessages(['user' => "{$user->name} is already suspended."]);
        }

        $user->forceFill(['suspended_at' => now(), 'suspension_reason' => $reason])->save();
        $user->tokens()->delete();

        // Redis sessions can't be found by user; EnsureAccountActive ends those instead.
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        $this->audit->recordPlatform('admin.user_suspended', $user, ['reason' => $reason]);
        $this->security->record('account.suspended', $user, ['by' => $admin->email]);
    }
}
