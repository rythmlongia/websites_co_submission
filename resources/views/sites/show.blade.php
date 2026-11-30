@extends('layouts.app')
@section('title', $site->business_name.' — AI Builds My Website')
@section('content')
@php
    $busy = in_array($site->status, ['ingesting', 'generating'], true);
    $input = 'w-full border border-slate-300 rounded-lg px-3 py-2 text-sm';
    $btn = 'text-sm px-3 py-1.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50';
    $srcBadge = ['ok' => 'bg-emerald-100 text-emerald-700', 'blocked' => 'bg-amber-100 text-amber-800', 'partial' => 'bg-amber-50 text-amber-700', 'failed' => 'bg-rose-100 text-rose-700',
                 'skipped' => 'bg-slate-100 text-slate-600', 'pending' => 'bg-sky-100 text-sky-700', 'candidate' => 'bg-violet-100 text-violet-700'];
    $factBadge = ['verified' => 'bg-emerald-100 text-emerald-700', 'owner' => 'bg-sky-100 text-sky-700', 'conflict' => 'bg-amber-100 text-amber-800', 'rejected' => 'bg-rose-50 text-rose-600 line-through'];
@endphp

{{-- Header --}}
<div class="flex flex-wrap items-start justify-between gap-4 mb-6">
    <div>
        <div class="flex items-center gap-3">
            <h1 class="text-2xl font-bold">{{ $site->business_name }}</h1>
            @include('sites.partials.status', ['status' => $site->status])
        </div>
        <p class="text-slate-500 text-sm">{{ $site->city }} @if($site->chosen_candidate) · matched online: {{ \Illuminate\Support\Str::after($site->chosen_candidate, 'Web: ') }} @endif</p>
    </div>
    <div class="flex flex-wrap gap-2">
        @if ($site->sections->isNotEmpty())
            <a href="{{ route('sites.preview', $site) }}" target="_blank" class="{{ $btn }}">Preview ↗</a>
        @endif
        @if (in_array($site->status, ['error', 'needs_input', 'generated', 'published']) || $site->ai_degraded)
            <form method="POST" action="{{ route('sites.retry', $site) }}">@csrf<button class="{{ $btn }}" title="Re-read sources & re-check facts">↻ Re-run analysis</button></form>
        @endif
        @if ($site->sections->isNotEmpty())
            <form method="POST" action="{{ route('sites.regenerate', $site) }}">@csrf<button class="{{ $btn }}" @disabled($busy)>✨ Regenerate all</button></form>
        @endif
        @if ($site->published_at)
            <form method="POST" action="{{ route('sites.publish', $site) }}">@csrf<button class="text-sm px-3 py-1.5 rounded-lg bg-emerald-600 text-white hover:bg-emerald-500" @disabled($busy)>Update live site</button></form>
            <form method="POST" action="{{ route('sites.unpublish', $site) }}">@csrf<button class="{{ $btn }}">Unpublish</button></form>
        @elseif ($site->sections->isNotEmpty())
            <form method="POST" action="{{ route('sites.publish', $site) }}">@csrf<button class="text-sm px-4 py-1.5 rounded-lg bg-emerald-600 text-white hover:bg-emerald-500" @disabled($busy)>🚀 Publish</button></form>
        @endif
    </div>
</div>

@if ($site->published_at)
    <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm flex flex-wrap items-center gap-2">
        <span>🌐 Live:</span>
        <a href="{{ $site->publicUrl() }}" target="_blank" class="font-mono font-medium text-emerald-800 underline">{{ $site->publicUrl() }}</a>
        <span class="text-emerald-700 text-xs">published {{ $site->published_at->diffForHumans() }} — edits below go live when you click “Update live site”.</span>
    </div>
@endif

{{-- Progress --}}
<div id="progress" class="mb-6 rounded-xl border px-4 py-3 text-sm flex items-center gap-3
    {{ $site->status === 'error' ? 'bg-rose-50 border-rose-200 text-rose-800' : ($site->status === 'needs_input' ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-white border-slate-200') }}">
    @if ($busy)
        <svg class="animate-spin h-4 w-4 text-sky-600 shrink-0" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/><path fill="currentColor" class="opacity-75" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
    @endif
    <span id="progress-msg">{{ $site->stage_message ?? 'Ready.' }}</span>
</div>

@if ($site->ai_degraded && ! $busy)
    <div class="mb-6 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        ⚠️ <b>AI was unavailable</b> when this version was built, so the text is basic and was assembled only from your facts. Nothing was invented. Click <b>Regenerate all</b> once the AI is back.
    </div>
@endif

{{-- Questions --}}
@if ($openQuestions->isNotEmpty())
    <section class="mb-8">
        <h2 class="font-semibold mb-2">We need your help <span class="text-slate-400 font-normal text-sm">— we never guess</span></h2>
        <div class="space-y-3">
            @foreach ($openQuestions as $q)
                <form method="POST" action="{{ route('sites.questions.answer', [$site, $q]) }}"
                      class="rounded-xl border p-4 {{ $q->blocking ? 'bg-amber-50 border-amber-300' : ($q->type === 'injection' ? 'bg-rose-50 border-rose-200' : 'bg-white border-slate-200') }}">
                    @csrf
                    <div class="flex items-center gap-2 mb-2">
                        <span class="text-[11px] uppercase tracking-wide font-semibold px-2 py-0.5 rounded bg-white/70 border border-slate-200">{{ str_replace('_', ' ', $q->type) }}</span>
                        @if ($q->blocking) <span class="text-[11px] font-semibold text-amber-700">Required before we build</span> @endif
                    </div>
                    <p class="text-sm whitespace-pre-line mb-3">{{ $q->prompt }}</p>
                    @if ($q->options && $q->type !== 'injection')
                        <div class="space-y-1.5 mb-3">
                            @foreach ($q->options as $i => $opt)
                                <label class="flex items-start gap-2 text-sm"><input type="radio" name="answer" value="{{ $opt['value'] }}" class="mt-1" @checked($i === 0) required> <span>{{ $opt['label'] }}</span></label>
                            @endforeach
                            @if ($q->type === 'conflict')
                                <label class="flex items-start gap-2 text-sm"><input type="radio" name="answer" value="__other__" class="mt-1"> <span>Something else: <input name="other" class="border border-slate-300 rounded px-2 py-0.5 text-sm" placeholder="correct value"></span></label>
                            @endif
                        </div>
                        <button class="text-sm px-4 py-1.5 rounded-lg bg-slate-900 text-white">Confirm</button>
                    @elseif ($q->type === 'injection')
                        <input type="hidden" name="answer" value="ok">
                        <button class="{{ $btn }}">OK, got it</button>
                    @else
                        <textarea name="answer" rows="{{ $q->type === 'blocked_source' ? 4 : 2 }}" class="{{ $input }} mb-2" placeholder="{{ $q->type === 'blocked_source' ? 'Paste your bio, timings, prices… (optional)' : 'Type the correct value' }}"></textarea>
                        <div class="flex gap-2">
                            <button class="text-sm px-4 py-1.5 rounded-lg bg-slate-900 text-white">Save</button>
                            <button name="answer" value="" class="{{ $btn }}" formnovalidate>Skip</button>
                        </div>
                    @endif
                </form>
            @endforeach
        </div>
    </section>
@endif

<div class="grid lg:grid-cols-5 gap-8">
    {{-- Website editor --}}
    <section class="lg:col-span-3">
        <h2 class="font-semibold mb-2">Website sections</h2>
        @if ($site->sections->isEmpty())
            <div class="bg-white border border-dashed border-slate-300 rounded-xl p-8 text-center text-sm text-slate-500">
                {{ $busy ? 'Building… this usually takes under a minute.' : 'The website will appear here once the open questions are answered.' }}
            </div>
        @endif
        <div class="space-y-4">
            @foreach ($site->sections as $section)
                @php $c = $section->content; @endphp
                <div id="section-{{ $section->id }}" class="bg-white border border-slate-200 rounded-xl {{ $section->visible ? '' : 'opacity-60' }}">
                    <div class="flex items-center justify-between px-4 py-2.5 border-b border-slate-100">
                        <div class="font-medium capitalize">{{ $section->type }}
                            @if ($section->edited_by_owner) <span class="text-[11px] text-sky-700 bg-sky-50 px-1.5 py-0.5 rounded ml-1">edited by you</span> @endif
                            @unless ($section->visible) <span class="text-[11px] text-slate-500 bg-slate-100 px-1.5 py-0.5 rounded ml-1">hidden</span> @endunless
                        </div>
                        <form method="POST" action="{{ route('sites.sections.toggle', [$site, $section]) }}">@csrf
                            <button class="text-xs text-slate-500 hover:text-slate-900">{{ $section->visible ? 'Hide' : 'Show' }}</button>
                        </form>
                    </div>
                    <div class="px-4 py-3 text-sm space-y-1">
                        @if (!empty($c['headline'])) <div class="text-lg font-semibold">{{ $c['headline'] }}</div> @endif
                        @if (!empty($c['subheadline'])) <div class="text-slate-600">{{ $c['subheadline'] }}</div> @endif
                        @if (!empty($c['heading']) && empty($c['headline'])) <div class="font-semibold">{{ $c['heading'] }}</div> @endif
                        @if (!empty($c['body'])) <p class="text-slate-600">{{ $c['body'] }}</p> @endif
                        @if (!empty($c['intro'])) <p class="text-slate-600">{{ $c['intro'] }}</p> @endif
                        @if (!empty($c['items']))
                            <ul class="list-disc ml-5 text-slate-600">
                                @foreach (array_slice($c['items'], 0, 8) as $it)
                                    <li>{{ $it['name'] }}@if(!empty($it['price'])) — <b>{{ $it['price'] }}</b>@endif @if(!empty($it['description'])) <span class="text-slate-400">— {{ $it['description'] }}</span>@endif</li>
                                @endforeach
                                @if (count($c['items']) > 8) <li class="list-none text-slate-400">+{{ count($c['items']) - 8 }} more</li> @endif
                            </ul>
                        @endif
                        @if ($section->type === 'gallery') <div class="text-slate-500">{{ count($c['images'] ?? []) }} photo(s) — choose them under Sources.</div> @endif
                        @if ($section->type === 'contact')
                            <div class="text-slate-600 text-xs space-y-0.5">
                                @foreach (($c['phones'] ?? []) as $p) <div>📞 {{ $p }}</div> @endforeach
                                @foreach (($c['emails'] ?? []) as $e) <div>✉️ {{ $e }}</div> @endforeach
                                @if (!empty($c['address'])) <div>📍 {{ $c['address'] }}</div> @endif
                                @foreach (($c['hours'] ?? []) as $h) <div>🕒 {{ $h }}</div> @endforeach
                                <div class="text-slate-400">Contact details come from the fact ledger → edit them there.</div>
                            </div>
                        @endif
                    </div>
                    @if (!empty($section->warnings))
                        <div class="mx-4 mb-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-xs text-amber-900">
                            <b>Removed from AI text because it wasn't backed by your sources:</b>
                            <ul class="list-disc ml-4 mt-1">@foreach ($section->warnings as $w)<li>{{ $w }}</li>@endforeach</ul>
                        </div>
                    @endif
                    <div class="px-4 pb-3 flex flex-wrap gap-2 items-start">
                        <details class="w-full">
                            <summary class="inline-block {{ $btn }}">✏️ Edit</summary>
                            <form method="POST" action="{{ route('sites.sections.update', [$site, $section]) }}" class="mt-3 space-y-2">
                                @csrf @method('PUT')
                                @foreach (['headline', 'subheadline', 'cta_label', 'heading', 'intro'] as $k)
                                    @if (array_key_exists($k, $c))
                                        <label class="block text-xs text-slate-500">{{ str_replace('_', ' ', $k) }}
                                            <input name="content[{{ $k }}]" value="{{ $c[$k] }}" class="{{ $input }}">
                                        </label>
                                    @endif
                                @endforeach
                                @if (array_key_exists('body', $c))
                                    <label class="block text-xs text-slate-500">body<textarea name="content[body]" rows="5" class="{{ $input }}">{{ $c['body'] }}</textarea></label>
                                @endif
                                @if (in_array($section->type, ['services', 'pricing']))
                                    <label class="block text-xs text-slate-500">items — one per line, <code>{{ $section->type === 'pricing' ? 'Name | Price' : 'Name | Description' }}</code>
                                        <textarea name="content[items_text]" rows="6" class="{{ $input }} font-mono">{{ collect($c['items'] ?? [])->map(fn($i) => $i['name'].' | '.($i['price'] ?? $i['description'] ?? ''))->implode("\n") }}</textarea>
                                    </label>
                                @endif
                                <button class="text-sm px-4 py-1.5 rounded-lg bg-slate-900 text-white">Save section</button>
                            </form>
                        </details>
                        @if (!in_array($section->type, ['gallery']))
                        <form method="POST" action="{{ route('sites.sections.regenerate', [$site, $section]) }}" class="flex gap-2 w-full"
                              onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').innerText='Rewriting…';">
                            @csrf
                            <input name="instruction" class="{{ $input }}" placeholder="Optional: “shorter”, “more formal”, “mention home delivery”…">
                            <button class="{{ $btn }} whitespace-nowrap">↻ Regenerate</button>
                        </form>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </section>

    {{-- Sidebar --}}
    <aside class="lg:col-span-2 space-y-8">
        {{-- Sources --}}
        <section id="sources">
            <h2 class="font-semibold mb-2">Sources <span class="text-slate-400 font-normal text-sm">({{ $site->sources->count() }})</span></h2>
            <div class="bg-white border border-slate-200 rounded-xl divide-y divide-slate-100">
                @foreach ($site->sources as $src)
                    <div class="px-3 py-2.5 text-sm">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="truncate font-medium" title="{{ $src->url ?? $src->label }}">
                                    {{ ['file' => '📄', 'link' => '🔗', 'google_business' => '📍', 'web_search' => '🔎', 'owner_note' => '📝'][$src->kind] ?? '' }} {{ $src->label }}
                                </div>
                                @if ($src->error) <div class="text-xs text-slate-500 mt-0.5">{{ $src->error }}</div> @endif
                                @if ($src->injection_flagged) <div class="text-xs text-rose-700 mt-0.5">🛡️ Hidden instructions found & ignored</div> @endif
                            </div>
                            <span class="text-[11px] px-2 py-0.5 rounded-full shrink-0 {{ $srcBadge[$src->status] ?? 'bg-slate-100' }}">{{ $src->status }}</span>
                        </div>
                        @if ($src->is_image)
                            <div class="mt-2 flex items-center gap-3">
                                <img src="{{ $src->publicFileUrl() }}" class="h-12 w-16 object-cover rounded" alt="">
                                <form method="POST" action="{{ route('sites.sources.toggle', [$site, $src]) }}">@csrf
                                    <label class="text-xs flex items-center gap-1 cursor-pointer"><input type="checkbox" onchange="this.form.submit()" @checked($src->use_in_gallery)> use in gallery</label>
                                </form>
                            </div>
                        @endif
                        @if ($src->extracted_text)
                            <details class="mt-1"><summary class="text-xs text-slate-400 hover:text-slate-600">view extracted text</summary>
                                <pre class="mt-1 text-[11px] whitespace-pre-wrap bg-slate-50 rounded p-2 max-h-48 overflow-auto">{{ \Illuminate\Support\Str::limit($src->extracted_text, 3000) }}</pre>
                            </details>
                        @endif
                    </div>
                @endforeach
            </div>
            <details class="mt-2">
                <summary class="text-sm text-slate-600 hover:text-slate-900">+ Add more links, files or notes</summary>
                <form method="POST" action="{{ route('sites.sources.store', $site) }}" enctype="multipart/form-data" class="mt-2 bg-white border border-slate-200 rounded-xl p-3 space-y-2">
                    @csrf
                    <textarea name="links" rows="2" class="{{ $input }}" placeholder="Links, one per line"></textarea>
                    <textarea name="notes" rows="2" class="{{ $input }}" placeholder="Notes in your own words"></textarea>
                    <input type="file" name="files[]" multiple class="text-xs">
                    <button class="text-sm px-4 py-1.5 rounded-lg bg-slate-900 text-white">Add & re-analyse</button>
                </form>
            </details>
        </section>

        {{-- Fact ledger --}}
        <section id="facts">
            <h2 class="font-semibold mb-1">Fact ledger</h2>
            <p class="text-xs text-slate-500 mb-2">The only facts the website may use. Each is backed by a verbatim quote from a source, or by you.</p>
            <div class="bg-white border border-slate-200 rounded-xl divide-y divide-slate-100 max-h-[32rem] overflow-auto">
                @forelse ($facts as $f)
                    <div class="px-3 py-2 text-sm group">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <span class="text-[11px] uppercase tracking-wide text-slate-400">{{ str_replace('_', ' ', $f->key) }}</span>
                                <div class="{{ $f->status === 'rejected' ? 'line-through text-slate-400' : '' }}">{{ $f->value }}</div>
                                <div class="text-[11px] text-slate-400 truncate" title="{{ $f->quote }}">
                                    {{ $f->source?->label ?? 'You' }}@if($f->quote && $f->status !== 'owner') · “{{ \Illuminate\Support\Str::limit(trim(str_replace(['[not chosen by owner]', '[removed by owner]'], '', $f->quote)), 60) }}”@endif
                                    @if (str_contains((string) $f->quote, '[not chosen by owner]')) · you chose another value @endif
                                    @if ($f->status === 'rejected' && $f->source_id && !str_contains((string) $f->quote, '[not chosen by owner]') && !str_contains((string) $f->quote, '[removed by owner]')) · quote not found in source → discarded @endif
                                </div>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <span class="text-[11px] px-2 py-0.5 rounded-full {{ $factBadge[$f->status] ?? '' }}">{{ $f->status }}</span>
                                @if (in_array($f->status, ['verified', 'owner']))
                                    <form method="POST" action="{{ route('sites.facts.reject', [$site, $f]) }}">@csrf @method('DELETE')
                                        <button class="text-slate-300 hover:text-rose-600 text-xs" title="Remove this fact">✕</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="px-3 py-4 text-sm text-slate-400">No facts yet.</div>
                @endforelse
            </div>
            <form method="POST" action="{{ route('sites.facts.store', $site) }}" class="mt-2 flex gap-2">
                @csrf
                <select name="key" class="border border-slate-300 rounded-lg px-2 text-sm">
                    @foreach ($factKeys as $k) <option value="{{ $k }}">{{ str_replace('_', ' ', $k) }}</option> @endforeach
                </select>
                <input name="value" required class="{{ $input }}" placeholder="Add a fact yourself">
                <button class="{{ $btn }}">Add</button>
            </form>
        </section>

        {{-- Settings --}}
        <section>
            <h2 class="font-semibold mb-2">Settings</h2>
            <form method="POST" action="{{ route('sites.settings', $site) }}" class="bg-white border border-slate-200 rounded-xl p-3 space-y-2 text-sm">
                @csrf @method('PUT')
                <label class="flex items-center gap-2">Brand colour <input type="color" name="theme_color" value="{{ $site->theme_color }}"></label>
                <label class="block">Public address
                    <div class="flex items-center gap-1 mt-1"><span class="text-slate-400 text-xs">{{ url('/s') }}/</span><input name="slug" value="{{ $site->slug }}" class="{{ $input }}"></div>
                </label>
                <button class="{{ $btn }}">Save</button>
            </form>
            <form method="POST" action="{{ route('sites.destroy', $site) }}" class="mt-3" onsubmit="return confirm('Delete this website and all its data?')">
                @csrf @method('DELETE')
                <button class="text-xs text-rose-600 hover:underline">Delete website</button>
            </form>
        </section>
    </aside>
</div>

@if ($busy)
<script>
    // Poll while the pipeline runs, then reload to show results.
    (function poll() {
        setTimeout(async () => {
            try {
                const r = await fetch(@json(route('sites.status', $site)), {headers: {'Accept': 'application/json'}});
                const s = await r.json();
                document.getElementById('progress-msg').textContent = s.message || '';
                if (!s.busy) return location.reload();
            } catch (e) {}
            poll();
        }, 2000);
    })();
</script>
@endif
@endsection
