<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Docker container metadata recorded after a Docker deploy (spec §10.3).
 *
 * @property int $id
 * @property int $application_id
 * @property int|null $deployment_id
 * @property string $container_id
 * @property string $name
 * @property string|null $image
 * @property string|null $color
 */
class Container extends Model
{
    protected $fillable = ['application_id', 'deployment_id', 'container_id', 'name', 'image', 'color'];
}
