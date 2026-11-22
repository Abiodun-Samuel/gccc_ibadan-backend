<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The mats people sit on at the hangout: Mat 1, Mat 2 and so on, a few
 * people each. Each adult and child is given a mat once and keeps it until
 * an admin moves them or regroups everyone (App\Services\MatService).
 *
 * Everyone who registered before mats existed is seated the first time the
 * mats are read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hangout_mats', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('number')->unique(); // "Mat 7": never changes unless an admin regroups everyone
            $table->timestamps();
        });

        foreach (['hangout_registrations', 'hangout_registration_children'] as $people) {
            Schema::table($people, function (Blueprint $table) {
                $table->foreignId('mat_id')->nullable()->after('paintball_group_id')
                    ->constrained('hangout_mats')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['hangout_registrations', 'hangout_registration_children'] as $people) {
            Schema::table($people, function (Blueprint $table) {
                $table->dropConstrainedForeignId('mat_id');
            });
        }

        Schema::dropIfExists('hangout_mats');
    }
};
