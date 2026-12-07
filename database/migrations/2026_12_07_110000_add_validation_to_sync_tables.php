<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validating pulled transactions against the target connection
 * (TODO-sync-transaksi.md Phase 3).
 *
 * B1 was answered "match by code": a source id is never trusted on the
 * target. sync_reference_map remembers what a source reference was matched
 * to, per connection pair, so a validation does not read the same master
 * lists for every document. "Reload mapping" empties it for the pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_documents', function (Blueprint $table) {
            // payload_hash at the time resolved_payload was built. A push
            // sends only when the two still agree.
            $table->char('validated_hash', 64)->nullable()->after('resolved_payload');
        });

        Schema::create('sync_reference_map', function (Blueprint $table) {
            $table->id();
            $table->string('source_connection', 32);
            $table->string('target_connection', 32);
            // e.g. `branch`, `request-template` (App\Sync\ReferenceResolver).
            $table->string('reference_type', 32);
            // The source reference: an id, or ids joined by ":" where the
            // reference only means something within another (a template
            // within a branch).
            $table->string('source_key', 64);
            // What the two sides were matched on: a code or a name.
            $table->string('matched_on');
            $table->unsignedBigInteger('target_id');
            $table->string('target_label')->nullable();
            $table->timestamps();

            $table->unique(['source_connection', 'target_connection', 'reference_type', 'source_key'], 'sync_reference_map_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_reference_map');

        Schema::table('sync_documents', function (Blueprint $table) {
            $table->dropColumn('validated_hash');
        });
    }
};
