@php
    $sections = collect($data['sections'] ?? []);
    $get = fn ($type) => optional($sections->firstWhere('type', $type))['content'] ?? null;
    $hero = $get('hero');
    $contact = $get('contact');
    $color = $data['theme_color'] ?? '#0f766e';
    $phone = $contact['phones'][0] ?? null;
    $wa = $contact['whatsapp'][0] ?? null;
    $tel = fn ($p) => 'tel:'.preg_replace('/[^\d+]/', '', $p);
    $waLink = fn ($p) => 'https://wa.me/'.preg_replace('/\D/', '', strlen(preg_replace('/\D/', '', $p)) === 10 ? '91'.$p : $p);
    $navLabels = ['about' => 'About', 'services' => 'Services', 'pricing' => 'Prices', 'gallery' => 'Gallery', 'contact' => 'Contact'];
    $description = $hero['subheadline'] ?? ($data['business_name'].($data['city'] ? ' — '.$data['city'] : ''));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $data['business_name'] }}{{ $data['city'] ? ' · '.$data['city'] : '' }}</title>
    <meta name="description" content="{{ $description }}">
    <meta property="og:title" content="{{ $data['business_name'] }}">
    <meta property="og:description" content="{{ $description }}">
    @if ($preview) <meta name="robots" content="noindex"> @endif
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --brand: {{ $color }}; --ink: #0f172a; --muted: #64748b; --line: #e2e8f0; --bg: #f8fafc; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Inter, system-ui, -apple-system, sans-serif; color: var(--ink); background: #fff; line-height: 1.6; }
        a { color: inherit; }
        .wrap { max-width: 1080px; margin: 0 auto; padding: 0 20px; }
        .preview-bar { background: #fef3c7; color: #92400e; text-align: center; font-size: 13px; padding: 6px; }
        nav { position: sticky; top: 0; z-index: 10; background: rgba(255,255,255,.92); backdrop-filter: blur(8px); border-bottom: 1px solid var(--line); }
        nav .wrap { display: flex; align-items: center; justify-content: space-between; height: 60px; gap: 16px; }
        .logo { font-weight: 800; font-size: 18px; text-decoration: none; letter-spacing: -.02em; }
        .logo span { color: var(--brand); }
        .links { display: flex; gap: 22px; font-size: 14px; }
        .links a { text-decoration: none; color: var(--muted); }
        .links a:hover { color: var(--ink); }
        .btn { display: inline-flex; align-items: center; gap: 8px; background: var(--brand); color: #fff; padding: 12px 22px; border-radius: 999px; text-decoration: none; font-weight: 600; font-size: 15px; border: 0; }
        .btn.ghost { background: rgba(255,255,255,.15); border: 1px solid rgba(255,255,255,.5); }
        .btn.sm { padding: 8px 16px; font-size: 14px; }
        .hero { position: relative; color: #fff; padding: 110px 0 100px; overflow: hidden;
                background: linear-gradient(135deg, var(--brand), color-mix(in srgb, var(--brand) 55%, #000)); }
        .hero.has-img { background-size: cover; background-position: center; }
        .hero.has-img::before { content: ""; position: absolute; inset: 0; background: linear-gradient(90deg, rgba(0,0,0,.72), rgba(0,0,0,.35)); }
        .hero .wrap { position: relative; }
        .eyebrow { text-transform: uppercase; letter-spacing: .14em; font-size: 12px; opacity: .85; font-weight: 600; }
        .hero h1 { font-size: clamp(34px, 6vw, 60px); line-height: 1.05; margin: 12px 0 16px; letter-spacing: -.03em; max-width: 760px; }
        .hero p { font-size: 19px; opacity: .92; max-width: 620px; margin: 0 0 30px; }
        .hero .ctas { display: flex; gap: 12px; flex-wrap: wrap; }
        section.block { padding: 80px 0; }
        section.alt { background: var(--bg); }
        h2 { font-size: clamp(26px, 3.5vw, 36px); letter-spacing: -.02em; margin: 0 0 12px; }
        .lead { color: var(--muted); font-size: 17px; max-width: 680px; margin: 0 0 36px; }
        .about-body { font-size: 18px; color: #334155; max-width: 760px; }
        .grid { display: grid; gap: 18px; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 22px; }
        .card h3 { margin: 0 0 6px; font-size: 17px; }
        .card p { margin: 0; color: var(--muted); font-size: 15px; }
        .card .dot { width: 34px; height: 34px; border-radius: 10px; background: color-mix(in srgb, var(--brand) 14%, #fff); color: var(--brand); display: grid; place-items: center; font-weight: 700; margin-bottom: 12px; }
        .prices { background: #fff; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; max-width: 760px; }
        .price-row { display: flex; justify-content: space-between; gap: 16px; padding: 14px 22px; border-bottom: 1px dashed var(--line); }
        .price-row:last-child { border-bottom: 0; }
        .price-row b { color: var(--brand); white-space: nowrap; }
        .gallery { display: grid; gap: 12px; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); }
        .gallery img { width: 100%; aspect-ratio: 4/3; object-fit: cover; border-radius: 14px; display: block; }
        .contact-grid { display: grid; gap: 28px; grid-template-columns: 1fr 1fr; align-items: start; }
        .info { display: grid; gap: 14px; }
        .info-row { display: flex; gap: 14px; align-items: flex-start; }
        .info-row .ic { width: 40px; height: 40px; flex: none; border-radius: 12px; background: color-mix(in srgb, var(--brand) 12%, #fff); display: grid; place-items: center; }
        .info-row small { display: block; color: var(--muted); font-size: 12px; text-transform: uppercase; letter-spacing: .08em; }
        .map { width: 100%; height: 320px; border: 0; border-radius: 16px; background: var(--bg); }
        .socials { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 6px; }
        .socials a { font-size: 13px; border: 1px solid var(--line); padding: 6px 12px; border-radius: 999px; text-decoration: none; }
        footer { border-top: 1px solid var(--line); padding: 28px 0; color: var(--muted); font-size: 13px; }
        footer .wrap { display: flex; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
        .fab { position: fixed; right: 18px; bottom: 18px; z-index: 20; background: #25d366; color: #fff; width: 56px; height: 56px; border-radius: 50%; display: grid; place-items: center; box-shadow: 0 8px 24px rgba(0,0,0,.2); text-decoration: none; font-size: 26px; }
        @media (max-width: 760px) { .links { display: none; } .contact-grid { grid-template-columns: 1fr; } section.block { padding: 56px 0; } .hero { padding: 80px 0 70px; } }
    </style>
</head>
<body>
@if ($preview) <div class="preview-bar">Preview — this is how your site will look. Only published versions are public.</div> @endif

<nav>
    <div class="wrap">
        <a href="#top" class="logo">{{ $data['business_name'] }}<span>.</span></a>
        <div class="links">
            @foreach ($sections as $s)
                @isset($navLabels[$s['type']]) <a href="#{{ $s['type'] }}">{{ $navLabels[$s['type']] }}</a> @endisset
            @endforeach
        </div>
        @if ($phone) <a class="btn sm" href="{{ $tel($phone) }}">📞 Call</a> @endif
    </div>
</nav>

@foreach ($sections as $s)
    @php $c = $s['content']; @endphp

    @if ($s['type'] === 'hero')
        @php $heroImg = ($get('gallery')['images'] ?? [])[0] ?? null; @endphp
        <header id="top" class="hero {{ $heroImg ? 'has-img' : '' }}" @if($heroImg) style="background-image:url('{{ \Illuminate\Support\Facades\Storage::disk('public')->url($heroImg) }}')" @endif>
            <div class="wrap">
                <div class="eyebrow">{{ collect([$data['category'] ?? null, $data['city'] ?? null])->filter()->map(fn($x) => \Illuminate\Support\Str::title($x))->implode(' · ') }}</div>
                <h1>{{ $c['headline'] ?? $data['business_name'] }}</h1>
                @if (!empty($c['subheadline'])) <p>{{ $c['subheadline'] }}</p> @endif
                <div class="ctas">
                    @if ($phone) <a class="btn" style="background:#fff;color:var(--brand)" href="{{ $tel($phone) }}">{{ $c['cta_label'] ?? 'Call us' }}</a>
                    @elseif ($contact) <a class="btn" style="background:#fff;color:var(--brand)" href="#contact">{{ $c['cta_label'] ?? 'Get in touch' }}</a> @endif
                    @if ($wa) <a class="btn ghost" href="{{ $waLink($wa) }}" target="_blank" rel="noopener">WhatsApp</a> @endif
                    @if (!empty($contact['address'])) <a class="btn ghost" href="#contact">Find us</a> @endif
                </div>
            </div>
        </header>

    @elseif ($s['type'] === 'about')
        <section id="about" class="block">
            <div class="wrap">
                <h2>{{ $c['heading'] }}</h2>
                <p class="about-body">{{ $c['body'] }}</p>
            </div>
        </section>

    @elseif ($s['type'] === 'services')
        <section id="services" class="block alt">
            <div class="wrap">
                <h2>{{ $c['heading'] }}</h2>
                @if (!empty($c['intro'])) <p class="lead">{{ $c['intro'] }}</p> @else <div style="height:20px"></div> @endif
                <div class="grid">
                    @foreach ($c['items'] ?? [] as $i => $it)
                        <div class="card">
                            <div class="dot">{{ mb_strtoupper(mb_substr($it['name'], 0, 1)) }}</div>
                            <h3>{{ $it['name'] }}</h3>
                            @if (!empty($it['description'])) <p>{{ $it['description'] }}</p> @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

    @elseif ($s['type'] === 'pricing')
        <section id="pricing" class="block">
            <div class="wrap">
                <h2>{{ $c['heading'] }}</h2>
                @if (!empty($c['intro'])) <p class="lead">{{ $c['intro'] }}</p> @else <div style="height:20px"></div> @endif
                <div class="prices">
                    @foreach ($c['items'] ?? [] as $it)
                        <div class="price-row"><span>{{ $it['name'] }}</span><b>{{ $it['price'] }}</b></div>
                    @endforeach
                </div>
            </div>
        </section>

    @elseif ($s['type'] === 'gallery')
        <section id="gallery" class="block alt">
            <div class="wrap">
                <h2>{{ $c['heading'] }}</h2>
                <div style="height:20px"></div>
                <div class="gallery">
                    @foreach ($c['images'] ?? [] as $img)
                        <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($img) }}" alt="{{ $data['business_name'] }}" loading="lazy">
                    @endforeach
                </div>
            </div>
        </section>

    @elseif ($s['type'] === 'contact')
        <section id="contact" class="block">
            <div class="wrap">
                <h2>{{ $c['heading'] }}</h2>
                @if (!empty($c['intro'])) <p class="lead">{{ $c['intro'] }}</p> @else <div style="height:20px"></div> @endif
                <div class="contact-grid">
                    <div class="info">
                        @foreach ($c['phones'] ?? [] as $p)
                            <div class="info-row"><div class="ic">📞</div><div><small>Phone</small><a href="{{ $tel($p) }}">{{ $p }}</a></div></div>
                        @endforeach
                        @foreach ($c['whatsapp'] ?? [] as $p)
                            <div class="info-row"><div class="ic">💬</div><div><small>WhatsApp</small><a href="{{ $waLink($p) }}" target="_blank" rel="noopener">{{ $p }}</a></div></div>
                        @endforeach
                        @foreach ($c['emails'] ?? [] as $e)
                            <div class="info-row"><div class="ic">✉️</div><div><small>Email</small><a href="mailto:{{ $e }}">{{ $e }}</a></div></div>
                        @endforeach
                        @if (!empty($c['address']))
                            <div class="info-row"><div class="ic">📍</div><div><small>Address</small>{{ $c['address'] }}</div></div>
                        @endif
                        @if (!empty($c['hours']))
                            <div class="info-row"><div class="ic">🕒</div><div><small>Opening hours</small>@foreach ($c['hours'] as $h)<div>{{ $h }}</div>@endforeach</div></div>
                        @endif
                        @if (!empty($c['website']))
                            <div class="info-row"><div class="ic">🌐</div><div><small>Website</small><a href="{{ preg_match('#^https?://#', $c['website']) ? $c['website'] : 'https://'.$c['website'] }}" rel="noopener" target="_blank">{{ $c['website'] }}</a></div></div>
                        @endif
                        @if (!empty($c['socials']))
                            <div class="socials">
                                @foreach ($c['socials'] as $u)
                                    <a href="{{ $u }}" target="_blank" rel="noopener">{{ \Illuminate\Support\Str::of(parse_url($u, PHP_URL_HOST))->replace('www.', '')->before('.')->title() }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    @if (!empty($c['address']))
                        <iframe class="map" loading="lazy" referrerpolicy="no-referrer-when-downgrade"
                                src="https://www.google.com/maps?q={{ urlencode($data['business_name'].', '.$c['address']) }}&output=embed"></iframe>
                    @endif
                </div>
            </div>
        </section>
    @endif
@endforeach

<footer>
    <div class="wrap">
        <span>© {{ now()->year }} {{ $data['business_name'] }}{{ $data['city'] ? ', '.$data['city'] : '' }}</span>
        <span>Built with AI Builds My Website</span>
    </div>
</footer>

@if ($wa) <a class="fab" href="{{ $waLink($wa) }}" target="_blank" rel="noopener" aria-label="WhatsApp">💬</a> @endif
</body>
</html>
