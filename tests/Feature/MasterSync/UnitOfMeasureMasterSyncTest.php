<?php

namespace Tests\Feature\MasterSync;

use App\Actions\MasterSync\CompareSyncMasters;
use App\Actions\MasterSync\PullSyncMasters;
use App\Actions\MasterSync\SendSyncMaster;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Actions\MasterSync\SyncMasterSendOutcome;
use App\Models\EsbConnection;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\Masters\SyncMasterTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of units of measure from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md M4, owner 2026-12-16).
 *
 * The key is the unit's name (the ERP keeps names unique). The metric is
 * matched by its name, the reference tax code (e-Faktur unit code, from
 * /common/reftax -- not a tax rate) by its code. The list row holds the whole
 * unit except the reference tax id, so the source's detail is not read.
 */
class UnitOfMeasureMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /** @var array<string, array<string, mixed>> */
    private array $esb = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    private bool $createShowsUp = true;

    private bool $targetDetailFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'token-db1');
        config()->set('esb.retry.base_delay_ms', 0);

        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => self::TARGET_HOST,
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        $this->esb = [
            self::SOURCE_HOST => [
                'units' => [4 => $this->unit(4)],
                'metrics' => [['metricID' => 1, 'metricName' => 'Weight'], ['metricID' => 2, 'metricName' => 'Quantity']],
                'reftax' => [['refTaxID' => 9, 'refTaxCode' => 'KGM', 'refTaxName' => 'Kilogram']],
            ],
            self::TARGET_HOST => [
                'units' => [],
                'metrics' => [['metricID' => 20, 'metricName' => 'quantity'], ['metricID' => 10, 'metricName' => 'WEIGHT']],
                'reftax' => [
                    ['refTaxID' => 90, 'refTaxCode' => 'kgm', 'refTaxName' => 'Kilogram'],
                    ['refTaxID' => 91, 'refTaxCode' => 'PCE', 'refTaxName' => 'Piece'],
                ],
            ],
        ];

        Http::fake(function (Request $request) {
            $url = $request->url();
            $host = str_starts_with($url, self::SOURCE_HOST) ? self::SOURCE_HOST : (str_starts_with($url, self::TARGET_HOST) ? self::TARGET_HOST : null);

            if ($host === null) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $path = substr((string) parse_url($url, PHP_URL_PATH), strlen((string) parse_url($host, PHP_URL_PATH)));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $side = $this->esb[$host];

            if ($request->method() !== 'GET') {
                if ($host === self::SOURCE_HOST) {
                    throw new RuntimeException('Nothing may be written to the source: '.$request->method().' '.$url);
                }

                $body = $request->data();
                $this->targetWrites[] = ['method' => $request->method(), 'path' => $path, 'body' => $body];

                if ($request->method() === 'POST' && $this->createShowsUp) {
                    $this->esb[self::TARGET_HOST]['units'][900] = $this->unit(900, ['uomName' => $body['uomName']]);
                }

                return Http::response($this->ok(null));
            }

            if ($path === '/units') {
                return Http::response($this->paged(array_values(array_map(
                    static fn (array $unit): array => array_diff_key($unit, ['refTaxID' => true]),
                    $side['units'],
                )), $query));
            }

            if (preg_match('#^/units/(\d+)$#', $path, $match) === 1) {
                if ($host === self::SOURCE_HOST) {
                    throw new RuntimeException('The source list row is enough: '.$url);
                }

                if ($this->targetDetailFails) {
                    return Http::response(['status' => 'fail', 'code' => 'EC03100099', 'message' => 'Internal error', 'result' => null, 'errors' => null], 500);
                }

                $unit = $side['units'][(int) $match[1]] ?? null;

                return $unit === null
                    ? Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400)
                    : Http::response($this->ok(array_diff_key($unit, ['refTaxCode' => true, 'refTaxName' => true])));
            }

            return Http::response($this->ok(match ($path) {
                '/common/metrics' => $side['metrics'],
                '/common/reftax' => $side['reftax'],
                default => throw new RuntimeException('Unexpected read: '.$url),
            }));
        });
    }

    /**
     * "PACK @ 10 PCS", a quantity with the reference tax code KGM, as each
     * side stores it (list row fields plus the detail's refTaxID).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function unit(int $id, array $overrides = []): array
    {
        return [
            'uomID' => $id,
            'uomName' => 'PACK @ 10 PCS',
            'metricID' => 2,
            'metricName' => 'Quantity',
            'notes' => 'Isi 10',
            'refTaxID' => 9,
            'refTaxCode' => 'KGM',
            'refTaxName' => 'Kilogram',
            'flagActive' => 1,
            'createdBy' => 'admin',
            'createdDate' => '2026-01-10 08:00:00',
            'editedBy' => '',
            'editedDate' => '',
            ...$overrides,
        ];
    }

    /**
     * The same unit as db2 holds it, with db2's ids.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function targetUnit(int $id, array $overrides = []): array
    {
        return $this->unit($id, ['metricID' => 20, 'metricName' => 'quantity', 'refTaxID' => 90, 'refTaxCode' => 'kgm', ...$overrides]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function paged(array $rows, array $query): array
    {
        $page = (int) ($query['page'] ?? 1);
        $limit = (int) ($query['limit'] ?? 20);

        return $this->ok([
            'count' => count($rows),
            'data' => array_slice($rows, ($page - 1) * $limit, $limit),
            'limit' => $limit,
            'next' => '',
            'page' => $page,
            'prev' => '',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(mixed $result): array
    {
        return ['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null];
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::UnitOfMeasure, 'default', 'db2', [], null);
        $this->assertNotNull($run);

        return $run;
    }

    private function pull(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function compare(): void
    {
        app(CompareSyncMasters::class)->handle($this->startRun(SyncMasterStep::Compare));
    }

    private function record(string $key = 'name:pack @ 10 pcs'): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('master_type', SyncMasterType::UnitOfMeasure)->where('source_key', $key)->firstOrFail();
    }

    private function compared(): SyncMasterRecord
    {
        $this->pull();
        $this->compare();

        return $this->record();
    }

    #[Test]
    public function units_are_a_master_type_the_screen_offers(): void
    {
        $this->assertContains(['value' => 'unit', 'label' => 'Unit of measure'], SyncMasterTypes::options());
    }

    #[Test]
    public function a_pull_keys_units_by_name_from_the_list_rows(): void
    {
        $this->esb[self::SOURCE_HOST]['units'][5] = $this->unit(5, ['uomName' => ' Pack @ 10  PC ']);

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame('PACK @ 10 PCS', $record->source_label);
        $this->assertSame('KGM', $record->payload['taxCode']);
        $this->assertSame('Quantity', $record->payload['metricName']);
        // "PACK @ 10 PC" is another unit, not a spelling of this one.
        $this->assertSame(5, $this->record('name:pack @ 10 pc')->source_id);
    }

    #[Test]
    public function a_new_unit_s_draft_names_db2_s_metric_and_reference_tax_code(): void
    {
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame([
            'name' => 'PACK @ 10 PCS',
            'metricId' => 20,
            'metricName' => 'Quantity',
            'taxId' => 90,
            'taxCode' => 'KGM',
            'notes' => 'Isi 10',
        ], $record->draft);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function a_metric_or_reference_tax_code_db2_lacks_is_a_block_reason(): void
    {
        $this->esb[self::TARGET_HOST]['metrics'] = [['metricID' => 10, 'metricName' => 'Weight']];
        $this->esb[self::TARGET_HOST]['reftax'] = [];

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Metric "Quantity": db2 has no metric with this name.',
            'Reference tax code "KGM" (Kilogram): db2 has no reference tax code KGM.',
        ], $record->block_reasons);
    }

    #[Test]
    public function a_unit_without_a_metric_is_blocked_and_one_without_a_tax_code_is_not(): void
    {
        $this->esb[self::SOURCE_HOST]['units'][4] = $this->unit(4, ['metricID' => 0, 'metricName' => '', 'refTaxCode' => '', 'refTaxName' => '']);

        $record = $this->compared();

        $this->assertSame(['The unit has no metric; the ERP needs one.'], $record->block_reasons);
    }

    #[Test]
    public function an_inactive_unit_at_the_source_is_not_synced(): void
    {
        $this->esb[self::SOURCE_HOST]['units'][4] = $this->unit(4, ['flagActive' => 0]);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
    }

    #[Test]
    public function a_matched_unit_lists_what_an_update_would_change(): void
    {
        $this->esb[self::TARGET_HOST]['units'][40] = $this->targetUnit(40, ['uomName' => 'pack @ 10 pcs', 'notes' => 'lama', 'refTaxCode' => 'PCE']);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(40, $record->target_id);
        $this->assertSame(['name', 'taxCode', 'notes'], array_column($record->differences, 'field'));
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function a_unit_db2_holds_alike_is_the_same_and_db2_s_own_tax_code_is_kept(): void
    {
        $this->esb[self::SOURCE_HOST]['units'][4] = $this->unit(4, ['refTaxCode' => '', 'refTaxName' => '']);
        $this->esb[self::TARGET_HOST]['units'][40] = $this->targetUnit(40);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison, json_encode($record->differences, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function create_posts_the_unit_and_finds_its_id(): void
    {
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'POST',
            'path' => '/units',
            'body' => ['uomName' => 'PACK @ 10 PCS', 'metricID' => 20, 'notes' => 'Isi 10', 'refTaxID' => 90],
        ]], $this->targetWrites);
        $this->assertSame(900, $record->refresh()->target_id);
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
    }

    #[Test]
    public function a_create_db2_does_not_list_afterwards_is_unconfirmed(): void
    {
        $this->createShowsUp = false;
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertCount(1, $this->targetWrites);
    }

    #[Test]
    public function update_puts_the_source_s_unit_keeping_db2_s_tax_code_when_the_source_has_none(): void
    {
        $this->esb[self::SOURCE_HOST]['units'][4] = $this->unit(4, ['refTaxCode' => '', 'refTaxName' => '']);
        $this->esb[self::TARGET_HOST]['units'][40] = $this->targetUnit(40, ['notes' => 'lama']);
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'PUT',
            'path' => '/units/40',
            'body' => ['uomName' => 'PACK @ 10 PCS', 'metricID' => 20, 'notes' => 'Isi 10', 'refTaxID' => 90],
        ]], $this->targetWrites);
    }

    #[Test]
    public function an_update_whose_db2_unit_cannot_be_read_sends_nothing(): void
    {
        $this->esb[self::TARGET_HOST]['units'][40] = $this->targetUnit(40, ['notes' => 'lama']);
        $record = $this->compared();
        $this->targetDetailFails = true;

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertNotSame(SyncMasterSendOutcome::Sent, $result->outcome);
        $this->assertSame([], $this->targetWrites);
        $this->assertNotSame(SyncMasterStatus::Unconfirmed, $record->refresh()->status);
    }
}
