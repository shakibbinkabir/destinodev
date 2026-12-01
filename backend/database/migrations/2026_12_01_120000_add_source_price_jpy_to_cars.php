<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exact customer-facing yen price for feeds that quote in yen (AUCNET:
 * AUCNET price + Destino's ¥ margin, FOB).
 *
 * `price_jpy` holds USD (see BLOCKERS.md 2026-06-10) and the site shows
 * yen = USD × live rate, so a yen price stored as USD at sync time drifts
 * with the rate, by more than the margin itself on an expensive car. With the
 * yen kept here, CarResource derives USD from the same live rate the frontend
 * multiplies by, so the displayed yen is exact. `price_jpy` stays the USD
 * figure used for SQL filtering/sorting. Null for in-house and One-Price cars.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cars', function (Blueprint $table): void {
            $table->unsignedInteger('source_price_jpy')->nullable()->after('price_jpy');
        });
    }

    public function down(): void
    {
        Schema::table('cars', function (Blueprint $table): void {
            $table->dropColumn('source_price_jpy');
        });
    }
};
