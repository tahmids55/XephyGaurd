<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // LMS P4: what the server found when it replayed a batch (seq gap, hash mismatch, bulk insert, ...).
    // Kept apart from `batch`, which holds only what the browser sent.
    public function up(): void
    {
        Schema::table('lms_attempt_events', function (Blueprint $t) {
            $t->json('flags')->nullable()->after('hash_ok');
        });
    }

    public function down(): void
    {
        Schema::table('lms_attempt_events', function (Blueprint $t) {
            $t->dropColumn('flags');
        });
    }
};
