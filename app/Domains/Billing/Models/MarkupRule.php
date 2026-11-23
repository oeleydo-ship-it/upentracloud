<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Shared\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * How much Upentra adds to a provider's monthly cost for managed servers (spec §9.2).
 * Scope `global`, `provider` (a provider type) or `provider_size` (type + size slug);
 * the most specific rule wins. `percent` adds a share of the cost, `fixed` an amount.
 *
 * @property int $id
 * @property string $ulid
 * @property string $scope global|provider|provider_size
 * @property string|null $provider_type
 * @property string|null $size_slug
 * @property string $type percent|fixed
 * @property string $value
 */
class MarkupRule extends Model
{
    use HasPublicUlid;

    public const SCOPES = ['global', 'provider', 'provider_size'];

    public const TYPES = ['percent', 'fixed'];

    protected $fillable = ['scope', 'provider_type', 'size_slug', 'type', 'value'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2'];
    }
}
