<?php

namespace App\Http\Controllers\Production;

use App\Domain\Canonical\SimpleManufacturingQuery;
use App\Domain\Canonical\SimpleManufacturingType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Production\ListSimpleManufacturingRequest;
use App\Integrations\Contracts\SimpleManufacturingSource;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Simple manufacturing list and detail ([ESB-054]). Authorization
 * (esb.invoke) is on the form request for the list and on the route for the
 * detail.
 */
class SimpleManufacturingController extends Controller
{
    /**
     * The detail path shares its segment with the vendor's literal
     * /assembly, /disassembly, /stock-check and /upload, so a number must
     * contain a digit.
     */
    public const NUMBER = '/^(?=.*[0-9])[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public function index(ListSimpleManufacturingRequest $request, SimpleManufacturingSource $entries): Response
    {
        $page = $entries->listEntries($request->toQuery());

        return Inertia::render('simple-manufacturing/index', [
            'entries' => $page->entries,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
            'statuses' => array_map(
                static fn (int $id, string $name): array => ['id' => $id, 'name' => $name],
                array_keys(SimpleManufacturingQuery::STATUSES),
                SimpleManufacturingQuery::STATUSES,
            ),
            'types' => SimpleManufacturingType::options(),
        ]);
    }

    public function show(string $number, SimpleManufacturingSource $entries): Response
    {
        self::assertUsableNumber($number);

        $entry = $entries->findEntry($number);

        abort_if($entry === null, 404);

        return Inertia::render('simple-manufacturing/show', [
            'entry' => $entry,
        ]);
    }

    public static function assertUsableNumber(string $number): void
    {
        abort_unless(preg_match(self::NUMBER, $number) === 1, 404);
    }
}
