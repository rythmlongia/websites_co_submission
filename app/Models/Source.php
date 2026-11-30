<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Source extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'injection_flagged' => 'boolean',
        'injection_matches' => 'array',
        'is_image' => 'boolean',
        'use_in_gallery' => 'boolean',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function publicFileUrl(): ?string
    {
        return $this->path ? Storage::disk('public')->url($this->path) : null;
    }
}
