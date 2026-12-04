<?php

namespace App\Actions\Receipts;

use App\Actions\Support\GuardedEsbWrite;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\ReceiptDraft;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * Create or replace a receipt in the ERP, on behalf of a person
 * ([ESB-064]). The write rules are GuardedEsbWrite's: one attempt, an
 * ambiguous failure audited with its correlation id. An update holds the
 * receipt's lock; a create, which has no number yet, holds one per person --
 * enough to stop a double submit.
 */
class ReceiptForms
{
    public function __construct(
        private readonly ReceiptSource $receipts,
        private readonly GuardedEsbWrite $guard,
    ) {}

    /**
     * @return string|null The new number, when the ERP said it.
     *
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(ReceiptDraft $draft): ?string
    {
        $provider = $this->receipts->provider();
        $detail = ['date' => $draft->date, ...$this->detail($draft)];

        $number = $this->guard->run(
            Receipts::approvable()->lockPrefix.'-create:'.(Auth::id() ?? 'guest'),
            fn (): ?string => $this->receipts->createReceipt($draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'create', null, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::ReceiptCreated,
            metadata: ['provider' => $provider, ...($number === null ? [] : ['number' => $number]), ...$detail],
        );

        return $number;
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this receipt is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(string $number, ReceiptDraft $draft): void
    {
        $provider = $this->receipts->provider();
        $detail = $this->detail($draft);

        $this->guard->run(
            Receipts::approvable()->lock($number),
            fn () => $this->receipts->updateReceipt($number, $draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'update', $number, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::ReceiptUpdated,
            metadata: ['provider' => $provider, 'number' => $number, ...$detail],
        );
    }

    /**
     * What is audited about a draft: never amounts.
     *
     * @return array<string, mixed>
     */
    private function detail(ReceiptDraft $draft): array
    {
        return [
            'payment' => $draft->payment->key(),
            'customer_id' => $draft->customerId,
            'lines' => count($draft->lines),
        ];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function recordUnconfirmed(string $provider, string $operation, ?string $number, EsbException $exception, array $detail): void
    {
        AuditLog::record(
            action: AuditAction::ReceiptWriteUnconfirmed,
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
