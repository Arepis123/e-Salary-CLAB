<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deactivating a worker now ends their contract with that one contractor
 * (con_end_new in the worker database) instead of hiding them everywhere.
 *
 * - A mark applies to one contractor, so the same worker may be marked at
 *   several contractors over time: unique per (worker, contractor).
 * - contract_end_date / ended_contracts record what was written to the
 *   contract table, so Reactivate can put it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inactive_workers', function (Blueprint $table) {
            $table->date('contract_end_date')->nullable()->after('reason');
            // [{"con_id": 123, "previous_con_end_new": null}, ...]
            $table->json('ended_contracts')->nullable()->after('contract_end_date');

            $table->dropUnique(['worker_id']);
            $table->unique(['worker_id', 'contractor_clab_no']);
        });
    }

    public function down(): void
    {
        Schema::table('inactive_workers', function (Blueprint $table) {
            $table->dropUnique(['worker_id', 'contractor_clab_no']);
            $table->unique(['worker_id']);

            $table->dropColumn(['contract_end_date', 'ended_contracts']);
        });
    }
};
