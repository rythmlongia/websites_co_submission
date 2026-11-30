<?php

namespace App\Services\Pipeline;

use App\Jobs\RunPipelineStage;
use App\Models\Question;
use App\Models\Site;
use App\Models\Source;
use App\Services\Ingest\FileExtractor;
use App\Services\Ingest\LinkFetcher;
use App\Services\Safety\InjectionGuard;
use Illuminate\Support\Facades\Storage;

/**
 * Orchestrates:  ingest  ->  (ask owner)  ->  analyse  ->  (ask owner)  ->  generate
 *
 * Every stage is idempotent and can be re-run. The pipeline pauses with status
 * "needs_input" whenever a blocking question is open: we ask rather than guess.
 */
class Pipeline
{
    public function __construct(
        private FileExtractor $files,
        private LinkFetcher $links,
        private InjectionGuard $guard,
        private WebResearcher $research,
        private FactExtractor $extractor,
        private ConflictDetector $conflicts,
        private SiteGenerator $generator,
    ) {
    }

    public function dispatch(Site $site, string $stage): void
    {
        $site->update(['status' => $stage === 'generate' ? 'generating' : 'ingesting', 'stage_message' => 'Queued…']);
        RunPipelineStage::dispatch($site->id, $stage);
    }

    // ---------------------------------------------------------------- stage 1
    public function ingest(Site $site): void
    {
        $this->progress($site, 'ingesting', 'Reading your files and links…');

        foreach ($site->sources()->where('status', 'pending')->get() as $source) {
            $this->readSource($site, $source);
        }

        if (! $site->sources()->where('kind', 'web_search')->exists()) {
            $this->progress($site, 'ingesting', 'Searching the web for your business…');
            $this->research->research($site);
        }

        if ($site->openQuestions()->where('type', 'disambiguation')->exists()) {
            $this->progress($site, 'needs_input', 'We found more than one possible match online. Please tell us which one is you.');

            return;
        }

        $this->analyse($site);
    }

    public function readSource(Site $site, Source $source): void
    {
        if ($source->kind === 'file') {
            $result = $this->files->extract(Storage::disk($source->is_image ? 'public' : 'local')->path($source->path), (string) $source->mime, $source->label, $site->id);
        } elseif (in_array($source->kind, ['link', 'google_business'], true)) {
            $result = $this->links->fetch((string) $source->url);
            if ($source->kind === 'google_business' && $result['status'] !== 'ok') {
                $place = $this->links->placeNameFromMapsUrl($result['final_url'] ?? $source->url);
                $result['error'] = 'Google Maps pages cannot be read directly'.($place ? "; we used the listing name \"{$place}\" to search the web instead." : '; we search the web for your listing instead.');
                $result['status'] = 'skipped';
            }
        } else { // owner_note
            $result = ['status' => 'ok', 'text' => $source->extracted_text, 'error' => null];
        }

        $text = (string) ($result['text'] ?? '');
        $scan = $this->guard->scan($text);

        $source->update([
            'status' => $result['status'],
            'error' => $result['error'],
            'extracted_text' => $scan['clean'] !== '' ? $scan['clean'] : null,
            'injection_flagged' => $scan['flagged'],
            'injection_matches' => $scan['matches'] ?: null,
        ]);

        if ($scan['flagged']) {
            $site->questions()->create([
                'type' => 'injection',
                'prompt' => "\"{$source->label}\" contained text that tries to give instructions to an AI. We ignored it and did not use it:\n• "
                    .implode("\n• ", array_slice($scan['matches'], 0, 5)),
                'options' => [['value' => 'ok', 'label' => 'OK, ignore it']],
                'blocking' => false,
            ]);
        }

        if (in_array($result['status'], ['blocked', 'partial'], true) && $source->kind === 'link') {
            $site->questions()->create([
                'type' => 'blocked_source',
                'prompt' => "We couldn't read {$source->url} ({$result['error']}). If it has important info (bio, phone, hours, prices), paste it here. Otherwise leave empty.",
                'blocking' => false,
            ]);
        }
    }

    // ---------------------------------------------------------------- stage 2
    public function analyse(Site $site): void
    {
        $this->progress($site, 'ingesting', 'Extracting and cross-checking facts…');

        // Fresh run: drop machine facts and unanswered machine questions; owner answers survive.
        $site->facts()->where('status', '!=', 'owner')->delete();
        $site->questions()->whereNull('answered_at')->whereIn('type', ['conflict', 'missing'])->delete();

        $sources = $site->sources()->whereIn('status', ['ok', 'partial'])->get();
        $usedAi = $this->extractor->extract($site, $sources);

        $this->conflicts->detect($site);

        if ($site->hasBlockingQuestions()) {
            $this->progress($site, 'needs_input', 'Your sources disagree on something. Please confirm before we build.');

            return;
        }

        $this->generate($site, $usedAi ? null : 'AI is unavailable: only phone numbers, emails and links could be read automatically.');
    }

    // ---------------------------------------------------------------- stage 3
    public function generate(Site $site, ?string $note = null): void
    {
        $this->progress($site, 'generating', 'Writing your website…');
        $this->generator->generateAll($site);
        $site->refresh();

        $msg = $site->ai_degraded
            ? 'AI is unavailable right now, so we built a basic version from your facts. Click “Regenerate all” later for better copy.'
            : 'Your website is ready. Review it, edit anything, then publish.';
        $this->progress($site, $site->published_at ? 'published' : 'generated', trim(($note ? $note.' ' : '').$msg));
    }

    // ---------------------------------------------------------------- answers
    /** Apply an owner answer. Returns the next stage to run, if any. */
    public function answer(Question $q, ?string $answer): ?string
    {
        $site = $q->site;
        $answer = $answer !== null ? trim($answer) : null;

        switch ($q->type) {
            case 'disambiguation':
                $this->research->applyChoice($site, $q, (string) $answer);
                $next = $site->openQuestions()->where('type', 'disambiguation')->exists() ? null : 'analyse';
                break;

            case 'conflict':
                $values = $answer === '__all__'
                    ? collect($q->options)->pluck('value')->reject(fn ($v) => $v === '__all__')->all()
                    : [$answer];
                foreach (array_filter($values) as $v) {
                    $site->facts()->create(['key' => $q->fact_key, 'value' => mb_substr($v, 0, 1000), 'status' => 'owner', 'quote' => 'Confirmed by owner']);
                }
                foreach ($site->facts()->where('key', $q->fact_key)->where('status', 'conflict')->get() as $f) {
                    $f->update(['status' => 'rejected', 'quote' => trim(($f->quote ?? '').' [not chosen by owner]')]);
                }
                $q->update(['answer' => $answer === '__all__' ? 'All' : $answer, 'answered_at' => now()]);
                $next = $site->hasBlockingQuestions() ? null : 'generate';
                break;

            case 'missing':
                if ($answer) {
                    $site->facts()->create(['key' => $q->fact_key, 'value' => mb_substr($answer, 0, 1000), 'status' => 'owner', 'quote' => 'Provided by owner']);
                }
                $q->update(['answer' => $answer ?: '(skipped)', 'answered_at' => now()]);
                $next = $answer && $site->sections()->exists() ? 'generate' : null;
                break;

            case 'blocked_source':
                if ($answer) {
                    $site->sources()->create(['kind' => 'owner_note', 'label' => 'Pasted by owner', 'status' => 'pending', 'extracted_text' => mb_substr($answer, 0, 20000)]);
                }
                $q->update(['answer' => $answer ? 'Pasted '.mb_strlen($answer).' characters' : '(skipped)', 'answered_at' => now()]);
                $next = $answer ? 'reanalyse' : null;
                break;

            default: // injection notice
                $q->update(['answer' => 'Acknowledged', 'answered_at' => now()]);
                $next = null;
        }

        return $next;
    }

    /** Re-read new owner notes and re-run analysis + generation. */
    public function reanalyse(Site $site): void
    {
        foreach ($site->sources()->where('status', 'pending')->get() as $source) {
            $this->readSource($site, $source);
        }
        $this->analyse($site);
    }

    private function progress(Site $site, string $status, string $message): void
    {
        $site->update(['status' => $status, 'stage_message' => $message]);
    }
}
