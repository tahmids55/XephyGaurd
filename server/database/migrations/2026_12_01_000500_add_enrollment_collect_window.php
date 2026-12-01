<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Enrollment credential collect window + burn on first mTLS auth (BUG-22). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $t) {
            $t->timestamp('collected_at')->nullable()->after('issued_token');
        });

        Schema::table('agents', function (Blueprint $t) {
            $t->timestamp('credentials_confirmed_at')->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $t) {
            $t->dropColumn('credentials_confirmed_at');
        });

        Schema::table('enrollments', function (Blueprint $t) {
            $t->dropColumn('collected_at');
        });
    }
};
