<?php

declare(strict_types=1);

namespace App\Domains\Applications\Actions;

use App\Domains\Applications\Models\Application;
use App\Domains\Applications\Models\EnvironmentVariable;
use App\Domains\Audit\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Replaces the production variables. A null value keeps the stored value, so the
 * browser never has to hold secrets it didn't change. Only variable names are audited (the audit logger redacts fields named like *key*).
 */
final class UpdateEnvironment
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<array{key: string, value: string|null}>  $variables
     */
    public function handle(Application $app, array $variables): void
    {
        $environment = $app->production();

        DB::transaction(function () use ($environment, $variables): void {
            $keep = [];

            foreach ($variables as $variable) {
                $keep[] = $variable['key'];

                if ($variable['value'] === null) {
                    continue;
                }

                $environment->variables()->updateOrCreate(['key' => $variable['key']], ['value' => $variable['value']]);
            }

            $environment->variables()->whereNotIn('key', $keep)->get()->each(fn (EnvironmentVariable $v) => $v->delete());
        });

        $this->audit->record('app.env_updated', $app, ['variables' => array_column($variables, 'key')]);
    }
}
