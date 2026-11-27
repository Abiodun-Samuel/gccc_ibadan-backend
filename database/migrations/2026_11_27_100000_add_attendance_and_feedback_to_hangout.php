<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance on the day, recorded by admins: when each adult and each child
 * on their registration was marked present (empty until then). Each adult
 * can also have feedback, what they said about the hangout, typed in by an
 * admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hangout_registrations', function (Blueprint $table) {
            $table->timestamp('attended_at')->nullable()->after('mat_id')->index();
            $table->text('feedback')->nullable()->after('attended_at');
        });

        Schema::table('hangout_registration_children', function (Blueprint $table) {
            $table->timestamp('attended_at')->nullable()->after('mat_id');
        });
    }

    public function down(): void
    {
        Schema::table('hangout_registration_children', function (Blueprint $table) {
            $table->dropColumn('attended_at');
        });

        Schema::table('hangout_registrations', function (Blueprint $table) {
            $table->dropIndex(['attended_at']);
            $table->dropColumn(['attended_at', 'feedback']);
        });
    }
};
