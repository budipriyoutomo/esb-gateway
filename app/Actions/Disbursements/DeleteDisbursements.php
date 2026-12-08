<?php

namespace App\Actions\Disbursements;

use App\Actions\Support\WriteAlreadyInFlight;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;

/**
 * Delete several disbursements on behalf of a person ([ESB-038]). The ESB
 * deletes one disbursement per call, so each number gets its own guarded,
 * audited delete (DeleteDisbursement), one after another. A failure on one
 * never stops the rest: every number ends up in exactly one bucket of the
 * result.
 */
class DeleteDisbursements
{
    public function __construct(private readonly DeleteDisbursement $delete) {}

    /**
     * @param  list<string>  $numbers
     */
    public function handle(array $numbers): DeletedDisbursements
    {
        $result = new DeletedDisbursements;

        foreach ($numbers as $number) {
            try {
                $this->delete->handle($number);
                $result->deleted[] = $number;
            } catch (WriteAlreadyInFlight) {
                $result->inFlight[] = $number;
            } catch (EsbNotFoundException) {
                $result->failed[$number] = 'Not found in the ERP.';
            } catch (EsbException $exception) {
                if ($exception->mayHaveBeenApplied()) {
                    $result->unconfirmed[$number] = $exception->context->correlationId;
                } else {
                    $result->failed[$number] = $exception->safeMessage();
                }
            }
        }

        return $result;
    }
}
