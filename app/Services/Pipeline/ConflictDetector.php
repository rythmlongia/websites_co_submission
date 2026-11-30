<?php

namespace App\Services\Pipeline;

use App\Models\Fact;
use App\Models\Site;

/**
 * Finds single-valued facts on which sources disagree (e.g. two phone numbers)
 * and turns them into questions for the owner. Also asks about missing essentials.
 */
class ConflictDetector
{
    public function detect(Site $site): void
    {
        $ownerKeys = $site->facts()->where('status', 'owner')->pluck('key')->unique()->all();
        $verified = $site->facts()->where('status', 'verified')->with('source')->get();

        foreach (Site::SINGLE_VALUE_KEYS as $key) {
            if (in_array($key, $ownerKeys, true)) {
                continue; // owner already decided; owner wins
            }
            $facts = $verified->where('key', $key)->values();
            if ($facts->count() < 2) {
                continue;
            }

            $groups = $this->group($key, $facts->all());
            if (count($groups) < 2) {
                continue;
            }

            $options = [];
            foreach ($groups as $group) {
                $labels = collect($group)->map(fn (Fact $f) => $f->source?->label ?? 'unknown')->unique()->implode(', ');
                $options[] = ['value' => $group[0]->value, 'label' => $group[0]->value.'  (from: '.mb_substr($labels, 0, 120).')'];
                foreach ($group as $f) {
                    $f->update(['status' => 'conflict']);
                }
            }
            if (in_array($key, ['phone', 'whatsapp', 'email'], true)) {
                $options[] = ['value' => '__all__', 'label' => 'All of these are correct — show them all'];
            }

            $site->questions()->create([
                'type' => 'conflict',
                'fact_key' => $key,
                'prompt' => 'Your sources disagree about your '.str_replace('_', ' ', $key).'. Which is correct?',
                'options' => $options,
                'blocking' => true,
            ]);
        }

        // Missing essentials: ask, but don't block (the site can be published without them).
        $have = $site->facts()->whereIn('status', ['verified', 'owner', 'conflict'])->pluck('key')->unique()->all();
        $alreadyAsked = $site->questions()->where('type', 'missing')->whereNotNull('answered_at')->pluck('fact_key')->all();
        foreach (Site::ESSENTIAL_KEYS as $key) {
            if (! in_array($key, $have, true) && ! in_array($key, $alreadyAsked, true)) {
                $site->questions()->create([
                    'type' => 'missing',
                    'fact_key' => $key,
                    'prompt' => 'We could not find your '.str_replace('_', ' ', $key).' in any source. What is it? (Leave empty to skip — we will not make one up.)',
                    'blocking' => false,
                ]);
            }
        }
    }

    /**
     * Group facts whose values mean the same thing (e.g. "+91 98765 43210" == "098765-43210").
     *
     * @param  array<int, Fact>  $facts
     * @return array<int, array<int, Fact>>
     */
    private function group(string $key, array $facts): array
    {
        $groups = [];
        foreach ($facts as $f) {
            $placed = false;
            foreach ($groups as &$g) {
                if ($this->same($key, $g[0]->value, $f->value)) {
                    $g[] = $f;
                    $placed = true;
                    break;
                }
            }
            unset($g);
            if (! $placed) {
                $groups[] = [$f];
            }
        }

        return $groups;
    }

    public function same(string $key, string $a, string $b): bool
    {
        $digits = fn ($s) => preg_replace('/\D/', '', $s);

        switch ($key) {
            case 'phone':
            case 'whatsapp':
                return substr($digits($a), -10) === substr($digits($b), -10);
            case 'email':
                return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
            case 'website':
                $h = fn ($u) => preg_replace('/^www\./', '', strtolower((string) parse_url(preg_match('#^https?://#', $u) ? $u : 'https://'.$u, PHP_URL_HOST)));

                return $h($a) === $h($b);
            case 'founded_year':
                return $digits($a) === $digits($b);
            default:
                $na = preg_replace('/[^a-z0-9]/', '', mb_strtolower($a));
                $nb = preg_replace('/[^a-z0-9]/', '', mb_strtolower($b));
                if ($na === $nb || ($na !== '' && $nb !== '' && (str_contains($na, $nb) || str_contains($nb, $na)))) {
                    return true;
                }
                // Numbers must agree exactly (house no., PIN code, hours), words may vary slightly.
                if ($digits($a) !== $digits($b)) {
                    return false;
                }
                similar_text($na, $nb, $pct);

                return $pct >= 80;
        }
    }
}
