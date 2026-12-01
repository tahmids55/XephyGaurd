<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // LMS P5: the teacher's live grid sums pastes and flags per attempt every few seconds. Counting them here,
    // once per stored batch, keeps that query off the JSON columns.
    public function up(): void
    {
        Schema::table('lms_attempt_events', function (Blueprint $t) {
            $t->unsignedSmallInteger('paste_count')->default(0)->after('flags');
            $t->unsignedSmallInteger('flag_count')->default(0)->after('paste_count');
        });
        DB::table('lms_attempt_events')->orderBy('id')->select(['id', 'batch', 'flags'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $batch = json_decode((string) $row->batch, true);
                    $flags = json_decode((string) $row->flags, true);
                    DB::table('lms_attempt_events')->where('id', $row->id)->update([
                        'paste_count' => is_array($batch['pastes'] ?? null) ? count($batch['pastes']) : 0,
                        'flag_count' => is_array($flags) ? count($flags) : 0,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('lms_attempt_events', function (Blueprint $t) {
            $t->dropColumn(['paste_count', 'flag_count']);
        });
    }
};
