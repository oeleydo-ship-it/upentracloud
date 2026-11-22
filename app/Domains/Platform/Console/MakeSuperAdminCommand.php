<?php

declare(strict_types=1);

namespace App\Domains\Platform\Console;

use App\Models\User;
use Illuminate\Console\Command;

final class MakeSuperAdminCommand extends Command
{
    protected $signature = 'upentra:make-super-admin {email : Email of an existing user}';

    protected $description = 'Give an existing user access to the super-admin area';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user with email {$email}.");

            return self::FAILURE;
        }

        $user->forceFill(['is_super_admin' => true])->save();
        $this->info("{$email} is now a super admin.");

        return self::SUCCESS;
    }
}
