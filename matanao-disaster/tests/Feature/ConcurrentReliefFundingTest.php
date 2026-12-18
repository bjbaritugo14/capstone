<?php

namespace Tests\Feature;

use App\Models\ReliefFundingAllocation;
use App\Models\ReliefFundingBatch;
use App\Services\ReliefFundingService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\ReliefFundingFixtures;
use Tests\TestCase;

class ConcurrentReliefFundingTest extends TestCase
{
    use ReliefFundingFixtures;

    #[DataProvider('budgetScenarios')]
    public function test_concurrent_approvals_do_not_spend_the_same_budget_or_assistance_need_twice(bool $sameBudget): void
    {
        $file = tempnam(sys_get_temp_dir(), 'relief-test-');
        $start = $file.'.start';
        $workers = [];
        $readyFiles = [$file.'.one', $file.'.two'];
        $originalDatabase = config('database.connections.sqlite.database');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $file, 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');

        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $first = $this->officer('dswd');
            $second = $this->officer('dswd');
            $firstBudget = $this->budget();
            $secondBudget = $sameBudget ? $firstBudget : $this->budget();
            $this->assessedReport($first, verified: 1300000);

            foreach ([[$first, $firstBudget], [$second, $secondBudget]] as $index => [$officer, $budget]) {
                $this->actingAs($officer)->post(route('dswd.budget-allocation.generate', $budget))->assertSessionHasNoErrors();
                $batch = ReliefFundingBatch::latest('id')->firstOrFail();
                $this->assertSame(900000, $batch->snapshot['total_proposed']);
                $workers[] = new Process([
                    PHP_BINARY, base_path('tests/Support/approve-relief-funding.php'),
                    (string) $officer->user_id, (string) $batch->id, $readyFiles[$index], $start,
                ], base_path(), [
                    'APP_ENV' => 'testing',
                    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => $file,
                    'DB_URL' => '',
                    'SESSION_DRIVER' => 'array',
                    'CACHE_STORE' => 'array',
                ], timeout: 15);
            }

            DB::beginTransaction();
            DB::table('relief_funding_locks')->where('id', 1)->increment('revision');
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 8;
            while ((! is_file($readyFiles[0]) || ! is_file($readyFiles[1])) && microtime(true) < $deadline) {
                usleep(20000);
                clearstatcache();
                foreach ($workers as $worker) {
                    if (! $worker->isRunning()) {
                        $this->fail($worker->getErrorOutput().$worker->getOutput());
                    }
                }
            }
            foreach ($readyFiles as $ready) {
                $this->assertFileExists($ready);
            }
            touch($start);
            usleep(150000);
            DB::commit();

            $responses = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                $responses[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertEqualsCanonicalizing([302, 422], array_column($responses, 'status'));
            $this->assertSame(1, ReliefFundingAllocation::count());
            $this->assertSame(1, DB::table('relief_funding_transactions')->count());
            $allocation = ReliefFundingAllocation::sole();
            $this->assertSame(900000, $allocation->amount_centavos);
            $this->assertSame(0, app(ReliefFundingService::class)->balance($allocation->budget)['available']);

            if (! $sameBudget) {
                $unsuccessfulBudget = $allocation->budget_id === $firstBudget->id ? $secondBudget : $firstBudget;
                $this->post(route('dswd.budget-allocation.generate', $unsuccessfulBudget))->assertSessionHasNoErrors();
                $fresh = ReliefFundingBatch::latest('id')->firstOrFail();
                $this->assertSame(400000, $fresh->snapshot['total_proposed']);
                $this->post(route('dswd.budget-allocation.approve', $fresh))->assertSessionHasNoErrors();
                $this->assertSame(1300000, (int) ReliefFundingAllocation::sum('amount_centavos'));
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => $originalDatabase]);
            foreach ([$file, $start, ...$readyFiles] as $temporaryFile) {
                if (is_file($temporaryFile)) {
                    unlink($temporaryFile);
                }
            }
        }
    }

    public static function budgetScenarios(): array
    {
        return ['same funding budget' => [true], 'overlapping budgets funding the same need' => [false]];
    }
}
