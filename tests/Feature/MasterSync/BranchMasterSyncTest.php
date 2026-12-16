<?php

namespace Tests\Feature\MasterSync;

use App\Actions\MasterSync\CompareSyncMasters;
use App\Actions\MasterSync\PullSyncMasters;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Integrations\ESB\EsbAdapters;
use App\Models\EsbConnection;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\Masters\SyncMasterTypes;
use App\Sync\Masters\Types\BranchMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of branches from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md M4; owner, 2026-12-16).
 *
 * Compare only: the ESB documents no branch create or update ([ESB-051]).
 * A branch is matched by its code, as every transaction sync matches it, so
 * the comparison says which branches a transaction sync will not find --
 * missing in db2, or inactive there -- and what to do about it by hand.
 */
class BranchMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /** @var array<string, list<array{branchID: int, branchCode: string, branchName: string, active: bool}>> */
    private array $branches = [];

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

        $this->branches = [
            self::SOURCE_HOST => [$this->branch(1, 'STP23', 'Sushi Tei Paskal 23')],
            self::TARGET_HOST => [],
        ];

        Http::fake(function (Request $request) {
            $url = $request->url();
            $host = str_starts_with($url, self::SOURCE_HOST) ? self::SOURCE_HOST : (str_starts_with($url, self::TARGET_HOST) ? self::TARGET_HOST : null);

            if ($host === null) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            if ($request->method() !== 'GET') {
                throw new RuntimeException('A branch sync never writes: '.$request->method().' '.$url);
            }

            $path = substr((string) parse_url($url, PHP_URL_PATH), strlen((string) parse_url($host, PHP_URL_PATH)));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if ($path !== '/branch') {
                throw new RuntimeException('Unexpected read: '.$url);
            }

            $rows = array_values(array_filter(
                $this->branches[$host],
                static fn (array $branch): bool => ($query['flagIncludeNotActive'] ?? null) !== null || $branch['active'],
            ));

            return Http::response([
                'status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'errors' => null,
                'result' => array_map(static fn (array $branch): array => array_diff_key($branch, ['active' => true]), $rows),
            ]);
        });
    }

    /**
     * @return array{branchID: int, branchCode: string, branchName: string, active: bool}
     */
    private function branch(int $id, string $code, string $name, bool $active = true): array
    {
        return ['branchID' => $id, 'branchCode' => $code, 'branchName' => $name, 'active' => $active];
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::Branch, 'default', 'db2', [], null);
        $this->assertNotNull($run);

        return $run;
    }

    private function pull(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function record(string $key = 'code:STP23'): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('master_type', SyncMasterType::Branch)->where('source_key', $key)->firstOrFail();
    }

    private function compared(string $key = 'code:STP23'): SyncMasterRecord
    {
        $this->pull();
        app(CompareSyncMasters::class)->handle($this->startRun(SyncMasterStep::Compare));

        return $this->record($key);
    }

    #[Test]
    public function branches_are_a_master_type_the_screen_offers(): void
    {
        $this->assertContains(['value' => 'branch', 'label' => 'Branch'], SyncMasterTypes::options());
    }

    #[Test]
    public function a_pull_keys_branches_by_code_and_reads_their_status(): void
    {
        $this->branches[self::SOURCE_HOST][] = $this->branch(2, ' stp 24 ', 'Sushi Tei Paskal 24', active: false);

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $this->assertSame(['id' => 1, 'code' => 'STP23', 'name' => 'Sushi Tei Paskal 23', 'active' => true], $this->record()->payload);
        $this->assertFalse($this->record('code:STP 24')->payload['active']);
    }

    #[Test]
    public function a_branch_db2_holds_active_with_the_code_is_the_same_and_offers_nothing(): void
    {
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'stp23', 'Sushi Tei Paskal 23');

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(70, $record->target_id);
        $this->assertSame([], $record->availableActions());
        $this->assertNull($record->notes);
    }

    #[Test]
    public function another_name_in_db2_is_a_note_not_a_difference(): void
    {
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'STP23', 'ST Paskal');

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison);
        $this->assertSame(['db2 names it "ST Paskal". Transaction syncs match branches by code, so this does not stop them. The ESB has no API to rename a branch.'], $record->notes);
    }

    #[Test]
    public function a_branch_db2_lacks_is_blocked_with_what_to_do(): void
    {
        $this->branches[self::TARGET_HOST][] = $this->branch(71, 'STP24', 'Sushi Tei Paskal 24');

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Branch "Sushi Tei Paskal 23" (code STP23): db2 has no branch with this code. The ESB has no API to create a branch: create it in db2 with code STP23, then compare again.',
        ], $record->block_reasons);
    }

    #[Test]
    public function a_branch_inactive_in_db2_is_blocked_with_what_to_do(): void
    {
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'STP23', 'Sushi Tei Paskal 23', active: false);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Branch "Sushi Tei Paskal 23" (code STP23) is inactive in db2 (id 70, "Sushi Tei Paskal 23"). Transaction syncs only match active branches. The ESB has no API to change a branch: activate it in db2, then compare again.',
        ], $record->block_reasons);
    }

    #[Test]
    public function two_active_db2_branches_with_the_code_are_blocked(): void
    {
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'STP23', 'Sushi Tei Paskal 23');
        $this->branches[self::TARGET_HOST][] = $this->branch(71, 'stp23', 'Sushi Tei Paskal 23 (lama)');
        $this->branches[self::TARGET_HOST][] = $this->branch(72, 'STP23', 'Arsip', active: false);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Branch "Sushi Tei Paskal 23" (code STP23): db2 has 3 branches with this code: Sushi Tei Paskal 23 (id 70), Sushi Tei Paskal 23 (lama) (id 71), Arsip (id 72, inactive). Transaction syncs need exactly one active branch per code.',
        ], $record->block_reasons);
    }

    #[Test]
    public function one_active_db2_branch_beside_inactive_ones_with_the_code_is_still_matched(): void
    {
        // The transaction syncs read active branches only, so they find it.
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'STP23', 'Sushi Tei Paskal 23');
        $this->branches[self::TARGET_HOST][] = $this->branch(71, 'STP23', 'Lama', active: false);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(70, $record->target_id);
    }

    #[Test]
    public function an_inactive_branch_at_the_source_is_blocked(): void
    {
        $this->branches[self::SOURCE_HOST] = [$this->branch(1, 'STP23', 'Sushi Tei Paskal 23', active: false)];
        $this->branches[self::TARGET_HOST][] = $this->branch(70, 'STP23', 'Sushi Tei Paskal 23');

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
    }

    #[Test]
    public function a_branch_without_a_code_is_blocked(): void
    {
        $this->branches[self::SOURCE_HOST][] = $this->branch(3, '', 'Gudang Pusat');

        $record = $this->compared('no-code:3');

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame(['Branch "Gudang Pusat" has no code in default, and transaction syncs match branches only by code. Give it a code in default, then pull again.'], $record->block_reasons);
    }

    #[Test]
    public function nothing_is_ever_written(): void
    {
        $master = app(BranchMaster::class);
        $target = app(EsbAdapters::class)->for('db2');

        try {
            $master->create($target, ['code' => 'STP23']);
            $this->fail('A branch create must not be sent.');
        } catch (SyncMasterNotWritten $exception) {
            $this->assertStringContainsString('no API', $exception->getMessage());
        }

        $this->expectException(SyncMasterNotWritten::class);
        $master->update($target, 70, ['code' => 'STP23']);
    }
}
