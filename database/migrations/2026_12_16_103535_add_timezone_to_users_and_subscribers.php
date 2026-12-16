<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * X-01 (audit §10b): per-user time zones, both optional IANA names.
 *
 *  - `users.timezone`: a nutritionist's clinic zone (dashboard settings).
 *  - `subscribers.timezone`: the nutritionist's override for one patient.
 *
 * Null keeps today's behaviour (SCHEDULE_TIMEZONE). See App\Support\ClinicDay::zoneFor().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone', 64)->nullable()->after('phone');
        });

        Schema::table('subscribers', function (Blueprint $table) {
            $table->string('timezone', 64)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
