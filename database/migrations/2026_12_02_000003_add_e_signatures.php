<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive. A user's current e-signature (an image in private storage), and the exact
 * signature file used for each submission or approval, so a later change of signature
 * never alters an IPCR that was already signed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signature_path')->nullable();
            $table->timestamp('signature_updated_at')->nullable();
        });
        Schema::table('ipcr_reviews', fn (Blueprint $table) => $table->string('signature_path')->nullable());
    }

    public function down(): void
    {
        Schema::table('ipcr_reviews', fn (Blueprint $table) => $table->dropColumn('signature_path'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['signature_path', 'signature_updated_at']));
    }
};
