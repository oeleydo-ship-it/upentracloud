<?php

declare(strict_types=1);

namespace App\Domains\Audit\Listeners;

use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;

final class RecordAuthSecurityEvents
{
    public function __construct(private readonly SecurityEventRecorder $recorder) {}

    public function onFailed(Failed $event): void
    {
        $email = $event->credentials['email'] ?? null;

        // Fortify's custom sign-in callback raises Failed without the user, so find it by email.
        $user = $event->user instanceof User ? $event->user
            : (is_string($email) ? User::query()->where('email', $email)->first() : null);

        $this->recorder->record(
            'login.failed',
            $user,
            is_string($email) ? ['email' => $email] : [],
        );
    }

    public function onLogin(Login $event): void
    {
        $this->recorder->record('login.succeeded', $event->user instanceof User ? $event->user : null);
    }

    public function onPasswordReset(PasswordReset $event): void
    {
        $this->recorder->record('password.reset', $event->user instanceof User ? $event->user : null);
    }

    public function onTwoFactorEnabled(TwoFactorAuthenticationEnabled $event): void
    {
        $this->recorder->record('two_factor.enabled', $event->user);
    }

    public function onTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->recorder->record('two_factor.disabled', $event->user);
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            Failed::class => 'onFailed',
            Login::class => 'onLogin',
            PasswordReset::class => 'onPasswordReset',
            TwoFactorAuthenticationEnabled::class => 'onTwoFactorEnabled',
            TwoFactorAuthenticationDisabled::class => 'onTwoFactorDisabled',
        ];
    }
}
