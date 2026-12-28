<?php

namespace App\Actions\Support;

use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use Closure;

/**
 * Delete several documents on behalf of a person. The ESB deletes one
 * document per call, so each number gets its own guarded, audited delete,
 * one after another. A failure on one never stops the rest: every number
 * ends up in exactly one bucket of the result.
 */
class BulkDelete
{
    /**
     * @param  list<string>  $numbers
     * @param  Closure(string): void  $delete  The document's single delete.
     */
    public function handle(array $numbers, Closure $delete): BulkDeleteResult
    {
        $result = new BulkDeleteResult;

        foreach ($numbers as $number) {
            try {
                $delete($number);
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
