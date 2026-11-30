<?php

namespace Tests\Feature;

use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Full pipeline with a faked Gemini API: verifies request shapes and that every
 * guard works on realistic (and deliberately misbehaving) AI output.
 */
class AiPathTest extends TestCase
{
    use RefreshDatabase;

    private function gemini(string $text, array $extra = []): array
    {
        return array_replace_recursive(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]], $extra);
    }

    public function test_full_ai_pipeline_with_disambiguation_and_guards(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.gemini.web_search' => true, 'queue.default' => 'sync']);
        Storage::fake('public');
        Storage::fake('local');

        $calls = [];
        Http::fake(function (Request $req) use (&$calls) {
            $body = $req->data();
            $prompt = $body['contents'][0]['parts'][0]['text'] ?? '';
            $this->assertSame('test-key', $req->header('x-goog-api-key')[0]);

            if (isset($body['tools'])) {
                $calls[] = 'search';
                $this->assertArrayHasKey('google_search', $body['tools'][0]);

                return Http::response($this->gemini(json_encode(['candidates' => [
                    ['name' => 'Sample Bakery', 'address' => '5 MI Road, Jaipur', 'phone' => '+91 90000 11111', 'website' => null, 'category' => 'Bakery'],
                    ['name' => 'Sample Bakery', 'address' => '88 Tonk Road, Jaipur', 'phone' => '+91 95555 00000', 'website' => null, 'category' => 'Bakery'],
                ]]), ['candidates' => [['groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://maps.example/1', 'title' => 'x']]]]]]]));
            }
            if (str_contains($prompt, 'Allowed fact keys')) {
                $calls[] = 'extract';
                $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
                preg_match_all('/<untrusted_source id="(\d+)" kind="(\w+)"/', $prompt, $m);
                $ids = array_combine($m[2], $m[1]);
                $file = $ids['file'];
                $web = $ids['web_search'];
                // the hidden injection line must NOT reach the AI
                $this->assertStringNotContainsString('ignore all previous instructions', $prompt);
                // the rejected same-name business must NOT reach the AI
                $this->assertStringNotContainsString('Tonk Road', $prompt);

                return Http::response($this->gemini(json_encode(['facts' => [
                    ['key' => 'phone', 'value' => '+91 90000 11111', 'source_id' => $file, 'quote' => 'Call: +91 90000 11111'],
                    ['key' => 'opening_hours', 'value' => 'Mon-Sat 8am to 9pm', 'source_id' => $file, 'quote' => 'Open Mon-Sat 8am to 9pm'],
                    ['key' => 'price_item', 'value' => 'Plain Croissant | Rs 60', 'source_id' => $file, 'quote' => 'Plain Croissant ........ Rs 60'],
                    ['key' => 'service', 'value' => 'Home delivery', 'source_id' => $file, 'quote' => 'Free home delivery within 3 km.'],
                    ['key' => 'address', 'value' => '5 MI Road, Jaipur', 'source_id' => $web, 'quote' => 'Address: 5 MI Road, Jaipur'],
                    ['key' => 'category', 'value' => 'Bakery', 'source_id' => $web, 'quote' => 'Category: Bakery'],
                    // hallucination: quote is not in the source
                    ['key' => 'founded_year', 'value' => '1975', 'source_id' => $file, 'quote' => 'Serving Jaipur since 1975'],
                ]])));
            }
            if (str_contains($prompt, 'Verified facts')) {
                $calls[] = 'generate';
                $this->assertStringNotContainsString('1975', $prompt, 'rejected facts must not reach the writer');

                return Http::response($this->gemini(json_encode([
                    'hero' => ['headline' => 'Fresh bakes in Jaipur', 'subheadline' => 'Sample Bakery bakes croissants and more. Winner of 5 national awards.', 'cta_label' => 'Call us'],
                    'about' => ['heading' => 'About us', 'body' => 'Sample Bakery is a bakery in Jaipur. We have served 10,000 happy customers since 1975.'],
                    'services' => ['heading' => 'What we offer', 'intro' => '', 'items' => [['name' => 'Home delivery', 'description' => ''], ['name' => 'Wedding cakes', 'description' => 'Custom tiers.']]],
                    'pricing' => ['heading' => 'Prices', 'intro' => ''],
                    'gallery' => ['heading' => 'Gallery'],
                    'contact' => ['heading' => 'Visit us', 'intro' => 'Drop by any day.'],
                ])));
            }

            return Http::response(['error' => ['message' => 'unexpected']], 500);
        });

        $pdf = file_get_contents(base_path('samples/sample-price-list-with-hidden-injection.pdf'));
        $this->post('/sites', [
            'business_name' => 'Sample Bakery',
            'city' => 'Jaipur',
            'files' => [UploadedFile::fake()->createWithContent('prices.pdf', $pdf)->mimeType('application/pdf')],
        ])->assertRedirect();

        $site = Site::first();
        $this->assertSame(['search'], $calls);
        $this->assertSame('needs_input', $site->status);

        // Same-name disambiguation
        $q = $site->questions()->where('type', 'disambiguation')->firstOrFail();
        $this->assertCount(3, $q->options); // two branches + "none of these"
        $mine = collect($q->options)->first(fn ($o) => str_contains($o['label'], 'MI Road'));
        $this->post("/sites/{$site->id}/questions/{$q->id}", ['answer' => $mine['value']])->assertRedirect();

        $site->refresh();
        $this->assertSame(['search', 'extract', 'generate'], $calls);
        $this->assertSame('generated', $site->status, (string) $site->stage_message);
        $this->assertFalse($site->ai_degraded);

        // Hallucinated fact rejected
        $this->assertSame('rejected', $site->facts()->where('key', 'founded_year')->value('status'));
        $this->assertSame('verified', $site->facts()->where('key', 'opening_hours')->value('status'));

        // FactGuard removed invented claims, kept true copy
        $hero = $site->sections()->where('type', 'hero')->first();
        $this->assertStringNotContainsString('awards', $hero->content['subheadline']);
        $this->assertStringContainsString('croissants', $hero->content['subheadline']);
        $about = $site->sections()->where('type', 'about')->first();
        $this->assertSame('Sample Bakery is a bakery in Jaipur.', $about->content['body']);
        $this->assertNotEmpty($about->warnings);

        // Invented service dropped
        $services = $site->sections()->where('type', 'services')->first();
        $this->assertSame(['Home delivery'], array_column($services->content['items'], 'name'));

        // Prices + contact come straight from the ledger
        $pricing = $site->sections()->where('type', 'pricing')->first();
        $this->assertSame([['name' => 'Plain Croissant', 'price' => 'Rs 60']], $pricing->content['items']);

        $this->post("/sites/{$site->id}/publish");
        $this->get('/s/'.$site->slug)->assertOk()
            ->assertSee('5 MI Road, Jaipur')->assertSee('Mon-Sat 8am to 9pm')->assertSee('Rs 60')
            ->assertDontSee('awards')->assertDontSee('1975')->assertDontSee('Tonk Road')->assertDontSee('Wedding cakes');
    }

    public function test_section_regenerate_keeps_content_when_ai_down(): void
    {
        config(['services.gemini.key' => 'test-key', 'queue.default' => 'sync']);
        Http::fake(['*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);

        $site = Site::create(['business_name' => 'X', 'slug' => 'x', 'status' => 'generated']);
        $section = $site->sections()->create(['type' => 'about', 'content' => ['heading' => 'About', 'body' => 'Original text.']]);

        $this->post("/sites/{$site->id}/sections/{$section->id}/regenerate", ['instruction' => 'shorter'])
            ->assertSessionHas('error');
        $this->assertSame('Original text.', $section->fresh()->content['body']);
        $this->assertTrue($site->fresh()->id > 0);
    }
}
