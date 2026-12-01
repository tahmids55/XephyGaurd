<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\InvalidatesPolicies;
use Illuminate\Database\Eloquent\Model;

/**
 * Reusable policy bundle. `network` controls the CCC layers, `agent` is merged into the Policy JSON
 * that agents receive (see App\Services\PolicyService).
 */
class Profile extends Model
{
    use InvalidatesPolicies;

    protected $fillable = ['name', 'mode', 'description', 'network', 'agent', 'builtin'];

    protected $casts = ['network' => 'array', 'agent' => 'array', 'builtin' => 'boolean'];

    public const MODES = ['always_on', 'practice', 'test'];

    public const CATEGORIES = ['ai', 'ide', 'marketplace', 'vpn', 'custom'];

    /** Modes whose profiles may pick allowlist templates (docs/plan/allowlist.md decision 4). */
    public const ALLOWLIST_MODES = ['practice', 'test'];

    /**
     * Allowlist template slugs this profile picks (`network.allowlist.templates`, F135); [] = no allowlist.
     * Not sent to agents: only the CCC network layers will read it (plan Step 4).
     *
     * @return list<string>
     */
    public function allowlistTemplates(): array
    {
        $t = $this->network['allowlist']['templates'] ?? [];

        return is_array($t) ? array_values(array_filter($t, 'is_string')) : [];
    }

    /**
     * Whether a PC running this profile in a session is an allowlist PC (F135): a Test or Practice profile
     * that picks at least one template, whatever the templates hold (an empty or deleted one fails closed
     * to the CCC only). The one test NetworkPolicyWriter (state document), PolicyService (network lock)
     * and the PAC use; Always-on never restricts, even with picks stored by hand.
     */
    public function picksAllowlist(): bool
    {
        return in_array($this->mode, self::ALLOWLIST_MODES, true) && $this->allowlistTemplates() !== [];
    }
}
