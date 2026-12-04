<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Canonical\Intercash;
use App\Domain\Canonical\IntercashQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ListIntercashRequest;
use App\Integrations\Contracts\IntercashSource;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Intercash list and detail ([ESB-066]). Authorization (esb.invoke) is on
 * the form request for the list and on the route for the detail.
 */
class IntercashController extends Controller
{
    /**
     * Same shape as the other documents: a number must contain a digit.
     */
    public const NUMBER = '/^(?=.*[0-9])[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public function index(ListIntercashRequest $request, IntercashSource $transfers): Response
    {
        $page = $transfers->listTransfers($request->toQuery());

        return Inertia::render('intercash/index', [
            'transfers' => $page->transfers,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
            'statuses' => IntercashQuery::statusOptions(),
        ]);
    }

    public function show(string $number, IntercashSource $transfers): Response
    {
        return Inertia::render('intercash/show', [
            'transfer' => self::find($number, $transfers),
        ]);
    }

    /**
     * The transfer, or a 404 for an unusable number or one the ERP does not
     * know.
     */
    public static function find(string $number, IntercashSource $transfers): Intercash
    {
        self::assertUsableNumber($number);

        $transfer = $transfers->findTransfer($number);

        abort_if($transfer === null, 404);

        return $transfer;
    }

    public static function assertUsableNumber(string $number): void
    {
        abort_unless(preg_match(self::NUMBER, $number) === 1, 404);
    }
}
