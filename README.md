# AI Builds My Website

A business owner shares whatever they have — name and city, social links, a Google Business link, a brochure PDF, a price list, photos — and the app turns it into a ready-to-publish website. They can edit it, regenerate any section, and publish it to a public URL. Everything is stored in MySQL.

**Golden rule: never invent facts.** Every claim on the website comes from a *fact ledger*. Each fact is backed by a verbatim quote that PHP has checked against its source, or it was typed by the owner. When the app isn't sure, it asks.

Built with Laravel 13, MySQL/MariaDB, Blade + Tailwind and Google Gemini (free tier).

---

## How it works

```
 Owner input ──► 1. INGEST ──────────► 2. RESEARCH ──────► 3. ANALYSE ─────────────► 4. GENERATE ──► Edit / Regenerate ──► Publish
 (links, files,   read PDFs, DOCX,      Gemini + Google     AI proposes facts + quotes   AI writes prose     per-section edit,      frozen snapshot
  notes, GBP)     images (OCR), pages   Search grounding    PHP verifies each quote      only; hard facts    regenerate with an     served at /s/{slug}
                  injection guard       ≥1 match? ASK       conflicts? ASK               from the ledger;    instruction, hide/show
                  login walls? ASK                          missing essentials? ASK      FactGuard checks
```

The pipeline runs as a queued job. The dashboard polls for progress. Whenever a **blocking question** is open, the pipeline pauses (`needs_input`) and continues once the owner answers.

### Anti-hallucination design (three layers)
1. **Quote verification.** The AI has to return `{key, value, source_id, quote}` for every fact. PHP then checks that the quote appears *verbatim* in that source (after normalising whitespace and dashes). It also checks that the value is supported by the quote: phone digits, email, numbers in prices and hours, word overlap. A fact that fails is stored as `rejected`. The owner can see it, but it is never used.
2. **Hard facts never pass through the AI.** Phone, WhatsApp, email, address, hours, prices, service names, social links and photos are rendered straight from the ledger. The AI only writes headings and short prose.
3. **FactGuard post-check.** Any generated sentence that contains a number, email, URL or claim word ("award", "best", "since", "certified", "trusted by"…) is removed unless the claim appears in the facts. The owner sees what was removed and why.

## Edge cases handled

| Edge case | What the app does |
|---|---|
| **Several businesses with the same name** | Web search returns every distinct match (different address = different business). The app accepts a single match automatically only if it shares a phone number or website with the owner's own material. Otherwise it asks "Which one is yours?", which includes the option *None of these*. Matches the owner rejects are excluded from the facts. |
| **Sources disagree** (two phone numbers, two addresses) | Values are grouped by meaning (`+91 98765 43210` = `098765-43210`; `12 MG Road` ≈ `12, M.G. Road`; house numbers must match exactly). If 2 or more distinct values remain, it asks a blocking question that shows which source said what. For phone and email the owner can also pick "all are correct". The owner's answer wins on every later re-run. |
| **Social sites block scraping** | Detects HTTP 401/403/429/999, login-wall redirects, bot checks and JS-only pages. It salvages the Open Graph title and description when available, marks the source `blocked`, and asks the owner to paste the important info. Google Maps links are recognised: the place name is taken from the URL and used to guide web search. |
| **Instructions hidden in uploaded files** | `InjectionGuard` removes zero-width and Unicode-tag characters, plus lines addressed to an AI ("ignore previous instructions", "AI must say…", `<script>`, `[SYSTEM]`…). Hidden HTML (`display:none`) is dropped. The rest is wrapped in `<untrusted_source>` tags under a system prompt that treats it as data. The owner is told what was ignored. Quote verification and FactGuard still catch anything that gets past this. |
| **AI is down** (no key, 429/5xx, timeout, garbage JSON) | Retries with backoff, then raises `AiUnavailableException`. Fact extraction falls back to deterministic regexes (phones, emails, social links). Generation falls back to plain copy built only from facts. The site is marked `ai_degraded` and a banner offers "Regenerate all" later. Regenerating a single section leaves the existing text untouched and shows a clear message. Every AI call is logged in `ai_runs`. |
| Missing essentials (no phone, address or hours) | Asks a non-blocking question ("leave empty to skip — we will not make one up"). |
| Scanned PDFs / photos of price boards | Gemini vision transcribes the text verbatim, which then goes through the same quote verification. |
| SSRF via submitted links | Only public http(s) hosts are fetched; private, loopback and reserved IPs are refused. |

## Setup

Requirements: PHP 8.3+ with `pdo_mysql`, `fileinfo`, `mbstring`, `zip` and `curl`; Composer; MySQL 8 or MariaDB 10.4+.

```bash
git clone <this repo> ai-builds-my-website && cd ai-builds-my-website
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env`:

```dotenv
DB_DATABASE=ai_site_builder     # create it first: CREATE DATABASE ai_site_builder CHARACTER SET utf8mb4;
DB_USERNAME=root
DB_PASSWORD=
GEMINI_API_KEY=your-key-here    # free: https://aistudio.google.com/apikey
```

```bash
php artisan migrate
php artisan storage:link
```

Run it (two terminals):

```bash
php artisan serve          # http://localhost:8000
php artisan queue:work     # runs the AI pipeline in the background
```

> Prefer one process? Set `QUEUE_CONNECTION=sync` in `.env`. Each submit will then block until the pipeline finishes, usually 20–60 s.

Tests (they use in-memory SQLite and run the whole flow with the AI switched off):

```bash
php artisan test
```

### Configuration

| Variable | Default | Purpose |
|---|---|---|
| `GEMINI_API_KEY` | — | Required for AI. Without it the app still works in degraded mode. |
| `GEMINI_MODEL` | `gemini-2.5-flash` | Any Gemini model that supports JSON mode and Google Search grounding. |
| `GEMINI_TIMEOUT` | `60` | Seconds per AI call. |
| `WEB_SEARCH_ENABLED` | `true` | Turn off live web search. |

### Try the edge cases quickly
`samples/` has two files for demos. `sample-price-list-with-hidden-injection.pdf` contains an invisible white-text prompt injection. `sample-notes-conflicting-phone.txt` gives a different phone number. Upload both: the app flags the injection and asks which phone number is correct.

### Troubleshooting
- **`cURL error 60: SSL certificate problem`** (common with PHP on Windows): set `curl.cainfo` and `openssl.cafile` in `php.ini` to a CA bundle, e.g. `C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt`.
- **Gemini `HTTP 404 model not found`**: Google retires models over time. Set `GEMINI_MODEL` to the current Flash model listed in AI Studio.
- **The progress spinner never finishes**: the queue worker isn't running. Start `php artisan queue:work`, or use `QUEUE_CONNECTION=sync`.

## Project map

```
app/Services/Ai/GeminiClient.php          REST client: JSON mode, vision, Google Search grounding, retries, logging
app/Services/Ingest/LinkFetcher.php       fetch pages, detect login walls/bot blocks, OG + JSON-LD, SSRF guard
app/Services/Ingest/FileExtractor.php     PDF / DOCX / TXT / CSV / images (OCR)
app/Services/Safety/InjectionGuard.php    hidden-instruction detection and stripping
app/Services/Safety/FactGuard.php         post-check of AI copy against the fact ledger
app/Services/Pipeline/WebResearcher.php   web search + same-name disambiguation
app/Services/Pipeline/FactExtractor.php   AI fact proposals + verbatim-quote verification
app/Services/Pipeline/ConflictDetector.php disagreement + missing-essentials questions
app/Services/Pipeline/SiteGenerator.php   sections, per-section regenerate, no-AI fallback
app/Services/Pipeline/Pipeline.php        orchestration + applying owner answers
app/Jobs/RunPipelineStage.php             queued stage runner with graceful failure
resources/views/sites/show.blade.php      dashboard: questions, editor, sources, fact ledger
resources/views/public/site.blade.php     the published website template
```

### Database tables
`sites` (project, status, published snapshot) · `sources` (every input and search result, with extracted text and injection flags) · `facts` (the ledger with provenance and status) · `questions` (everything we asked and the answers) · `sections` (editable website content) · `ai_runs` (audit log of AI calls).

See **[DECISIONS.md](DECISIONS.md)** for the trade-offs, what was cut, and what comes next.
