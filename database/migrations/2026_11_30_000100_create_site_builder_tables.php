<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per website project.
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('business_name');
            $table->string('city')->nullable();
            $table->string('slug')->unique();
            // draft -> ingesting -> needs_input -> ready -> generating -> generated -> published
            $table->string('status')->default('draft');
            $table->string('stage_message')->nullable();   // human-readable progress / error
            $table->string('theme_color', 7)->default('#0f766e');
            $table->string('chosen_candidate')->nullable(); // which same-name business the owner picked
            $table->boolean('ai_degraded')->default(false); // true when built with the no-AI fallback
            $table->json('published_snapshot')->nullable(); // frozen copy served at /s/{slug}
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        // Everything the owner gave us + everything we found. Raw evidence.
        Schema::create('sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // file | link | google_business | web_search | owner_note
            $table->string('kind');
            $table->string('label');                       // filename, URL or description
            $table->text('url')->nullable();
            $table->string('path')->nullable();            // storage path for uploads
            $table->string('mime')->nullable();
            // pending | ok | blocked | failed | skipped
            $table->string('status')->default('pending');
            $table->text('error')->nullable();
            $table->longText('extracted_text')->nullable();
            $table->boolean('injection_flagged')->default(false);
            $table->json('injection_matches')->nullable();
            $table->boolean('is_image')->default(false);
            $table->boolean('use_in_gallery')->default(true);
            $table->timestamps();
        });

        // The fact ledger: every claim the website may make, with provenance.
        Schema::create('facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
            $table->string('key');                         // phone, email, address, hours, service, price_item, ...
            $table->text('value');
            $table->text('quote')->nullable();             // verbatim evidence from the source
            // verified (quote found in source) | owner (typed by owner) | conflict | rejected
            $table->string('status')->default('verified');
            $table->timestamps();
            $table->index(['site_id', 'key']);
        });

        // Things we must ask the owner instead of guessing.
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // disambiguation | conflict | missing | blocked_source | injection
            $table->string('type');
            $table->string('fact_key')->nullable();
            $table->text('prompt');
            $table->json('options')->nullable();
            $table->boolean('blocking')->default(true);
            $table->text('answer')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });

        // Generated website sections (editable).
        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('type');                        // hero, about, services, pricing, gallery, contact
            $table->unsignedInteger('position')->default(0);
            $table->boolean('visible')->default(true);
            $table->json('content');
            $table->boolean('edited_by_owner')->default(false);
            $table->json('warnings')->nullable();          // e.g. stripped unverified numbers
            $table->timestamps();
        });

        // Audit trail of AI calls (useful for debugging and for "AI is down" diagnostics).
        Schema::create('ai_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose');
            $table->boolean('success');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_runs');
        Schema::dropIfExists('sections');
        Schema::dropIfExists('questions');
        Schema::dropIfExists('facts');
        Schema::dropIfExists('sources');
        Schema::dropIfExists('sites');
    }
};
