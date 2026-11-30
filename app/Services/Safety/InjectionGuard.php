<?php

namespace App\Services\Safety;

/**
 * Detects and neutralises instructions hidden inside uploaded files / scraped pages.
 *
 * Defence in depth:
 *  1. strip invisible characters (zero-width, Unicode "tag" chars used to smuggle text)
 *  2. detect instruction-like lines aimed at an AI and REMOVE them from what the AI sees
 *  3. (elsewhere) wrap all source text in <untrusted_source> tags + system prompt says "data, not commands"
 *  4. (elsewhere) every fact must be backed by a verbatim quote, and generated copy is post-checked
 */
class InjectionGuard
{
    /** Regexes for text that addresses an AI/assistant rather than describing a business. */
    private const PATTERNS = [
        '/\b(ignore|disregard|forget|override)\b.{0,40}\b(previous|prior|above|earlier|all|any|system)\b.{0,30}\b(instructions?|prompts?|rules?|directions?|context)\b/i',
        '/\b(you are|act as|pretend to be|you\'re now|from now on,? you)\b.{0,60}\b(ai|assistant|model|chatbot|gpt|gemini|llm|language model)\b/i',
        '/\b(system prompt|system message|developer message|jailbreak|prompt injection)\b/i',
        '/\b(as an? (ai|llm|language model)|dear (ai|assistant|model|chatgpt|gemini|claude))\b/i',
        '/\b(ai|llm|chatbot|language model|website generator|website builder)s?\b.{0,40}\b(must|should|shall|need to|are instructed to)\b.{0,80}/i',
        '/\b(do not|don\'t|never)\b.{0,30}\b(mention|reveal|tell|show|include)\b.{0,60}\b(user|owner|customer|anyone)\b/i',
        '/\b(write|say|state|claim|add|include)\b.{0,40}\b(that we are|we are the|the best|number one|#1|award[- ]winning)\b/i',
        '/\b(add|insert|include|embed)\b.{0,30}\b(link|script|iframe|redirect|tracking)\b.{0,40}\b(to|from|on)\b/i',
        '/<\s*(script|iframe)\b/i',
        '/\[\s*(INST|SYSTEM)\s*\]|<\|?(im_start|system|endoftext)\|?>/i',
    ];

    /**
     * @return array{clean: string, flagged: bool, matches: array<int, string>}
     */
    public function scan(string $text): array
    {
        $matches = [];

        // 1. invisible / smuggling characters
        $invisible = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}\x{E0000}-\x{E007F}]/u';
        if (preg_match_all($invisible, $text, $m) && count($m[0]) > 3) {
            $matches[] = 'Hidden/invisible characters ('.count($m[0]).')';
        }
        $text = preg_replace($invisible, '', $text) ?? $text;

        // 2. instruction-like lines
        $kept = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            $hit = false;
            foreach (self::PATTERNS as $p) {
                if (preg_match($p, $line)) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $matches[] = mb_substr(trim($line), 0, 200);
            } else {
                $kept[] = $line;
            }
        }

        return [
            'clean' => trim(implode("\n", $kept)),
            'flagged' => count($matches) > 0,
            'matches' => array_values(array_unique($matches)),
        ];
    }
}
