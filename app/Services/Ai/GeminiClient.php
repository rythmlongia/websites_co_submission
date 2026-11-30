<?php

namespace App\Services\Ai;

use App\Exceptions\AiUnavailableException;
use App\Models\AiRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin wrapper around the Gemini REST API.
 *
 * Every failure mode (no key, network down, 429/5xx, safety block, unparsable JSON)
 * is turned into AiUnavailableException so callers can degrade gracefully.
 */
class GeminiClient
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    public function __construct(
        private ?string $apiKey = null,
        private ?string $model = null,
        private ?int $timeout = null,
    ) {
        $this->apiKey ??= config('services.gemini.key');
        $this->model ??= config('services.gemini.model', 'gemini-2.5-flash');
        $this->timeout ??= config('services.gemini.timeout', 60);
    }

    public function isConfigured(): bool
    {
        return ! empty($this->apiKey);
    }

    /**
     * Ask for a JSON object back. Returns the decoded array.
     *
     * @param  array<int, array>  $extraParts  additional Gemini "parts" (e.g. inline images)
     */
    public function json(string $purpose, string $system, string $prompt, array $extraParts = [], ?int $siteId = null, float $temperature = 0.2): array
    {
        $response = $this->call($purpose, [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], $extraParts)]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature' => $temperature,
            ],
        ], $siteId);

        return $this->decodeJson($this->text($response), $purpose, $siteId);
    }

    /** Plain text answer (used for OCR). */
    public function plainText(string $purpose, string $system, string $prompt, array $extraParts = [], ?int $siteId = null): string
    {
        $response = $this->call($purpose, [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => array_merge([['text' => $prompt]], $extraParts)]],
            'generationConfig' => ['temperature' => 0],
        ], $siteId);

        return $this->text($response);
    }

    /**
     * Web search via Gemini's Google Search grounding tool.
     * Grounding cannot be combined with JSON mode, so we ask for JSON in prose and parse leniently.
     *
     * @return array{data: array, sources: array<int, array{uri: string, title: string}>}
     */
    public function searchJson(string $purpose, string $system, string $prompt, ?int $siteId = null): array
    {
        $response = $this->call($purpose, [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'tools' => [['google_search' => new \stdClass]],
            'generationConfig' => ['temperature' => 0],
        ], $siteId);

        $sources = [];
        foreach (data_get($response, 'candidates.0.groundingMetadata.groundingChunks', []) as $chunk) {
            if ($uri = data_get($chunk, 'web.uri')) {
                $sources[] = ['uri' => $uri, 'title' => (string) data_get($chunk, 'web.title', '')];
            }
        }

        return ['data' => $this->decodeJson($this->text($response), $purpose, $siteId), 'sources' => $sources];
    }

    public static function inlineFile(string $absolutePath, string $mime): array
    {
        return ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode(file_get_contents($absolutePath))]];
    }

    private function call(string $purpose, array $body, ?int $siteId): array
    {
        if (! $this->isConfigured()) {
            $this->log($siteId, $purpose, false, 0, 'GEMINI_API_KEY is not set');
            throw new AiUnavailableException('AI is not configured (GEMINI_API_KEY is empty).');
        }

        $url = sprintf(self::ENDPOINT, $this->model);
        $attempts = 3;
        $lastError = 'unknown error';
        $started = microtime(true);

        for ($i = 1; $i <= $attempts; $i++) {
            try {
                $res = Http::timeout($this->timeout)
                    ->withHeaders(['x-goog-api-key' => $this->apiKey])
                    ->acceptJson()
                    ->post($url, $body);

                if ($res->successful()) {
                    $json = $res->json() ?? [];
                    $finish = data_get($json, 'candidates.0.finishReason');
                    if (! data_get($json, 'candidates.0.content.parts')) {
                        $lastError = 'AI returned no content (finishReason='.($finish ?? data_get($json, 'promptFeedback.blockReason', 'none')).')';
                        break; // a content block will not fix itself on retry
                    }
                    $this->log($siteId, $purpose, true, $started);

                    return $json;
                }

                $lastError = 'HTTP '.$res->status().': '.mb_substr((string) data_get($res->json(), 'error.message', $res->body()), 0, 300);

                // Retry only transient failures.
                if (! in_array($res->status(), [408, 429, 500, 502, 503, 504], true)) {
                    break;
                }
            } catch (ConnectionException $e) {
                $lastError = 'Connection failed: '.$e->getMessage();
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                break;
            }

            if ($i < $attempts) {
                usleep((int) (1_000_000 * (2 ** $i))); // 2s, 4s
            }
        }

        $this->log($siteId, $purpose, false, $started, $lastError);
        Log::warning("Gemini call '{$purpose}' failed: {$lastError}");

        throw new AiUnavailableException($lastError);
    }

    private function text(array $response): string
    {
        $out = '';
        foreach (data_get($response, 'candidates.0.content.parts', []) as $part) {
            // skip "thought" parts some models emit
            if (! empty($part['thought'])) {
                continue;
            }
            $out .= $part['text'] ?? '';
        }

        return trim($out);
    }

    private function decodeJson(string $text, string $purpose, ?int $siteId): array
    {
        $clean = trim($text);
        // strip ```json fences
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $clean);
        $decoded = json_decode($clean, true);

        if (! is_array($decoded)) {
            // lenient: grab the first {...} block
            if (preg_match('/\{.*\}/s', $clean, $m)) {
                $decoded = json_decode($m[0], true);
            }
        }

        if (! is_array($decoded)) {
            $this->log($siteId, $purpose.':parse', false, 0, 'Unparsable JSON: '.mb_substr($text, 0, 200));
            throw new AiUnavailableException('AI returned a response we could not understand.');
        }

        return $decoded;
    }

    private function log(?int $siteId, string $purpose, bool $ok, float|int $started, ?string $error = null): void
    {
        try {
            AiRun::create([
                'site_id' => $siteId,
                'purpose' => $purpose,
                'success' => $ok,
                'duration_ms' => $started ? (int) ((microtime(true) - $started) * 1000) : null,
                'error' => $error ? mb_substr($error, 0, 1000) : null,
            ]);
        } catch (Throwable) {
            // logging must never break the pipeline
        }
    }
}
