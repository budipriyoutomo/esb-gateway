<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-042: a POS payment method may book to a different ERP account per
 * outlet (Cash -> Kas Outlet A, Kas Outlet B). `outlet_code` is '' for the
 * method's default, so one plain unique key covers default and outlets alike
 * (a NULL would let two defaults through). Existing rows become defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('closing_payment_mappings', function (Blueprint $table) {
            $table->string('outlet_code', 20)->default('')->after('payment_method');
        });

        Schema::table('closing_payment_mappings', function (Blueprint $table) {
            $table->dropUnique(['payment_method']);
            $table->unique(['payment_method', 'outlet_code']);
        });
    }

    public function down(): void
    {
        // Only the defaults fit the old one-row-per-method table.
        DB::table('closing_payment_mappings')->where('outlet_code', '!=', '')->delete();

        Schema::table('closing_payment_mappings', function (Blueprint $table) {
            $table->dropUnique(['payment_method', 'outlet_code']);
            $table->unique(['payment_method']);
        });

        Schema::table('closing_payment_mappings', function (Blueprint $table) {
            $table->dropColumn('outlet_code');
        });
    }
};
