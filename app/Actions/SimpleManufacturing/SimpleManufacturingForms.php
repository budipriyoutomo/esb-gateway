<?php

namespace App\Actions\SimpleManufacturing;

use App\Actions\Support\GuardedEsbWrite;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\SimpleManufacturingDraft;
use App\Integrations\Contracts\SimpleManufacturingSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * Create or replace a simple manufacturing entry in the ERP, on behalf of a
 * person ([ESB-056]). The write rules are GuardedEsbWrite's: one attempt, an
 * ambiguous failure audited with its correlation id. An update holds the
 * entry's lock; a create, which has no number yet, holds one per person --
 * enough to stop a double submit.
 */
class SimpleManufacturingForms
{
    public function __construct(
        private readonly SimpleManufacturingSource $entries,
        private readonly GuardedEsbWrite $guard,
    ) {}

    /**
     * @return string|null The new number, when the ERP said it.
     *
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(SimpleManufacturingDraft $draft): ?string
    {
        $provider = $this->entries->provider();
        $detail = ['date' => $draft->date, ...$this->detail($draft)];

        $number = $this->guard->run(
            SimpleManufacturings::approvable()->lockPrefix.'-create:'.(Auth::id() ?? 'guest'),
            fn (): ?string => $this->entries->createEntry($draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'create', null, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::SimpleManufacturingCreated,
            metadata: ['provider' => $provider, ...($number === null ? [] : ['number' => $number]), ...$detail],
        );

        return $number;
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this entry is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(string $number, SimpleManufacturingDraft $draft): void
    {
        $provider = $this->entries->provider();
        $detail = $this->detail($draft);

        $this->guard->run(
            SimpleManufacturings::approvable()->lock($number),
            fn () => $this->entries->updateEntry($number, $draft),
            fn (EsbException $exception) => $this->recordUnconfirmed($provider, 'update', $number, $exception, $detail),
        );

        AuditLog::record(
            action: AuditAction::SimpleManufacturingUpdated,
            metadata: ['provider' => $provider, 'number' => $number, ...$detail],
        );
    }

    /**
     * What is audited about a draft: never the quantities.
     *
     * @return array<string, mixed>
     */
    private function detail(SimpleManufacturingDraft $draft): array
    {
        return [
            'type' => $draft->type->segment(),
            'costing' => $draft->costing->value,
            'bom_id' => $draft->bomId,
            'outputs' => count($draft->outputs),
            'materials' => count($draft->materials),
        ];
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function recordUnconfirmed(string $provider, string $operation, ?string $number, EsbException $exception, array $detail): void
    {
        AuditLog::record(
            action: AuditAction::SimpleManufacturingWriteUnconfirmed,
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
