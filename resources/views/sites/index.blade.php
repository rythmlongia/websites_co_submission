@extends('layouts.app')
@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-bold">Your websites</h1>
        <p class="text-slate-500 text-sm">Give us what you have — a name, links, a price list, photos. We build the site and ask you whenever we're not sure.</p>
    </div>
    @if ($sites->isEmpty())
        <div class="bg-white border border-dashed border-slate-300 rounded-xl p-10 text-center">
            <p class="text-slate-500 mb-4">No websites yet.</p>
            <a href="{{ route('sites.create') }}" class="bg-slate-900 text-white px-5 py-2.5 rounded-lg">Build my first website</a>
        </div>
    @else
        <div class="grid gap-3">
            @foreach ($sites as $s)
                <a href="{{ route('sites.show', $s) }}" class="bg-white border border-slate-200 rounded-xl p-4 flex items-center justify-between hover:border-slate-400">
                    <div>
                        <div class="font-semibold">{{ $s->business_name }} <span class="text-slate-400 font-normal">{{ $s->city }}</span></div>
                        <div class="text-xs text-slate-500 mt-1">{{ $s->stage_message }}</div>
                    </div>
                    @include('sites.partials.status', ['status' => $s->status])
                </a>
            @endforeach
        </div>
    @endif
@endsection
