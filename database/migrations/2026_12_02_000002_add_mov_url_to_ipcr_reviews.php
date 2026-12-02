<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive. Each submission records the MOV link it was handed in with ('' = none),
 * so a resubmission can show whether the link changed. Older rows stay null (unknown).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcr_reviews', fn (Blueprint $table) => $table->text('mov_url')->nullable());
    }

    public function down(): void
    {
        Schema::table('ipcr_reviews', fn (Blueprint $table) => $table->dropColumn('mov_url'));
    }
};
