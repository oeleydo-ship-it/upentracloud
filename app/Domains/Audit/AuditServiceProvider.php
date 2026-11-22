<?php

declare(strict_types=1);

namespace App\Domains\Audit;

use App\Domains\Audit\Listeners\RecordAuthSecurityEvents;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\Shared\DomainServiceProvider;
use Illuminate\Support\Facades\Event;

final class AuditServiceProvider extends DomainServiceProvider
{
    protected array $scopedBindings = [
        AuditLogger::class => AuditLogger::class,
        SecurityEventRecorder::class => SecurityEventRecorder::class,
    ];

    public function boot(): void
    {
        parent::boot();

        Event::subscribe(RecordAuthSecurityEvents::class);
    }
}
