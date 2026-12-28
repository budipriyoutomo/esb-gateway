<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\Support\BulkDeleteResult;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Domain\Canonical\ApprovalDecision;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use Closure;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Turns the outcome of a decision or delete on an approvable document into a
 * toast and a redirect.
 *
 * A decision always lands back on the detail page, which re-reads the
 * document from the ESB -- the reconciliation step after an unconfirmed
 * write. An unconfirmed write that lands there is flashed as
 * `unconfirmedWrite` (a banner) instead of a toast. An unknown document is
 * left to the 404 handler.
 *
 * Use from a Controller subclass (it calls toast()).
 */
trait HandlesDocumentWrites
{
    /**
     * @param  string  $label  Sentence-case document name, e.g. "Purchase order".
     * @param  string  $routePrefix  Route name prefix, e.g. "purchase-orders".
     * @param  Closure(): void  $decide
     * @param  bool  $authorizeConsumesDocument  The provider removes the document
     *                                           when it is authorized (e.g. a temporary
     *                                           pricelist), so an authorization -- or an
     *                                           unconfirmed one -- lands on the list.
     */
    protected function decisionOutcome(
        string $label,
        string $routePrefix,
        string $number,
        ApprovalDecision $decision,
        Closure $decide,
        bool $authorizeConsumesDocument = false,
    ): RedirectResponse {
        $verb = $decision === ApprovalDecision::Authorize ? 'authorize' : 'reject';
        $consumed = false;

        try {
            $decide();

            $consumed = $authorizeConsumesDocument && $decision === ApprovalDecision::Authorize;

            $this->toast('success', sprintf(
                '%s %s was %s.',
                $label,
                $number,
                $decision === ApprovalDecision::Authorize ? 'authorized' : 'rejected',
            ));
        } catch (WriteAlreadyInFlight) {
            $this->toast('warning', sprintf(
                'Another change to %s is still being processed. Check its status before trying again.',
                $number,
            ));
        } catch (EsbNotFoundException $exception) {
            throw $exception;
        } catch (EsbException $exception) {
            if ($exception->mayHaveBeenApplied()) {
                $consumed = $authorizeConsumesDocument && $decision === ApprovalDecision::Authorize;

                if ($consumed) {
                    $this->toast('warning', sprintf(
                        'The ERP did not confirm the request to %s %s. It may or may not have been applied -- check the list before trying again. (reference: %s)',
                        $verb,
                        $number,
                        $exception->context->correlationId,
                    ));
                } else {
                    $this->flashUnconfirmedWrite($verb, $number, $exception);
                }
            } else {
                $this->toast('error', sprintf('Could not %s %s. %s', $verb, $number, $exception->safeMessage()));
            }
        }

        return $consumed
            ? redirect()->route($routePrefix.'.index')
            : redirect()->route($routePrefix.'.show', $number);
    }

    /**
     * @param  string  $label  Sentence-case document name, e.g. "Purchase order".
     * @param  string  $routePrefix  Route name prefix, e.g. "purchase-orders".
     * @param  Closure(): void  $delete
     */
    protected function deleteOutcome(string $label, string $routePrefix, string $number, Closure $delete): RedirectResponse
    {
        try {
            $delete();
        } catch (WriteAlreadyInFlight) {
            $this->toast('warning', sprintf('Another change to %s is still being processed. Check it before trying again.', $number));

            return redirect()->route($routePrefix.'.show', $number);
        } catch (EsbNotFoundException $exception) {
            throw $exception;
        } catch (EsbException $exception) {
            if ($exception->mayHaveBeenApplied()) {
                $this->toast('warning', sprintf(
                    'The ERP did not confirm deleting %s. It may or may not be gone -- check the list before trying again. (reference: %s)',
                    $number,
                    $exception->context->correlationId,
                ));

                return redirect()->route($routePrefix.'.index');
            }

            $this->toast('error', sprintf('Could not delete %s. %s', $number, $exception->safeMessage()));

            return redirect()->route($routePrefix.'.show', $number);
        }

        $this->toast('success', sprintf('%s %s was deleted.', $label, $number));

        return redirect()->route($routePrefix.'.index');
    }

    /**
     * Several documents picked on a list and deleted together: one toast,
     * landing back on the list page (with its filters) the person came from.
     *
     * @param  string  $label  Sentence-case document name, e.g. "Purchase order".
     * @param  string  $singular  e.g. "purchase order".
     * @param  string  $plural  e.g. "purchase orders".
     * @param  string  $routePrefix  Route name prefix, e.g. "purchase-orders".
     */
    protected function bulkDeleteOutcome(
        string $label,
        string $singular,
        string $plural,
        string $routePrefix,
        BulkDeleteResult $result,
    ): RedirectResponse {
        $this->toast(...$this->bulkDeleteToast($label, $singular, $plural, $result));

        $index = route($routePrefix.'.index');
        $previous = url()->previous();

        return redirect()->to(
            $previous === $index || str_starts_with($previous, $index.'?') ? $previous : $index,
        );
    }

    /**
     * @return array{0: 'success'|'warning'|'error', 1: string} toast type and message
     */
    private function bulkDeleteToast(string $label, string $singular, string $plural, BulkDeleteResult $result): array
    {
        $total = $result->total();
        $deleted = count($result->deleted);

        if ($result->allDeleted()) {
            return ['success', $total === 1
                ? sprintf('%s %s was deleted.', $label, $result->deleted[0])
                : sprintf('%d %s were deleted.', $total, $plural)];
        }

        $parts = [$deleted === 0
            ? sprintf('None of the %d %s was deleted.', $total, $total === 1 ? $singular : $plural)
            : sprintf('%d of %d %s were deleted.', $deleted, $total, $plural)];

        if ($result->failed !== []) {
            $parts[] = count($result->failed) === 1
                ? sprintf('Could not delete %s. %s', array_key_first($result->failed), reset($result->failed))
                : sprintf('Could not delete %s.', implode(', ', array_keys($result->failed)));
        }

        if ($result->unconfirmed !== []) {
            $parts[] = sprintf(
                'The ERP did not confirm deleting %s. %s may or may not be gone -- check the list before trying again. (reference: %s)',
                implode(', ', array_keys($result->unconfirmed)),
                count($result->unconfirmed) === 1 ? 'It' : 'They',
                implode(', ', $result->unconfirmed),
            );
        }

        if ($result->inFlight !== []) {
            $parts[] = sprintf(
                '%s %s still being changed -- check %s before trying again.',
                implode(', ', $result->inFlight),
                count($result->inFlight) === 1 ? 'is' : 'are',
                count($result->inFlight) === 1 ? 'it' : 'them',
            );
        }

        $nothingHappened = $deleted === 0 && $result->unconfirmed === [] && $result->inFlight === [];

        return [$nothingHappened ? 'error' : 'warning', implode(' ', $parts)];
    }

    /**
     * A one-shot state change other than a decision or delete, e.g.
     * finishing a goods transfer request. It always lands back on the detail
     * page, which re-reads the document.
     *
     * @param  string  $label  Sentence-case document name, e.g. "Goods transfer request".
     * @param  string  $routePrefix  Route name prefix, e.g. "goods-transfer-requests".
     * @param  string  $verb  e.g. "finish".
     * @param  string  $done  e.g. "finished".
     * @param  Closure(): void  $write
     * @param  string|null  $success  Replaces "<label> <number> was <done>."
     */
    protected function transitionOutcome(
        string $label,
        string $routePrefix,
        string $number,
        string $verb,
        string $done,
        Closure $write,
        ?string $success = null,
    ): RedirectResponse {
        try {
            $write();

            $this->toast('success', $success ?? sprintf('%s %s was %s.', $label, $number, $done));
        } catch (WriteAlreadyInFlight) {
            $this->toast('warning', sprintf(
                'Another change to %s is still being processed. Check its status before trying again.',
                $number,
            ));
        } catch (EsbNotFoundException $exception) {
            throw $exception;
        } catch (EsbException $exception) {
            if ($exception->mayHaveBeenApplied()) {
                $this->flashUnconfirmedWrite($verb, $number, $exception);
            } else {
                $this->toast('error', sprintf('Could not %s %s. %s', $verb, $number, $exception->safeMessage()));
            }
        }

        return redirect()->route($routePrefix.'.show', $number);
    }

    /**
     * A write that may or may not have reached the ERP, reported on the
     * detail page it lands on. The page keeps the banner up (unlike a toast)
     * while the person checks the re-read status -- see
     * unconfirmed-write-banner.tsx.
     */
    private function flashUnconfirmedWrite(string $verb, string $number, EsbException $exception): void
    {
        Inertia::flash('unconfirmedWrite', [
            'action' => $verb.' '.$number,
            'reference' => $exception->context->correlationId,
        ]);
    }
}
