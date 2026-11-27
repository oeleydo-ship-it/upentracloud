<?php

declare(strict_types=1);

namespace App\Domains\Teams\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use App\Domains\Teams\Tenancy\BelongsToTeam;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Optional IP/CIDR allowlist entry restricting dashboard and API access for a team.
 *
 * @property int $id
 * @property string $ulid
 * @property int $team_id
 * @property string $ip_or_cidr
 * @property string|null $label
 * @property Carbon $created_at
 */
class IpRestriction extends Model
{
    use BelongsToTeam, HasPublicUlid;

    protected $fillable = ['team_id', 'ip_or_cidr', 'label'];
}
