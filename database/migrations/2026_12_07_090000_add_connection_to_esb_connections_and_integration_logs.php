<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Named ESB connections (ADR-035).
 *
 * Syncing transactions from one ESB database to another needs two ESB
 * credentials in one install. A connection now has a name. Every row that
 * exists today becomes "default", which keeps behaving exactly as before
 * (ADR-018, ADR-020). A row with any other name belongs to that connection
 * only, and that connection never falls back to config/esb.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('esb_connections', function (Blueprint $table) {
            $table->string('connection', 32)->default('default')->after('id');
        });

        Schema::table('esb_connections', function (Blueprint $table) {
            $table->dropUnique(['family', 'environment']);
            $table->unique(['connection', 'family', 'environment']);
        });

        Schema::table('integration_logs', function (Blueprint $table) {
            // Which credential made the call. Without it, a failure on DB 2
            // is indistinguishable from one on DB 1 in the log viewer.
            $table->string('connection', 32)->default('default')->after('family');
        });
    }

    public function down(): void
    {
        Schema::table('integration_logs', function (Blueprint $table) {
            $table->dropColumn('connection');
        });

        // Rows of named connections cannot survive the old unique key.
        DB::table('esb_connections')->where('connection', '!=', 'default')->delete();

        Schema::table('esb_connections', function (Blueprint $table) {
            $table->dropUnique(['connection', 'family', 'environment']);
            $table->unique(['family', 'environment']);
        });

        Schema::table('esb_connections', function (Blueprint $table) {
            $table->dropColumn('connection');
        });
    }
};
