<?php

declare(strict_types=1);

namespace App\Domains\Domains\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Domains\Models\Domain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marks a verified domain as the primary domain for its application.
 */
final class SetPrimaryDomain
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @throws ValidationException when the domain is not verified yet */
    public function handle(Domain $domain): void
    {
        if ($domain->verified_at === null) {
            throw ValidationException::withMessages([
                'hostname' => 'Verify DNS for this domain before setting it as primary.',
            ]);
        }

        DB::transaction(function () use ($domain): void {
            Domain::withoutTeamScope()
                ->where('application_id', $domain->application_id)
                ->where('id', '!=', $domain->id)
                ->update(['is_primary' => false]);

            $domain->forceFill(['is_primary' => true])->save();
        });

        $this->audit->record('domain.primary_set', $domain->application, [
            'hostname' => $domain->hostname,
        ]);
    }
}
