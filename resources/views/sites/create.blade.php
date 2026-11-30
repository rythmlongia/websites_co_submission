@extends('layouts.app')
@section('title', 'New website')
@section('content')
<div class="max-w-2xl mx-auto">
    <h1 class="text-2xl font-bold mb-1">Tell us about your business</h1>
    <p class="text-slate-500 text-sm mb-6">Share any mix of the below. We only put things on your website that we can find in what you give us (or on the web) — when we're unsure, we'll ask you.</p>

    <form method="POST" action="{{ route('sites.store') }}" enctype="multipart/form-data" class="bg-white border border-slate-200 rounded-xl p-6 space-y-5"
          onsubmit="this.querySelector('button[type=submit]').disabled=true; this.querySelector('button[type=submit]').innerText='Uploading…';">
        @csrf
        <div class="grid sm:grid-cols-2 gap-4">
            <label class="block">
                <span class="text-sm font-medium">Business name *</span>
                <input name="business_name" value="{{ old('business_name') }}" required class="mt-1 w-full border border-slate-300 rounded-lg px-3 py-2" placeholder="e.g. Sharma Sweets">
            </label>
            <label class="block">
                <span class="text-sm font-medium">City</span>
                <input name="city" value="{{ old('city') }}" class="mt-1 w-full border border-slate-300 rounded-lg px-3 py-2" placeholder="e.g. Jaipur">
            </label>
        </div>
        <label class="block">
            <span class="text-sm font-medium">Social media & website links</span>
            <textarea name="links" rows="3" class="mt-1 w-full border border-slate-300 rounded-lg px-3 py-2 text-sm" placeholder="One per line: Instagram, Facebook, existing website, Zomato/Justdial page…">{{ old('links') }}</textarea>
        </label>
        <label class="block">
            <span class="text-sm font-medium">Google Business / Google Maps link</span>
            <input name="google_business" value="{{ old('google_business') }}" class="mt-1 w-full border border-slate-300 rounded-lg px-3 py-2 text-sm" placeholder="https://maps.app.goo.gl/…">
        </label>
        <label class="block">
            <span class="text-sm font-medium">Files</span>
            <input type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.txt,.csv,.md,.docx" class="mt-1 block w-full text-sm file:mr-3 file:px-4 file:py-2 file:rounded-lg file:border-0 file:bg-slate-100">
            <span class="text-xs text-slate-500">Brochure PDF, price list, menu, photos of your shop or products. Max 12 files, 10&nbsp;MB each.</span>
        </label>
        <label class="block">
            <span class="text-sm font-medium">Anything else? (optional)</span>
            <textarea name="notes" rows="3" class="mt-1 w-full border border-slate-300 rounded-lg px-3 py-2 text-sm" placeholder="Phone, timings, what makes you special… in your own words.">{{ old('notes') }}</textarea>
        </label>
        <button type="submit" class="w-full bg-slate-900 text-white py-3 rounded-lg font-medium hover:bg-slate-700">Build my website →</button>
    </form>
</div>
@endsection
