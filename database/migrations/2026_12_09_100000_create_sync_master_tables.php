<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master data sync between two named ESB connections (ADR-036,
 * TODO-master-sync.md Phase M1).
 *
 * Kept apart from the transaction sync tables: a master record is matched by
 * a natural key and may be updated on the target, where a transaction is
 * created once and never edited (ADR-035).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_master_runs', function (Blueprint $table) {
            $table->id();
            $table->string('step', 16);
            $table->string('master_type', 64);
            $table->string('source_connection', 32);
            $table->string('target_connection', 32);
            $table->json('filters');
            $table->string('status', 16);
            $table->json('counts')->nullable();
            $table->text('stopped_reason')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['master_type', 'source_connection', 'target_connection', 'status']);
        });

        Schema::create('sync_master_records', function (Blueprint $table) {
            $table->id();
            $table->string('master_type', 64);
            $table->string('source_connection', 32);
            $table->string('target_connection', 32);
            // The natural key, normalised: what the record is matched on.
            $table->string('source_key', 191);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_label');

            // The canonical record as pulled from the source.
            $table->json('payload');
            $table->char('payload_hash', 64);

            // Comparison with the target (Phase M2).
            $table->string('comparison', 16)->nullable();
            $table->json('draft')->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->json('target_snapshot')->nullable();
            $table->json('differences')->nullable();
            $table->json('notes')->nullable();
            $table->json('block_reasons')->nullable();
            // Over comparison, target id, differences and draft: what the
            // operator saw. A send is refused when it no longer holds.
            $table->char('compared_hash', 64)->nullable();

            // Sending (Phase M3).
            $table->string('status', 16);
            $table->string('chosen_action', 16)->nullable();
            $table->text('last_error')->nullable();

            $table->timestamp('pulled_at')->nullable();
            $table->timestamp('compared_at')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->foreignId('sync_master_run_id')->nullable()->constrained('sync_master_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['master_type', 'source_connection', 'target_connection', 'source_key'], 'sync_master_records_identity_unique');
            $table->index(['master_type', 'status']);
            $table->index(['master_type', 'comparison']);
        });

        Schema::create('sync_master_record_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_master_record_id')->constrained('sync_master_records')->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sync_master_run_id')->nullable()->constrained('sync_master_runs')->nullOnDelete();
            $table->json('context')->nullable();
            // Append-only, like audit_logs (ADR-012).
            $table->timestamp('created_at')->nullable();

            $table->index(['sync_master_record_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_master_record_events');
        Schema::dropIfExists('sync_master_records');
        Schema::dropIfExists('sync_master_runs');
    }
};
