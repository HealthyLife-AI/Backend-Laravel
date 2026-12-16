<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-06: when `reports:backup` last sent this report's file off-site. Null = not yet backed up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_reports', function (Blueprint $table) {
            $table->timestamp('backed_up_at')->nullable()->after('purged_at');
        });
    }

    public function down(): void
    {
        Schema::table('patient_reports', function (Blueprint $table) {
            $table->dropColumn('backed_up_at');
        });
    }
};
