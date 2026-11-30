<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Site extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'published_snapshot' => 'array',
        'published_at' => 'datetime',
        'ai_degraded' => 'boolean',
    ];

    /** Fact keys that can only have ONE true value. Disagreement => ask the owner. */
    public const SINGLE_VALUE_KEYS = ['phone', 'whatsapp', 'email', 'address', 'opening_hours', 'website', 'founded_year', 'owner_name'];

    /** Facts a decent small-business site really needs; if missing we ask (non-blocking). */
    public const ESSENTIAL_KEYS = ['phone', 'address', 'opening_hours'];

    public static function uniqueSlug(string $name, ?string $city): string
    {
        $base = Str::slug(trim($name.' '.($city ?? ''))) ?: 'site';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    public function sources(): HasMany
    {
        return $this->hasMany(Source::class);
    }

    public function facts(): HasMany
    {
        return $this->hasMany(Fact::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(Section::class)->orderBy('position');
    }

    public function openQuestions()
    {
        return $this->questions()->whereNull('answered_at');
    }

    public function hasBlockingQuestions(): bool
    {
        return $this->openQuestions()->where('blocking', true)->exists();
    }

    /** Facts the website is allowed to use: verified by quote or typed by the owner. */
    public function usableFacts()
    {
        return $this->facts()->whereIn('status', ['verified', 'owner'])->orderBy('key')->orderBy('id')->get();
    }

    /** key => [values] map of usable facts. */
    public function factMap(): array
    {
        $map = [];
        foreach ($this->usableFacts() as $f) {
            $map[$f->key][] = $f->value;
        }
        foreach ($map as $k => $vals) {
            $map[$k] = array_values(array_unique($vals));
        }

        return $map;
    }

    public function fact(string $key): ?string
    {
        return $this->factMap()[$key][0] ?? null;
    }

    public function galleryImages()
    {
        return $this->sources()->where('is_image', true)->where('use_in_gallery', true)->whereIn('status', ['ok', 'skipped'])->get();
    }

    public function publicUrl(): string
    {
        return url('/s/'.$this->slug);
    }
}
