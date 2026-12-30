<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-046: the ESB refuses Push Sales whose payment method or visit purpose
 * name it does not know. The POS's names are kept; these hold the ESB's name
 * for each. A payment method has one name whatever the outlet, so it is not
 * on closing_payment_mappings, which has a row per outlet (ADR-042).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('closing_payment_names', function (Blueprint $table) {
            $table->id();
            // The POS name, trimmed and upper-cased: ClosingPaymentMapping::keyOf().
            $table->string('method_key', 100)->unique();
            $table->string('payment_method', 100);
            $table->string('esb_name', 100);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('visit_purposes', function (Blueprint $table) {
            $table->string('esb_name', 50)->nullable()->after('name_key');
        });
    }

    public function down(): void
    {
        Schema::table('visit_purposes', function (Blueprint $table) {
            $table->dropColumn('esb_name');
        });

        Schema::dropIfExists('closing_payment_names');
    }
};
