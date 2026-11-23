<?php

declare(strict_types=1);

namespace App\Domains\Databases\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Databases\Models\DatabaseUser;
use App\Domains\Databases\Services\DatabaseScript;
use App\Domains\Databases\Services\DatabaseSql;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Sets a new password on the server, then stores it. Rotation is how a lost password is recovered. */
final class RotateDatabasePassword
{
    public function __construct(
        private readonly DatabaseScript $script,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string the new password, to be shown once
     *
     * @throws ValidationException
     */
    public function handle(DatabaseUser $user, ?User $by = null): string
    {
        $password = Str::random(32);
        $sql = DatabaseSql::setPassword($user->engine, $user->username, $password);

        if (! $this->script->run($user->server, $user->engine, "Change password for {$user->username}", $sql, $by)) {
            throw ValidationException::withMessages(['password' => "Couldn't change the password on the server. The old one still works."]);
        }

        $user->forceFill(['password' => $password])->save();
        $this->audit->record('database_user.password_rotated', $user, ['username' => $user->username]);

        return $password;
    }
}
