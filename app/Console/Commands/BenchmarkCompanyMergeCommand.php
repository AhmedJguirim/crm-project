<?php

namespace App\Console\Commands;

use App\Enums\DealStatus;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Services\Companies\CompanyMerger;
use App\Services\Deals\DefaultPipeline;
use App\Support\Benchmark\BenchmarkDatabase;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Factories\Sequence as FactorySequence;
use Illuminate\Support\Facades\DB;

/**
 * Times `CompanyMerger::merge()` on a company with many activities, deals and contacts, for several sizes, to fix the
 * number of moved rows up to which the merge may run inside a request. It runs only on the benchmark database (see
 * `BenchmarkDatabase`; the guard is its first statement, so no query goes out before it) and saves nothing: each size is
 * built in a transaction, each timed merge runs in a savepoint, and both are rolled back. Jobs queued after commit die
 * with the rolled-back transaction, so the timing is the request-side cost, as in production.
 */
class BenchmarkCompanyMergeCommand extends Command
{
    private const array DEFAULT_SIZES = [500, 2000, 5000, 10000, 20000];

    private const int MAX_ROWS = 50000;

    private const int MAX_RUNS = 10;

    protected $signature = 'bench:company-merge
        {--rows=* : Moved rows (activities + deals) of the loser; repeat for several sizes}
        {--runs=3 : Merges timed per size}';

    protected $description = 'Time the merge of two companies on a loser with many rows (benchmark database only, nothing is saved)';

    public function handle(): int
    {
        if (! BenchmarkDatabase::isSafeTarget()) {
            $this->error('Refusing to run the company merge benchmark: it runs only with --env=benchmark on the srw-crm-bench database with sync queues (found '.BenchmarkDatabase::describeTarget().'). Run php artisan config:clear and check .env.benchmark.');

            return self::FAILURE;
        }

        $sizes = $this->sizes();
        $runs = $this->runs();

        if ($sizes === null || $runs === null) {
            $this->error('--rows takes whole numbers from 1 to 50000 and --runs from 1 to 10.');

            return self::FAILURE;
        }

        $organization = Organization::query()->whereRelation('owner', 'email', BenchmarkDatabase::OWNER_EMAIL)->first();

        if (! $organization) {
            $this->error('No benchmark organization found (owner '.BenchmarkDatabase::OWNER_EMAIL.'). Seed it first with php artisan --env=benchmark db:seed --class=VolumeBenchmarkSeeder --no-interaction.');

            return self::FAILURE;
        }

        $rows = app(TenantContext::class)->run($organization->id, fn (): array => array_map(
            fn (int $size): array => $this->benchmarkSize($organization, $size, $runs),
            $sizes,
        ));

        $this->table(['Moved rows', 'Activities', 'Deals', 'Linked contacts', 'Build ms', 'Merge median ms', 'Merge min ms', 'Merge max ms', 'Queries per merge'], $rows);
        $this->line('Nothing was saved: every run was rolled back.');

        return self::SUCCESS;
    }

    /**
     * @return array<int, int>|null null when a value is not a whole number from 1 to 50000
     */
    private function sizes(): ?array
    {
        $values = (array) $this->option('rows');

        if ($values === []) {
            return self::DEFAULT_SIZES;
        }

        $sizes = [];

        foreach ($values as $value) {
            $size = $this->wholeNumber($value, self::MAX_ROWS);

            if ($size === null) {
                return null;
            }

            $sizes[] = $size;
        }

        return $sizes;
    }

    private function runs(): ?int
    {
        return $this->wholeNumber($this->option('runs'), self::MAX_RUNS);
    }

    private function wholeNumber(mixed $value, int $max): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        if (preg_match('/^[1-9][0-9]{0,5}\z/', (string) $value) !== 1) {
            return null;
        }

        return (int) $value <= $max ? (int) $value : null;
    }

    /**
     * Builds the two companies and the loser's rows in one transaction, times the merge `$runs` times, and rolls
     * everything back.
     *
     * @return array{int, int, int, int, int, int, int, int, int}
     */
    private function benchmarkSize(Organization $organization, int $size, int $runs): array
    {
        $activityCount = intdiv($size * 4, 5);
        $dealCount = $size - $activityCount;

        DB::beginTransaction();

        try {
            $buildStart = hrtime(true);
            [$survivor, $loser, $contactCount] = $this->build($organization, $size, $activityCount, $dealCount);
            $buildMs = (int) round((hrtime(true) - $buildStart) / 1e6);

            $times = [];
            $queries = 0;

            for ($run = 0; $run < $runs; $run++) {
                [$times[], $queries] = $this->timeMerge($organization, $survivor, $loser);
            }
        } finally {
            DB::rollBack();
        }

        sort($times);

        return [$size, $activityCount, $dealCount, $contactCount, $buildMs, $times[intdiv(count($times), 2)], $times[0], $times[count($times) - 1], $queries];
    }

    /**
     * @return array{Company, Company, int}
     */
    private function build(Organization $organization, int $size, int $activityCount, int $dealCount): array
    {
        $survivor = Company::factory()->create(['organization_id' => $organization->id, 'name' => 'Bench survivor']);
        $loser = Company::factory()->create(['organization_id' => $organization->id, 'name' => "Bench loser {$size}"]);

        $contactIds = Contact::query()->orderBy('id')->limit(max(1, intdiv($size, 10)))->pluck('id')->all();
        $loser->contacts()->attach($contactIds);

        $onlyOnCompany = intdiv($activityCount, 2);
        $stageId = DefaultPipeline::stageOfType($organization->id, DealStatus::Open)->getKey();

        Activity::factory()->count($onlyOnCompany)->onlyOnCompany($loser)->state(['user_id' => $organization->created_by])->create();
        Activity::factory()->count($activityCount - $onlyOnCompany)
            ->state(['organization_id' => $organization->id, 'company_id' => $loser->id, 'user_id' => $organization->created_by])
            ->state(new FactorySequence(...array_map(fn (int $id): array => ['contact_id' => $id], $contactIds)))
            ->create();
        Deal::factory()->count($dealCount)
            ->state(['organization_id' => $organization->id, 'company_id' => $loser->id, 'created_by' => $organization->created_by, 'pipeline_stage_id' => $stageId])
            ->state(new FactorySequence(...array_map(fn (int $id): array => ['contact_id' => $id], $contactIds)))
            ->create();

        return [$survivor, $loser, count($contactIds)];
    }

    /**
     * One merge in a savepoint that is always rolled back, so the loser is live again for the next run.
     *
     * @return array{int, int} milliseconds and the number of queries
     */
    private function timeMerge(Organization $organization, Company $survivor, Company $loser): array
    {
        $queries = 0;
        $counting = false;
        DB::listen(function () use (&$queries, &$counting): void {
            if ($counting) {
                $queries++;
            }
        });

        DB::beginTransaction();

        try {
            $survivor->refresh();
            $loser->refresh();

            $counting = true;
            $start = hrtime(true);
            app(CompanyMerger::class)->merge($survivor, $loser, [], $organization->owner);
            $ms = (int) round((hrtime(true) - $start) / 1e6);
            $counting = false;
        } finally {
            $counting = false;
            DB::rollBack();
        }

        return [$ms, $queries];
    }
}
