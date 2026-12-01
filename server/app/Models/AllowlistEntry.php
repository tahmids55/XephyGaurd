<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllowlistEntry extends Model
{
    protected $fillable = ['template_id', 'value', 'kind', 'enabled', 'source', 'note', 'created_by'];

    protected $casts = ['enabled' => 'boolean'];

    public const SOURCES = ['seed', 'manual', 'import'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(AllowlistTemplate::class, 'template_id');
    }
}
