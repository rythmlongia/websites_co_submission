<?php

namespace App\Services\Ingest;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fetches a public web page and turns it into plain text.
 *
 * Social networks frequently block bots or serve a login wall. We detect that and
 * return status "blocked" (so the UI can ask the owner to paste the info) instead of
 * pretending we read the page. Open Graph meta tags are still salvaged when present.
 */
class LinkFetcher
{
    /** These hosts serve bots a login wall / preview only. We use the public preview and say so. */
    private const SOCIAL_HOSTS = ['instagram.com', 'facebook.com', 'fb.com', 'linkedin.com', 'x.com', 'twitter.com', 'tiktok.com', 'threads.net'];

    private const BLOCK_HINTS = [
        'log in to continue', 'login to continue', 'sign in to continue', 'log into facebook',
        'you must log in', 'please enable javascript', 'enable javascript to', 'checking your browser',
        'captcha', 'are you a robot', 'access denied', 'unusual traffic', 'sign up to see',
        'create an account or log in', 'join linkedin', 'this page isn\'t available',
    ];

    /**
     * @return array{status: string, text: ?string, error: ?string, final_url: ?string}
     */
    public function fetch(string $url): array
    {
        $url = trim($url);
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }

        if (! $this->isSafePublicUrl($url)) {
            return ['status' => 'failed', 'text' => null, 'error' => 'URL points to a private/invalid address; refused.', 'final_url' => null];
        }

        try {
            $res = Http::timeout(15)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (compatible; AIBuildsMyWebsite/1.0; +https://github.com)',
                    'Accept-Language' => 'en-IN,en;q=0.9',
                ])
                ->withOptions(['allow_redirects' => ['max' => 5, 'track_redirects' => true]])
                ->get($url);
        } catch (Throwable $e) {
            return ['status' => 'failed', 'text' => null, 'error' => 'Could not reach the page: '.mb_substr($e->getMessage(), 0, 200), 'final_url' => null];
        }

        $history = $res->header('X-Guzzle-Redirect-History');
        $finalUrl = $history ? trim(last(explode(',', $history))) : $url;
        $html = (string) $res->body();
        $meta = $this->metaTags($html);

        if (in_array($res->status(), [401, 403, 429, 999], true)) {
            return $this->blockedWithMeta($meta, $finalUrl, 'The site blocked automated access (HTTP '.$res->status().').');
        }
        if (! $res->successful()) {
            return ['status' => 'failed', 'text' => null, 'error' => 'HTTP '.$res->status(), 'final_url' => $finalUrl];
        }

        $host = preg_replace('/^(www|m|web)\./', '', strtolower((string) parse_url($finalUrl, PHP_URL_HOST)));
        if (collect(self::SOCIAL_HOSTS)->contains(fn ($h) => $host === $h || str_ends_with($host, '.'.$h))) {
            return $this->blockedWithMeta($meta, $finalUrl, 'Social networks block automated reading of full profiles.');
        }

        $text = $this->htmlToText($html);
        $lower = mb_strtolower($text);
        $looksBlocked = preg_match('#/(login|accounts/login|checkpoint|authwall|signup)#i', $finalUrl)
            || (mb_strlen($text) < 1500 && collect(self::BLOCK_HINTS)->contains(fn ($h) => str_contains($lower, $h)));

        if ($looksBlocked) {
            return $this->blockedWithMeta($meta, $finalUrl, 'The page is behind a login wall or bot check.');
        }

        $out = trim(($meta ? $meta."\n\n" : '').$this->jsonLd($html)."\n\n".$text);

        if (mb_strlen($out) < 40) {
            return ['status' => 'blocked', 'text' => $out ?: null, 'error' => 'The page returned almost no readable text (probably rendered with JavaScript).', 'final_url' => $finalUrl];
        }

        return ['status' => 'ok', 'text' => mb_substr($out, 0, 30000), 'error' => null, 'final_url' => $finalUrl];
    }

    /**
     * Google Maps / Business links are JS apps: we can't scrape them reliably,
     * but the URL itself contains the place name, which helps web search.
     */
    public function placeNameFromMapsUrl(?string $url): ?string
    {
        if ($url && preg_match('#/maps/place/([^/@?]+)#', urldecode($url), $m)) {
            return trim(str_replace('+', ' ', $m[1]));
        }

        return null;
    }

    private function blockedWithMeta(string $meta, string $finalUrl, string $why): array
    {
        // Open Graph tags are often served even to bots (e.g. Instagram bio / follower counts)
        return [
            'status' => $meta !== '' ? 'partial' : 'blocked',
            'text' => $meta !== '' ? $meta : null,
            'error' => $why.($meta !== '' ? ' Only the public preview (title/description) was readable.' : ''),
            'final_url' => $finalUrl,
        ];
    }

    private function metaTags(string $html): string
    {
        $lines = [];
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $lines[] = 'Page title: '.$this->clean($m[1]);
        }
        foreach (['og:title', 'og:description', 'description', 'twitter:description', 'og:site_name'] as $name) {
            $q = preg_quote($name, '#');
            if (preg_match('#<meta[^>]+(?:property|name)=["\']'.$q.'["\'][^>]*content=["\']([^"\']*)["\']#i', $html, $m)
                || preg_match('#<meta[^>]+content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']'.$q.'["\']#i', $html, $m)) {
                $val = $this->clean($m[1]);
                if ($val !== '') {
                    $lines[] = ucfirst($name).': '.$val;
                }
            }
        }

        return implode("\n", array_unique($lines));
    }

    /** schema.org LocalBusiness JSON-LD is gold: structured phone/address/hours. */
    private function jsonLd(string $html): string
    {
        $out = [];
        if (preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m)) {
            foreach ($m[1] as $block) {
                $data = json_decode(html_entity_decode(trim($block)), true);
                if (is_array($data)) {
                    $out[] = 'Structured data: '.mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 4000);
                }
            }
        }

        return implode("\n", $out);
    }

    private function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg|iframe|template)\b[^>]*>.*?</\1>#is', ' ', $html);
        // Hidden elements are a classic injection hiding spot: drop them.
        $html = preg_replace('#<([a-z0-9]+)[^>]*(?:display\s*:\s*none|visibility\s*:\s*hidden|aria-hidden=["\']true["\'])[^>]*>.*?</\1>#is', ' ', $html);
        $html = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/section|/article)[^>]*>#i', "\n", $html);
        $text = $this->clean(strip_tags($html), keepNewlines: true);
        $text = preg_replace("/\n\s*\n+/", "\n", $text);

        return trim($text);
    }

    private function clean(string $s, bool $keepNewlines = false): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $keepNewlines
            ? trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $s))
            : trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** Basic SSRF protection: only public http(s) hosts. */
    private function isSafePublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return false;
        }
        $host = $parts['host'];
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }
}
