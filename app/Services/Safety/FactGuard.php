<?php

namespace App\Services\Safety;

/**
 * Post-generation check on AI-written marketing copy.
 *
 * Any sentence that contains a number, email, URL or a "claim" phrase (award, best, since...)
 * that is NOT backed by the fact ledger is removed, and a warning is recorded so the owner sees it.
 */
class FactGuard
{
    private const CLAIM_PHRASES = [
        'award', 'certified', 'accredited', 'licensed', 'guarantee', 'number one', 'no. 1', '#1', 'best',
        'leading', 'top-rated', 'top rated', 'rated', 'years of experience', 'decades', 'since', 'established',
        'trusted by', 'thousands', 'hundreds', 'million', 'satisfied customers', 'happy customers', '5-star',
        'five-star', 'five star', 'renowned', 'famous', 'premier', 'world-class', 'world class', 'finest',
        'organic', 'eco-friendly', 'family-owned', 'family owned', 'reviews', 'michelin', 'iso',
    ];

    private string $corpus;

    private string $corpusDigits;

    /** @param  array<int, string>  $allowedTexts  fact values + business name + city */
    public function __construct(array $allowedTexts)
    {
        $this->corpus = mb_strtolower(implode(' | ', $allowedTexts));
        $this->corpusDigits = preg_replace('/[^\d|]/', '', implode('|', $allowedTexts));
    }

    /**
     * @return array{text: string, removed: array<int, string>}
     */
    public function clean(string $text): array
    {
        $removed = [];
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($text)) ?: [];
        $kept = [];

        foreach ($sentences as $s) {
            $reason = $this->unsupported($s);
            if ($reason) {
                $removed[] = '"'.mb_substr($s, 0, 160).'" — '.$reason;
            } else {
                $kept[] = $s;
            }
        }

        return ['text' => trim(implode(' ', $kept)), 'removed' => $removed];
    }

    private function unsupported(string $s): ?string
    {
        $lower = mb_strtolower($s);

        if (preg_match_all('/\d[\d,.]*/', $s, $m)) {
            foreach ($m[0] as $num) {
                $d = preg_replace('/\D/', '', $num);
                if ($d !== '' && ! str_contains($this->corpusDigits, $d)) {
                    return "number {$num} is not in your facts";
                }
            }
        }
        if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $s, $m) && ! str_contains($this->corpus, mb_strtolower($m[0]))) {
            return 'email not in your facts';
        }
        if (preg_match('#(https?://|www\.)\S+#i', $s, $m) && ! str_contains($this->corpus, mb_strtolower(rtrim($m[0], '.,')))) {
            return 'link not in your facts';
        }
        foreach (self::CLAIM_PHRASES as $p) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($p, '/').'(?:s|es|ed|ing)?(?![\p{L}])/u', $lower) && ! str_contains($this->corpus, $p)) {
                return "claim \"{$p}\" is not backed by your sources";
            }
        }

        return null;
    }
}
