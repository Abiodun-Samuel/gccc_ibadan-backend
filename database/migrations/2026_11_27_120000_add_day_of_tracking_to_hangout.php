<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More for the day of the hangout, recorded by admins: when each adult and
 * child collected their meal (`served_at`), when an adult's pledge came in
 * (`support_received_at`), and the time each paintball group plays
 * (`plays_at`, shown to its players).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hangout_registrations', function (Blueprint $table) {
            $table->timestamp('served_at')->nullable()->after('played_at');
            $table->timestamp('support_received_at')->nullable()->after('support_amount');
        });

        Schema::table('hangout_registration_children', function (Blueprint $table) {
            $table->timestamp('served_at')->nullable()->after('played_at');
        });

        Schema::table('hangout_paintball_groups', function (Blueprint $table) {
            $table->time('plays_at')->nullable()->after('motto');
        });
    }

    public function down(): void
    {
        Schema::table('hangout_paintball_groups', function (Blueprint $table) {
            $table->dropColumn('plays_at');
        });

        Schema::table('hangout_registration_children', function (Blueprint $table) {
            $table->dropColumn('served_at');
        });

        Schema::table('hangout_registrations', function (Blueprint $table) {
            $table->dropColumn(['served_at', 'support_received_at']);
        });
    }
};
