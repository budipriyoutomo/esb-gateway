<?php

namespace App\Actions\Intercash;

use App\Actions\Support\GuardedEsbWrite;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\IntercashDraft;
use App\Integrations\Contracts\IntercashSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * Create or replace an intercash transfer in the ERP, on behalf of a
 * person ([ESB-068]). The write rules are GuardedEsbWrite's: one attempt, an
 * ambiguous failure audited with its correlation id. An update holds the
 * transfer's lock; a create holds one per person -- enough to stop a double
 * submit.
 */
class IntercashForms
{
    public function __construct(
        private readonly IntercashSource $transfers,
        private readonly GuardedEsbWrite $guard,
    ) {}

    /**
     * @return string|null The new number, when the ERP said it.
     *
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(IntercashDraft $draft): ?string
    {
        $provider = $this->transfers->provider();
        $detail = ['date' => $draft->date, ...$this->detail($draft)];

        $number = $this->guard->run(
            IntercashTransfers::approvable()->lockPrefix.'-create:'.(Auth::id() ?? 'guest'),
            fn (): ?string => $this->transfers->createTransfer($draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'create', null, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::IntercashCreated,
            metadata: ['provider' => $provider, ...($number === null ? [] : ['number' => $number]), ...$detail],
        );

        return $number;
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this transfer is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(string $number, IntercashDraft $draft): void
    {
        $provider = $this->transfers->provider();
        $detail = $this->detail($draft);

        $this->guard->run(
            IntercashTransfers::approvable()->lock($number),
            fn () => $this->transfers->updateTransfer($number, $draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'update', $number, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::IntercashUpdated,
            metadata: ['provider' => $provider, 'number' => $number, ...$detail],
        );
    }

    /**
     * What is audited about a draft: where the money goes -- never amounts.
     *
     * @return array<string, mixed>
     */
    private function detail(IntercashDraft $draft): array
    {
        return [
            'source_branch_id' => $draft->sourceBranchId,
            'source_account' => $draft->sourceAccount,
            'destination_branch_id' => $draft->destinationBranchId,
            'destination_account' => $draft->destinationAccount,
        ];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function recordUnconfirmed(string $provider, string $operation, ?string $number, EsbException $exception, array $detail): void
    {
        AuditLog::record(
            action: AuditAction::IntercashWriteUnconfirmed,
            metadata: [
                'provider' => $provider,
                'operation' => $operation,
                'number' => $number,
                'failure' => $exception->kind(),
                'correlation_id' => $exception->context->correlationId,
                ...$detail,
            ],
        );
    }
}
