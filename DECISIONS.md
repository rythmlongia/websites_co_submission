# Decisions

## Key choices

**1. A fact ledger sits between the sources and the website.**
The brief's golden rule is "never invent facts", so I made facts a database table rather than something buried in a prompt. The AI can *propose* a fact, but it is only accepted if PHP finds the AI's quote verbatim in the cited source and the value is supported by that quote. This turns "trust the model" into a check that can be tested (`tests/Unit/SafetyTest.php`). Rejected facts stay visible to the owner, so the system is transparent about what it threw away.

**2. Hard facts never go through the LLM's pen.**
Phone numbers, addresses, hours, prices and service names come straight from the ledger in the template. The AI writes only headings and prose. This removes the most damaging kind of hallucination (a wrong phone number or price) by design rather than by prompt. Prose is then post-checked by `FactGuard`. It is deliberately strict: it would rather drop a harmless sentence like "we do our best" than let "award-winning since 1985" through.

**3. Ask, don't guess, and only block when it matters.**
Questions come in two kinds. *Blocking* questions are for the business's identity (which same-name business) and for contradictions in single-valued facts (two phones, two addresses). *Non-blocking* questions are for missing info, blocked social pages and injection notices. The pipeline pauses only on blocking questions. Owner answers are stored as `owner` facts and survive every re-run.

**4. Same-name disambiguation uses evidence, not similarity.**
A single web match is accepted automatically only if it shares a phone number or website domain with what the owner gave us. Otherwise the owner confirms it. Having the same name in the same city is not proof.

**5. Gemini with Google Search grounding for web search.**
One free key covers extraction, vision OCR (photos of price boards, scanned PDFs) and live web search. I didn't need a separate search API or a scraper farm. Grounding can't be combined with JSON mode, so the search step parses JSON leniently and stores each candidate as its own source.

**6. Graceful degradation at every AI touchpoint.**
All AI failures become one exception type. Each caller has a fallback: regex extraction for phones, emails and links; template copy from facts; images kept for the gallery even without OCR. Single-section regeneration leaves existing content alone. The owner always ends up with something honest they can publish, plus a banner explaining what happened.

**7. Defence in depth against prompt injection.**
There is no single silver bullet, so there are layers: strip invisible characters and hidden HTML, remove instruction-like lines (and show them to the owner), wrap content in `<untrusted_source>` tags, constrain output to a JSON schema, verify quotes and run FactGuard. Even if an injected line gets through, it can't add an unsupported claim.

**8. A published version is a frozen snapshot.**
Publishing copies the visible sections into `sites.published_snapshot`. The owner can keep editing without changing the live site until they click "Update live site".

**9. A plain Laravel stack.**
Blade with Tailwind from a CDN, so there is no Node build step. There is one queued job class with idempotent stages, and the dashboard polls for progress. Setup is quick and there are few moving parts.

## What I cut

- **Authentication and multi-tenancy.** It's a single-operator tool. Anyone with the URL can edit a site. This is the first thing to add (Laravel Breeze, with sites scoped to users).
- **Google Places API.** Maps pages can't be scraped, and the Places API needs a billed key. I extract the place name from the URL and rely on grounded search instead.
- **Per-fact provenance on the public site** (for example hover to see the source). It's only shown in the dashboard.
- **Multiple themes and layouts.** There is one responsive template with a brand colour picker.
- **Section reordering, adding custom sections, rich text.** Editing is limited to plain fields.
- **Image processing** (resizing, compression, choosing the best hero shot). The first gallery photo becomes the hero image.
- **Custom domains, SEO sitemap, analytics.**
- **Translation and non-English sites.** The extraction prompts expect English or Hinglish content.

## What's next

1. Auth plus per-user sites, and rate limiting on the AI endpoints.
2. Version history for sections, so owners can roll back a regeneration.
3. Places API (when a key is present) for authoritative hours, address and photos, treated as one more source in the ledger.
4. Show confidence and freshness: when sources are old (for example a 2019 PDF against a 2026 listing), suggest the newer one in conflict questions.
5. Better copy: an "owner voice" sample, multiple tone presets, and multilingual output (Hindi and other regional languages).
6. A small evaluation set of real businesses with known facts, run in CI to measure extraction precision and hallucination rate whenever prompts change.
7. Theme gallery, custom domains with automatic TLS, and a sitemap and schema.org `LocalBusiness` JSON-LD generated from the ledger.
