<?php

namespace App\Http\Controllers;

use App\Exceptions\AiUnavailableException;
use App\Models\Fact;
use App\Models\Question;
use App\Models\Section;
use App\Models\Site;
use App\Models\Source;
use App\Services\Pipeline\FactExtractor;
use App\Services\Pipeline\Pipeline;
use App\Services\Pipeline\SiteGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SiteController extends Controller
{
    public function __construct(private Pipeline $pipeline)
    {
    }

    public function index()
    {
        return view('sites.index', ['sites' => Site::latest()->get()]);
    }

    public function create()
    {
        return view('sites.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'business_name' => 'required|string|max:150',
            'city' => 'nullable|string|max:100',
            'links' => 'nullable|string|max:5000',
            'google_business' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:10000',
            'files' => 'nullable|array|max:12',
            'files.*' => 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp,txt,csv,md,docx',
        ]);

        $site = Site::create([
            'business_name' => trim($data['business_name']),
            'city' => isset($data['city']) ? trim($data['city']) : null,
            'slug' => Site::uniqueSlug($data['business_name'], $data['city'] ?? null),
        ]);

        $this->addSources($site, $request, $data);
        $this->pipeline->dispatch($site, 'ingest');

        return redirect()->route('sites.show', $site);
    }

    /** Add more material to an existing site and re-run. */
    public function addSources(Site $site, Request $request, ?array $data = null)
    {
        $data ??= $request->validate([
            'links' => 'nullable|string|max:5000',
            'google_business' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:10000',
            'files' => 'nullable|array|max:12',
            'files.*' => 'file|max:10240|mimes:pdf,jpg,jpeg,png,webp,txt,csv,md,docx',
        ]);

        $links = preg_split('/[\s,]+/', (string) ($data['links'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        if (! empty($data['google_business'])) {
            $links[] = trim($data['google_business']);
        }
        foreach (array_slice(array_unique($links), 0, 12) as $url) {
            if (! preg_match('#^(https?://)?[\w.-]+\.[a-z]{2,}#i', $url)) {
                continue;
            }
            $isMaps = preg_match('#(google\.[a-z.]+/maps|maps\.google\.|maps\.app\.goo\.gl|goo\.gl/maps|g\.page|business\.google\.com)#i', $url);
            $site->sources()->create([
                'kind' => $isMaps ? 'google_business' : 'link',
                'label' => $isMaps ? 'Google Business listing' : Str::limit(preg_replace('#^https?://(www\.)?#', '', $url), 60),
                'url' => $url,
                'status' => 'pending',
            ]);
        }

        if (! empty($data['notes'])) {
            $site->sources()->create(['kind' => 'owner_note', 'label' => 'Notes from owner', 'status' => 'pending', 'extracted_text' => $data['notes']]);
        }

        foreach ($request->file('files', []) as $file) {
            /** @var UploadedFile $file */
            $isImage = str_starts_with((string) $file->getMimeType(), 'image/');
            // Images are public (used in the gallery); documents stay private.
            $path = $file->store('sites/'.$site->id, $isImage ? 'public' : 'local');
            $site->sources()->create([
                'kind' => 'file',
                'label' => Str::limit($file->getClientOriginalName(), 120),
                'path' => $path,
                'mime' => $file->getMimeType(),
                'is_image' => $isImage,
                'status' => 'pending',
            ]);
        }

        if ($request->routeIs('sites.sources.store')) {
            $this->pipeline->dispatch($site, 'reanalyse');

            return redirect()->route('sites.show', $site)->with('ok', 'Added. Re-reading everything…');
        }
    }

    public function show(Site $site)
    {
        $site->load(['sources', 'sections', 'questions' => fn ($q) => $q->latest()]);

        return view('sites.show', [
            'site' => $site,
            'facts' => $site->facts()->with('source')->orderBy('key')->get(),
            'openQuestions' => $site->openQuestions()->orderByDesc('blocking')->oldest()->get(),
            'factKeys' => array_keys(FactExtractor::KEYS),
        ]);
    }

    public function status(Site $site)
    {
        return response()->json([
            'status' => $site->status,
            'message' => $site->stage_message,
            'busy' => in_array($site->status, ['ingesting', 'generating'], true),
        ]);
    }

    public function answer(Request $request, Site $site, Question $question)
    {
        abort_unless($question->site_id === $site->id, 404);
        if ($question->answered_at) {
            return back();
        }
        $answer = $request->input('answer');
        if ($answer === '__other__') {
            $answer = $request->input('other');
        }
        $request->validate(['answer' => 'nullable|string|max:20000']);

        $next = $this->pipeline->answer($question, $answer);
        if ($next) {
            $this->pipeline->dispatch($site, $next);
        } elseif (! $site->fresh()->hasBlockingQuestions() && $site->status === 'needs_input') {
            $this->pipeline->dispatch($site, $site->sections()->exists() ? 'generate' : 'analyse');
        }

        return redirect()->route('sites.show', $site)->with('ok', 'Thanks — saved.');
    }

    public function retry(Site $site)
    {
        // Let sources that failed because the AI / network was down try again, then re-run from the top.
        // (ingest only re-reads pending sources and only re-searches if no web search result exists.)
        $site->sources()->whereIn('status', ['skipped', 'failed', 'blocked'])->whereIn('kind', ['file', 'link', 'google_business'])->update(['status' => 'pending']);
        $site->sources()->where('kind', 'web_search')->where('status', 'failed')->delete();
        $this->pipeline->dispatch($site, 'ingest');

        return redirect()->route('sites.show', $site);
    }

    public function regenerateAll(Site $site)
    {
        if ($site->hasBlockingQuestions()) {
            return back()->with('error', 'Please answer the open questions first — we won’t guess.');
        }
        $this->pipeline->dispatch($site, 'generate');

        return redirect()->route('sites.show', $site);
    }

    public function storeFact(Request $request, Site $site)
    {
        $data = $request->validate([
            'key' => 'required|in:'.implode(',', array_keys(FactExtractor::KEYS)),
            'value' => 'required|string|max:1000',
        ]);
        $site->facts()->create($data + ['status' => 'owner', 'quote' => 'Added by owner']);

        return redirect()->to(route('sites.show', $site).'#facts')->with('ok', 'Fact added. Regenerate to use it in the copy (contact details & prices update on regenerate too).');
    }

    public function rejectFact(Site $site, Fact $fact)
    {
        abort_unless($fact->site_id === $site->id, 404);
        $fact->update(['status' => 'rejected', 'quote' => trim(($fact->quote ?? '').' [removed by owner]')]);

        return redirect()->to(route('sites.show', $site).'#facts')->with('ok', 'Fact removed. Regenerate to update the website.');
    }

    public function updateSection(Request $request, Site $site, Section $section)
    {
        abort_unless($section->site_id === $site->id, 404);
        $in = $request->input('content', []);
        $content = $section->content;

        foreach (['headline', 'subheadline', 'cta_label', 'heading', 'body', 'intro'] as $k) {
            if (array_key_exists($k, $in)) {
                $content[$k] = mb_substr(trim(strip_tags((string) $in[$k])), 0, 3000);
            }
        }
        if (array_key_exists('items_text', $in) && in_array($section->type, ['services', 'pricing'], true)) {
            $items = [];
            foreach (preg_split('/\R/', (string) $in['items_text']) as $line) {
                if (trim($line) === '') {
                    continue;
                }
                [$a, $b] = array_pad(array_map('trim', explode('|', strip_tags($line), 2)), 2, '');
                $items[] = $section->type === 'services' ? ['name' => $a, 'description' => $b] : ['name' => $a, 'price' => $b];
            }
            $content['items'] = $items;
        }

        $section->update(['content' => $content, 'edited_by_owner' => true, 'warnings' => null]);

        return redirect()->to(route('sites.show', $site).'#section-'.$section->id)->with('ok', ucfirst($section->type).' saved.');
    }

    public function regenerateSection(Request $request, Site $site, Section $section, SiteGenerator $generator)
    {
        abort_unless($section->site_id === $site->id, 404);
        $request->validate(['instruction' => 'nullable|string|max:500']);

        try {
            $generator->regenerate($site, $section, $request->input('instruction'));
        } catch (AiUnavailableException $e) {
            return redirect()->to(route('sites.show', $site).'#section-'.$section->id)
                ->with('error', 'The AI is unavailable right now ('.Str::limit($e->getMessage(), 120).'). Your section was not changed — you can edit it by hand or try again in a minute.');
        }

        return redirect()->to(route('sites.show', $site).'#section-'.$section->id)->with('ok', ucfirst($section->type).' regenerated.');
    }

    public function toggleSection(Site $site, Section $section)
    {
        abort_unless($section->site_id === $site->id, 404);
        $section->update(['visible' => ! $section->visible]);

        return redirect()->to(route('sites.show', $site).'#section-'.$section->id);
    }

    public function toggleImage(Site $site, Source $source)
    {
        abort_unless($source->site_id === $site->id && $source->is_image, 404);
        $source->update(['use_in_gallery' => ! $source->use_in_gallery]);
        if ($gallery = $site->sections()->where('type', 'gallery')->first()) {
            $c = $gallery->content;
            $c['images'] = $site->galleryImages()->pluck('path')->all();
            $gallery->update(['content' => $c, 'visible' => ! empty($c['images'])]);
        }

        return redirect()->to(route('sites.show', $site).'#sources');
    }

    public function updateSettings(Request $request, Site $site)
    {
        $data = $request->validate([
            'theme_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'slug' => ['required', 'alpha_dash', 'max:80', 'unique:sites,slug,'.$site->id],
        ]);
        $site->update(['theme_color' => $data['theme_color'], 'slug' => Str::lower($data['slug'])]);

        return back()->with('ok', 'Settings saved.');
    }

    public function preview(Site $site)
    {
        return view('public.site', ['data' => $this->snapshot($site), 'preview' => true]);
    }

    public function publish(Site $site)
    {
        if ($site->hasBlockingQuestions()) {
            return back()->with('error', 'Please answer the open questions before publishing.');
        }
        if (! $site->sections()->exists()) {
            return back()->with('error', 'Generate the website first.');
        }
        $site->update([
            'published_snapshot' => $this->snapshot($site),
            'published_at' => now(),
            'status' => 'published',
            'stage_message' => 'Live at '.$site->publicUrl(),
        ]);

        return back()->with('ok', 'Published! Your site is live at '.$site->publicUrl());
    }

    public function unpublish(Site $site)
    {
        $site->update(['published_snapshot' => null, 'published_at' => null, 'status' => 'generated', 'stage_message' => 'Unpublished.']);

        return back()->with('ok', 'Unpublished.');
    }

    public function destroy(Site $site)
    {
        Storage::disk('public')->deleteDirectory('sites/'.$site->id);
        Storage::disk('local')->deleteDirectory('sites/'.$site->id);
        $site->delete();

        return redirect()->route('sites.index')->with('ok', 'Deleted.');
    }

    public function publicSite(string $slug)
    {
        $site = Site::where('slug', $slug)->whereNotNull('published_at')->firstOrFail();

        return view('public.site', ['data' => $site->published_snapshot, 'preview' => false]);
    }

    private function snapshot(Site $site): array
    {
        return [
            'business_name' => $site->business_name,
            'city' => $site->city,
            'theme_color' => $site->theme_color,
            'category' => $site->fact('category'),
            'sections' => $site->sections()->where('visible', true)->get()
                ->map(fn (Section $s) => ['type' => $s->type, 'content' => $s->content])->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
