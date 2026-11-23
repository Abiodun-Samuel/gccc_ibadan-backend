<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The hangout's registration switches, set by admins: whether new people can
 * register, and whether members can add children when they update. One row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hangout_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('new_registrations_open')->default(true);
            $table->boolean('children_can_be_added')->default(true);
            $table->timestamps();
        });

        DB::table('hangout_settings')->insert([
            'new_registrations_open' => true,
            'children_can_be_added'  => true,
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('hangout_settings');
    }
};
