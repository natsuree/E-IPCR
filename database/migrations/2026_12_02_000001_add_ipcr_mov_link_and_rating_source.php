<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive. One MOV link per IPCR (the employee's Google Drive folder), and who set
 * each target's current rating (employee self-rating, Department Head or Dean).
 * The old per-target ipcr_items.evidence_url values are kept untouched and still
 * shown on the records that have them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ipcrs', fn (Blueprint $table) => $table->text('mov_url')->nullable());
        Schema::table('ipcr_items', fn (Blueprint $table) => $table->string('rating_role', 20)->nullable());

        // Where an IPCR used exactly one link on all its targets, that link becomes its MOV link.
        // IPCRs with several different per-target links keep them as they are.
        $single = DB::table('ipcr_items')->whereNotNull('evidence_url')->where('evidence_url', '!=', '')
            ->groupBy('ipcr_id')->havingRaw('count(distinct evidence_url) = 1')
            ->selectRaw('ipcr_id, min(evidence_url) as link')->get();
        foreach ($single as $row) {
            DB::table('ipcrs')->where('id', $row->ipcr_id)->whereNull('mov_url')->update(['mov_url' => $row->link]);
        }
    }

    public function down(): void
    {
        Schema::table('ipcr_items', fn (Blueprint $table) => $table->dropColumn('rating_role'));
        Schema::table('ipcrs', fn (Blueprint $table) => $table->dropColumn('mov_url'));
    }
};
