<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transaction sync between two named ESB connections (ADR-035,
 * TODO-sync-transaksi.md Phase 2).
 *
 * Documents are pulled from the source connection into sync_documents first,
 * then validated and pushed to the target. These tables are scoped to that
 * ESB-to-ESB transfer: they are not ADR-016's sync_transactions, whose gate
 * (ADR-017) stays closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('step', 16);
            $table->string('document_type', 64);
            $table->string('source_connection', 32);
            $table->string('target_connection', 32);
            $table->json('filters');
            $table->string('status', 16);
            $table->json('counts')->nullable();
            $table->text('stopped_reason')->nullable();
            // Nulled rather than cascaded: deleting a user must not erase
            // what was pulled or sent on their behalf.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['document_type', 'source_connection', 'target_connection', 'status']);
        });

        Schema::create('sync_documents', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 64);
            $table->string('source_connection', 32);
            $table->string('target_connection', 32);
            $table->string('source_number', 64);

            // Copied out of the payload for filtering and push order.
            $table->date('source_date')->nullable();
            $table->unsignedBigInteger('source_branch_id')->nullable();
            $table->string('source_branch_name')->nullable();
            $table->integer('source_status_id')->nullable();
            $table->string('source_status_name')->nullable();

            // The canonical document as pulled. Never edited: it is the
            // evidence of what the target was (or will be) sent.
            $table->json('payload');
            $table->char('payload_hash', 64);
            // Set when the source changed after the copy could no longer be
            // replaced (sent, or a send not yet settled).
            $table->char('latest_source_hash', 64)->nullable();

            // Phase 3 and 4.
            $table->json('resolved_payload')->nullable();
            $table->string('status', 32);
            $table->json('block_reasons')->nullable();
            $table->string('target_number', 64)->nullable();
            $table->text('last_error')->nullable();

            $table->timestamp('pulled_at')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->foreignId('sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->timestamps();

            // One stored copy per source document per target: what stops the
            // same document being pulled -- and later sent -- twice.
            $table->unique(['document_type', 'source_connection', 'target_connection', 'source_number'], 'sync_documents_identity_unique');
            $table->index(['document_type', 'status']);
            $table->index('source_date');
        });

        Schema::create('sync_document_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_document_id')->constrained('sync_documents')->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->json('context')->nullable();
            // Append-only, like audit_logs (ADR-012): no updated_at.
            $table->timestamp('created_at')->nullable();

            $table->index(['sync_document_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_document_events');
        Schema::dropIfExists('sync_documents');
        Schema::dropIfExists('sync_runs');
    }
};
