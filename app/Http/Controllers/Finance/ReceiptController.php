<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Canonical\LookupKind;
use App\Domain\Canonical\LookupQuery;
use App\Domain\Canonical\Receipt;
use App\Domain\Canonical\ReceiptPayment;
use App\Domain\Canonical\ReceiptQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ListReceiptsRequest;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\Exceptions\EsbException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Receipt and Cash Received lists and the receipt detail ([ESB-062]).
 * Authorization (esb.invoke) is on the form request for the lists and on the
 * route for the detail. Cash Received is the receipt list locked to cash
 * (ListReceiptsRequest::cashOnly()).
 */
class ReceiptController extends Controller
{
    /**
     * The detail path shares its segment with the vendor's literal /import,
     * so a number must contain a digit.
     */
    public const NUMBER = '/^(?=.*[0-9])[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    /**
     * Enough for the whole active branch list in one lookup page.
     */
    private const BRANCH_LOOKUP_LIMIT = 1000;

    public function index(ListReceiptsRequest $request, ReceiptSource $receipts): Response
    {
        $page = $receipts->listReceipts($request->toQuery());

        return Inertia::render('receipts/index', [
            'receipts' => $page->receipts,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
            'statuses' => ReceiptQuery::statusOptions(),
            'payments' => ReceiptPayment::options(),
            'cashOnly' => $request->cashOnly(),
        ]);
    }

    public function show(string $number, ReceiptSource $receipts, LookupSource $lookups): Response
    {
        $receipt = self::find($number, $receipts);

        return Inertia::render('receipts/show', [
            'receipt' => $receipt,
            'branchNames' => self::branchNames($receipt, $lookups),
        ]);
    }

    /**
     * The receipt, or a 404 for an unusable number or one the ERP does not
     * know.
     */
    public static function find(string $number, ReceiptSource $receipts): Receipt
    {
        self::assertUsableNumber($number);

        $receipt = $receipts->findReceipt($number);

        abort_if($receipt === null, 404);

        return $receipt;
    }

    public static function assertUsableNumber(string $number): void
    {
        abort_unless(preg_match(self::NUMBER, $number) === 1, 404);
    }

    /**
     * The names of the branches the receipt names, from the branch lookup:
     * the vendor's detail sends ids only. A failed lookup, or a branch it
     * does not list (inactive), leaves the page to name the branch by id.
     *
     * @return array<int, string>
     */
    public static function branchNames(Receipt $receipt, LookupSource $lookups): array
    {
        $ids = $receipt->branchIds();

        if ($ids === []) {
            return [];
        }

        try {
            $options = $lookups->lookup(LookupKind::Branches, new LookupQuery(limit: self::BRANCH_LOOKUP_LIMIT))->options;
        } catch (EsbException) {
            return [];
        }

        $names = [];

        foreach ($options as $option) {
            $id = (int) $option->value;

            if (in_array($id, $ids, true)) {
                $names[$id] = $option->label;
            }
        }

        ksort($names);

        return $names;
    }
}
