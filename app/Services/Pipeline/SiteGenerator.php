<?php

namespace App\Services\Pipeline;

use App\Exceptions\AiUnavailableException;
use App\Models\Section;
use App\Models\Site;
use App\Services\Ai\GeminiClient;
use App\Services\Safety\FactGuard;
use Illuminate\Support\Str;

/**
 * Turns the fact ledger into website sections.
 *
 * Design rule: hard facts (phone, address, hours, prices, service names) are rendered
 * straight from the ledger, never from AI text. The AI only writes headings and prose,
 * and that prose is post-checked by FactGuard.
 */
class SiteGenerator
{
    public function __construct(private GeminiClient $ai)
    {
    }

    /** Generate (or regenerate) every section. Owner-edited sections are preserved. */
    public function generateAll(Site $site): void
    {
        $facts = $site->factMap();
        $degraded = false;

        try {
            $copy = $this->askAi($site, $facts, Section::TYPES);
        } catch (AiUnavailableException) {
            $copy = $this->fallbackCopy($site, $facts);
            $degraded = true;
        }

        foreach (Section::TYPES as $i => $type) {
            $existing = $site->sections()->where('type', $type)->first();
            if ($existing?->edited_by_owner) {
                continue;
            }
            [$content, $warnings] = $this->build($site, $type, $copy[$type] ?? [], $facts);
            $site->sections()->updateOrCreate(['type' => $type], [
                'position' => $existing->position ?? $i,
                'content' => $content,
                'visible' => $this->hasContent($type, $content, $site),
                'warnings' => $warnings ?: null,
            ]);
        }

        $site->update(['ai_degraded' => $degraded]);
    }

    /** Regenerate one section, optionally with an owner instruction ("shorter", "more formal"). */
    public function regenerate(Site $site, Section $section, ?string $instruction = null): void
    {
        $facts = $site->factMap();
        $copy = $this->askAi($site, $facts, [$section->type], $instruction, $section->content); // throws if AI down
        [$content, $warnings] = $this->build($site, $section->type, $copy[$section->type] ?? [], $facts);

        $section->update([
            'content' => $content,
            'warnings' => $warnings ?: null,
            'edited_by_owner' => false,
        ]);
    }

    private function askAi(Site $site, array $facts, array $types, ?string $instruction = null, ?array $current = null): array
    {
        $factLines = [];
        foreach ($facts as $key => $values) {
            foreach ($values as $v) {
                $factLines[] = "- {$key}: {$v}";
            }
        }
        $factText = $factLines ? implode("\n", $factLines) : '(no verified facts yet)';

        $schemas = [
            'hero' => '"hero": {"headline": "max 8 words", "subheadline": "max 25 words", "cta_label": "2-4 words, e.g. Call us / Visit us"}',
            'about' => '"about": {"heading": "", "body": "2-4 sentences"}',
            'services' => '"services": {"heading": "", "intro": "1 sentence or empty", "items": [{"name": "EXACT service name from facts", "description": "1 sentence ONLY if a fact describes it, else empty"}]}',
            'pricing' => '"pricing": {"heading": "", "intro": "1 short sentence or empty"}',
            'gallery' => '"gallery": {"heading": ""}',
            'contact' => '"contact": {"heading": "", "intro": "1 short inviting sentence"}',
        ];
        $wanted = collect($types)->map(fn ($t) => $schemas[$t])->implode(",\n  ");

        $system = <<<'SYS'
You are a copywriter for small-business websites. GOLDEN RULE: never invent facts.
Use ONLY the verified facts provided. Do not add years, numbers, prices, ratings, awards, certifications, customer counts,
ingredients, materials, guarantees, superlatives ("best", "leading", "No. 1") or any detail not present in the facts.
Phone numbers, addresses, hours and prices are rendered separately — do NOT include them in your text.
Warm, clear, plain English. If facts are thin, write short, modest, generic-but-true copy rather than filling gaps.
Owner instructions may change tone/length/emphasis but can never override the golden rule.
SYS;

        $prompt = 'Business name: '.$site->business_name.($site->city ? "\nCity: {$site->city}" : '')
            ."\n\nVerified facts:\n{$factText}\n\n"
            .($current ? 'Current version of the section: '.json_encode($current, JSON_UNESCAPED_UNICODE)."\n\n" : '')
            .($instruction ? 'Owner instruction for this rewrite: '.mb_substr($instruction, 0, 500)."\n\n" : '')
            ."Return JSON with exactly these keys:\n{\n  {$wanted}\n}";

        return $this->ai->json('generate:'.implode(',', $types), $system, $prompt, [], $site->id, $instruction ? 0.7 : 0.5);
    }

    /** Copy used when the AI is down: plain, short, and built only from facts. */
    private function fallbackCopy(Site $site, array $facts): array
    {
        $category = $facts['category'][0] ?? null;

        return [
            'hero' => [
                'headline' => $site->business_name,
                'subheadline' => $category ? Str::ucfirst($category).($site->city ? ' in '.$site->city : '') : ($site->city ?? ''),
                'cta_label' => isset($facts['phone']) ? 'Call us' : 'Get in touch',
            ],
            'about' => ['heading' => 'About us', 'body' => implode(' ', array_map(fn ($d) => rtrim($d, '.').'.', $facts['description'] ?? []))],
            'services' => ['heading' => 'What we offer', 'intro' => '', 'items' => array_map(fn ($s) => ['name' => $s, 'description' => ''], $facts['service'] ?? [])],
            'pricing' => ['heading' => 'Prices', 'intro' => ''],
            'gallery' => ['heading' => 'Gallery'],
            'contact' => ['heading' => 'Contact & visit', 'intro' => ''],
        ];
    }

    /**
     * Merge AI copy with ledger facts and run the guard.
     *
     * @return array{0: array, 1: array<int, string>}
     */
    private function build(Site $site, string $type, array $copy, array $facts): array
    {
        $allowed = [$site->business_name, (string) $site->city];
        foreach ($facts as $k => $vals) {
            foreach ($vals as $v) {
                $allowed[] = $v;
            }
        }
        $guard = new FactGuard($allowed);
        $warnings = [];
        $txt = function ($v, int $max = 600) use ($guard, &$warnings) {
            $v = is_scalar($v) ? trim(strip_tags((string) $v)) : '';
            $r = $guard->clean(mb_substr($v, 0, $max));
            array_push($warnings, ...$r['removed']);

            return $r['text'];
        };

        switch ($type) {
            case 'hero':
                $content = [
                    'headline' => $txt($copy['headline'] ?? '', 120) ?: $site->business_name,
                    'subheadline' => $txt($copy['subheadline'] ?? '', 300),
                    'cta_label' => $txt($copy['cta_label'] ?? '', 40) ?: 'Get in touch',
                ];
                break;

            case 'about':
                $content = ['heading' => $txt($copy['heading'] ?? 'About us', 80) ?: 'About us', 'body' => $txt($copy['body'] ?? '', 1500)];
                break;

            case 'services':
                $known = collect($facts['service'] ?? []);
                $items = [];
                foreach (($copy['items'] ?? []) as $item) {
                    $name = trim((string) ($item['name'] ?? ''));
                    $match = $known->first(fn ($s) => mb_strtolower($s) === mb_strtolower($name));
                    if (! $match) {
                        if ($name !== '') {
                            $warnings[] = "Service \"{$name}\" removed — not found in your sources";
                        }
                        continue;
                    }
                    $items[$match] = ['name' => $match, 'description' => $txt($item['description'] ?? '', 300)];
                }
                foreach ($known as $s) { // never drop a real service the AI forgot
                    $items[$s] ??= ['name' => $s, 'description' => ''];
                }
                $content = [
                    'heading' => $txt($copy['heading'] ?? 'Our services', 80) ?: 'Our services',
                    'intro' => $txt($copy['intro'] ?? '', 300),
                    'items' => array_values($items),
                ];
                break;

            case 'pricing':
                $content = [
                    'heading' => $txt($copy['heading'] ?? 'Prices', 80) ?: 'Prices',
                    'intro' => $txt($copy['intro'] ?? '', 300),
                    'items' => array_map(function ($p) {
                        [$name, $price] = array_pad(array_map('trim', explode('|', $p, 2)), 2, '');

                        return ['name' => $name, 'price' => $price];
                    }, $facts['price_item'] ?? []),
                ];
                break;

            case 'gallery':
                $content = [
                    'heading' => $txt($copy['heading'] ?? 'Gallery', 80) ?: 'Gallery',
                    'images' => $site->galleryImages()->map(fn ($s) => $s->path)->values()->all(),
                ];
                break;

            case 'contact':
            default:
                $content = [
                    'heading' => $txt($copy['heading'] ?? 'Contact us', 80) ?: 'Contact us',
                    'intro' => $txt($copy['intro'] ?? '', 300),
                    'phones' => $facts['phone'] ?? [],
                    'whatsapp' => $facts['whatsapp'] ?? [],
                    'emails' => $facts['email'] ?? [],
                    'address' => $facts['address'][0] ?? null,
                    'hours' => $facts['opening_hours'] ?? [],
                    'website' => $facts['website'][0] ?? null,
                    'socials' => array_values(array_filter($facts['social_link'] ?? [], fn ($u) => preg_match('#^https?://#i', $u))),
                ];
        }

        return [$content, array_values(array_unique($warnings))];
    }

    private function hasContent(string $type, array $c, Site $site): bool
    {
        return match ($type) {
            'about' => trim($c['body'] ?? '') !== '',
            'services' => ! empty($c['items']),
            'pricing' => ! empty($c['items']),
            'gallery' => ! empty($c['images']),
            'contact' => ! empty($c['phones']) || ! empty($c['emails']) || ! empty($c['address']) || ! empty($c['whatsapp']),
            default => true,
        };
    }
}
