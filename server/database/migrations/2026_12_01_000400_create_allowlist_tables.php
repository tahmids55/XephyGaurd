<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Allowlist templates (docs/plan/allowlist.md Step 1, DECISIONS #40): named sets of allowed domains. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allowlist_templates', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 48)->unique();                    // file name in data/allowlists, e.g. python-docs
            $t->string('name', 96);
            $t->text('description')->nullable();
            $t->boolean('builtin')->default(false);              // created by the seed import
            $t->boolean('edited')->default(false);               // changed by staff: the seed import leaves it alone
            $t->timestamps();
        });

        Schema::create('allowlist_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('template_id')->constrained('allowlist_templates')->cascadeOnDelete();
            $t->string('value', 255);                            // normalized domain (subdomains match too)
            $t->string('kind', 8)->default('domain');            // domain only in v1
            $t->boolean('enabled')->default(true);
            $t->string('source', 16)->default('seed');           // seed | manual | import
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['template_id', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allowlist_entries');
        Schema::dropIfExists('allowlist_templates');
    }
};
