<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\InvalidatesPolicies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named set of allowed domains (docs/plan/allowlist.md). `edited` = staff changed it; the seed import then skips it.
 * Its name is in the agent's notice text of allowlist PCs (F135 Step 9), so a change re-resolves cached policies.
 */
class AllowlistTemplate extends Model
{
    use InvalidatesPolicies;

    protected $fillable = ['slug', 'name', 'description', 'builtin', 'edited'];

    protected $casts = ['builtin' => 'boolean', 'edited' => 'boolean'];

    public function entries(): HasMany
    {
        return $this->hasMany(AllowlistEntry::class, 'template_id');
    }
}
