<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Section extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'content' => 'array',
        'warnings' => 'array',
        'visible' => 'boolean',
        'edited_by_owner' => 'boolean',
    ];

    public const TYPES = ['hero', 'about', 'services', 'pricing', 'gallery', 'contact'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
