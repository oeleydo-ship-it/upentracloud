<?php

declare(strict_types=1);

namespace App\Domains\Platform\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Install\InstallState;
use App\Domains\Platform\Models\PlatformSetting;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Teams\Actions\CreatePersonalTeam;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finishes the first-run wizard: creates the first super admin, saves the app name and
 * locks the installer. Claiming the `install.completed_at` row first (primary key) means
 * two browsers submitting at once can't both create a super admin.
 */
final class CompleteInstallation
{
    public function __construct(
        private readonly CreatePersonalTeam $createPersonalTeam,
        private readonly PlatformSettings $settings,
        private readonly InstallState $state,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{app_name: string, name: string, email: string, password: string}  $input
     */
    public function handle(array $input): User
    {
        try {
            $user = DB::transaction(function () use ($input): User {
                $completedAt = now()->toIso8601String();

                PlatformSetting::query()->create([
                    'key' => PlatformSettingKey::InstallCompletedAt->value,
                    'value' => $completedAt,
                ]);

                if (User::query()->where('is_super_admin', true)->exists()) {
                    throw new NotFoundHttpException;
                }

                $user = User::query()->create([
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'password' => $input['password'],
                ]);
                $user->forceFill(['is_super_admin' => true, 'email_verified_at' => now()])->save();

                $this->createPersonalTeam->handle($user);

                $this->settings->set(PlatformSettingKey::InstallCompletedAt, $completedAt, $user);
                $this->settings->set(PlatformSettingKey::AppName, $input['app_name'], $user);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // Another request finished the install first.
            throw new NotFoundHttpException;
        }

        config(['app.name' => $input['app_name']]);
        $this->state->markInstalled();
        $this->audit->recordPlatform('platform.installed', $user, ['app_name' => [null, $input['app_name']]]);

        return $user;
    }
}
