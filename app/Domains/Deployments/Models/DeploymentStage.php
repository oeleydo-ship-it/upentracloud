<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Models;

use App\Domains\Deployments\Enums\DeploymentStatus;
use App\Domains\Deployments\Enums\StageStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $deployment_id
 * @property DeploymentStatus $stage
 * @property StageStatus $status
 * @property string $output
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class DeploymentStage extends Model
{
    public $timestamps = false;

    protected $fillable = ['deployment_id', 'stage', 'status', 'output', 'started_at', 'finished_at'];

    protected $attributes = ['output' => ''];

    protected function casts(): array
    {
        return [
            'stage' => DeploymentStatus::class,
            'status' => StageStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
