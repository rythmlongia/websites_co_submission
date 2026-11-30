@php
    $map = [
        'draft' => ['Draft', 'bg-slate-100 text-slate-600'],
        'ingesting' => ['Working…', 'bg-sky-100 text-sky-700'],
        'generating' => ['Writing…', 'bg-sky-100 text-sky-700'],
        'needs_input' => ['Needs your input', 'bg-amber-100 text-amber-800'],
        'generated' => ['Ready to publish', 'bg-violet-100 text-violet-700'],
        'published' => ['Live', 'bg-emerald-100 text-emerald-700'],
        'error' => ['Error', 'bg-rose-100 text-rose-700'],
    ];
    [$label, $cls] = $map[$status] ?? [$status, 'bg-slate-100'];
@endphp
<span class="text-xs font-medium px-2.5 py-1 rounded-full whitespace-nowrap {{ $cls }}">{{ $label }}</span>
