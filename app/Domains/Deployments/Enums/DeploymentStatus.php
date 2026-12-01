<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Enums;

/**
 * Deployment pipeline (spec §10.3): queued → cloning → installing → building →
 * deploying → testing → completed | failed. Stages a type doesn't need are
 * skipped, so a deployment may jump ahead; a queued one can be cancelled.
 */
enum DeploymentStatus: string
{
    case Queued = 'queued';
    case Cloning = 'cloning';
    case Installing = 'installing';
    case Building = 'building';
    case Deploying = 'deploying';
    case Testing = 'testing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public static function stages(): array
    {
        return [self::Cloning, self::Installing, self::Building, self::Deploying, self::Testing];
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }

    public function canTransitionTo(self $to): bool
    {
        if ($this->isFinished()) {
            return false;
        }

        return match ($to) {
            self::Failed => true,
            // Before traffic switches: queued directly, cloning..building cooperatively (see CancelDeployment).
            self::Cancelled => $this->isCancellable(),
            self::Queued => false,
            default => $this->order() < $to->order(),
        };
    }

    /** Cancelling is safe until the deploying stage switches traffic to the new release. */
    public function isCancellable(): bool
    {
        return in_array($this, [self::Queued, self::Cloning, self::Installing, self::Building], true);
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    private function order(): int
    {
        return match ($this) {
            self::Queued => 0,
            self::Cloning => 1,
            self::Installing => 2,
            self::Building => 3,
            self::Deploying => 4,
            self::Testing => 5,
            self::Completed => 6,
            self::Failed, self::Cancelled => 7,
        };
    }
}
