<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Games on the day, recorded by admins at each game: when each adult and
 * each child played the game they picked (empty until they have).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['hangout_registrations', 'hangout_registration_children'] as $people) {
            Schema::table($people, function (Blueprint $table) {
                $table->timestamp('played_at')->nullable()->after('attended_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['hangout_registrations', 'hangout_registration_children'] as $people) {
            Schema::table($people, function (Blueprint $table) {
                $table->dropColumn('played_at');
            });
        }
    }
};
