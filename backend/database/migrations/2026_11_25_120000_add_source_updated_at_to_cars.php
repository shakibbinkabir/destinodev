<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upstream "last modified" stamp for feed-sourced cars.
 *
 * AUCNET ships a full snapshot of its inventory three times a day and tells
 * integrators to diff on (INVENTORY_YEAR, INVENTORY_NO) + UPDATED_DATE. We
 * keep UPDATED_DATE here so `aucnet:sync` can skip the (vast majority of)
 * unchanged rows without re-writing them and their images every run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cars', function (Blueprint $table): void {
            $table->timestamp('source_updated_at')->nullable()->after('auction_grade');
        });
    }

    public function down(): void
    {
        Schema::table('cars', function (Blueprint $table): void {
            $table->dropColumn('source_updated_at');
        });
    }
};
