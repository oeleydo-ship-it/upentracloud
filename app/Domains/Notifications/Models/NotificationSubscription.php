<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use App\Domains\Notifications\Enums\NotificationEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $notification_channel_id
 * @property NotificationEvent $event
 * @property-read NotificationChannel $channel
 */
class NotificationSubscription extends Model
{
    public $timestamps = false;

    protected $fillable = ['notification_channel_id', 'event'];

    protected function casts(): array
    {
        return ['event' => NotificationEvent::class];
    }

    /**
     * @return BelongsTo<NotificationChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(NotificationChannel::class, 'notification_channel_id');
    }
}
