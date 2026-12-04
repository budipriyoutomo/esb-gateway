<?php

namespace App\Actions\SimpleSales;

use App\Actions\Support\GuardedEsbWrite;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\SimpleSaleDraft;
use App\Integrations\Contracts\SimpleSaleSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * Create or replace a simple sale in the ERP, on behalf of a person
 * ([ESB-060]). The write rules are GuardedEsbWrite's: one attempt, an
 * ambiguous failure audited with its correlation id. An update holds the
 * sale's lock; a create, which has no number yet, holds one per person --
 * enough to stop a double submit.
 */
class SimpleSaleForms
{
    public function __construct(
        private readonly SimpleSaleSource $sales,
        private readonly GuardedEsbWrite $guard,
    ) {}

    /**
     * @return string|null The new number, when the ERP said it.
     *
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(SimpleSaleDraft $draft): ?string
    {
        $provider = $this->sales->provider();
        $detail = ['date' => $draft->date, ...$this->detail($draft)];

        $number = $this->guard->run(
            SimpleSales::approvable()->lockPrefix.'-create:'.(Auth::id() ?? 'guest'),
            fn (): ?string => $this->sales->createSale($draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'create', null, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::SimpleSaleCreated,
            metadata: ['provider' => $provider, ...($number === null ? [] : ['number' => $number]), ...$detail],
        );

        return $number;
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this sale is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(string $number, SimpleSaleDraft $draft): void
    {
        $provider = $this->sales->provider();
        $detail = $this->detail($draft);

        $this->guard->run(
            SimpleSales::approvable()->lock($number),
            fn () => $this->sales->updateSale($number, $draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'update', $number, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::SimpleSaleUpdated,
            metadata: ['provider' => $provider, 'number' => $number, ...$detail],
        );
    }

    /**
     * What is audited about a draft: never prices or amounts.
     *
     * @return array<string, mixed>
     */
    private function detail(SimpleSaleDraft $draft): array
    {
        return [
            'type' => strtolower($draft->type->label()),
            'payment' => $draft->payment->key(),
            'customer_id' => $draft->customerId,
            'lines' => count($draft->lines),
            'costs' => count($draft->costs),
        ];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function recordUnconfirmed(string $provider, string $operation, ?string $number, EsbException $exception, array $detail): void
    {
        AuditLog::record(
            action: AuditAction::SimpleSaleWriteUnconfirmed,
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
