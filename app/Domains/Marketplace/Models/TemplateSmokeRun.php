<?php

declare(strict_types=1);

namespace App\Domains\Marketplace\Models;

use App\Domains\Marketplace\Notifications\TemplateSmokeTestsFailed;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * One smoke test of a template in a nightly batch (upentra:smoke-templates).
 *
 * @property int $id
 * @property string $batch
 * @property int $template_id
 * @property int|null $application_id the smoke app while it exists
 * @property 'running'|'passed'|'failed' $status
 * @property string|null $message why it failed
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property-read Template $template
 */
class TemplateSmokeRun extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function finish(string $status, ?string $message = null): void
    {
        $this->forceFill(['status' => $status, 'message' => $message, 'finished_at' => now()])->save();
    }

    /** Tells super admins, once per batch, which templates failed. */
    public static function reportBatch(string $batch): void
    {
        $failed = self::query()->with('template')->where('batch', $batch)->where('status', 'failed')->orderBy('id')->get();

        if ($failed->isEmpty()) {
            return;
        }

        Notification::send(
            User::query()->where('is_super_admin', true)->get(),
            new TemplateSmokeTestsFailed(
                array_values($failed->map(fn (self $run) => "{$run->template->name}: {$run->message}")->all()),
                url('/admin/templates'),
            ),
        );
    }
}
