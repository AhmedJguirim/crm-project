<?php

namespace App\Console\Commands;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Reports;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Support\Benchmark\BenchmarkDatabase;
use App\Support\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;

/**
 * Times the key pages and the dashboard / reports widgets of the benchmark organization, signed in as its owner. Pages
 * go through the HTTP kernel in this process (GET only, no session or `Login` event of its own) and every widget is
 * rendered the way its lazy-load request would. It is read-only, runs only on the benchmark database (see
 * `BenchmarkDatabase`), and the guard is its first statement: no query goes out before it. The times are server-side in
 * one warm process (framework boot is not included), so they are a floor for what a browser sees.
 */
class BenchmarkPagesCommand extends Command
{
    private const int SLOW_MS = 300;

    protected $signature = 'bench:pages
        {--runs=3 : Timed runs per page and widget, after one untimed warm-up (1 to 20)}';

    protected $description = 'Time the key pages and dashboard widgets of the benchmark organization (benchmark database only)';

    public function handle(): int
    {
        if (! BenchmarkDatabase::isSafeTarget()) {
            $this->error('Refusing to time the pages: it runs only with --env=benchmark on the srw-crm-bench database with sync queues (found '.BenchmarkDatabase::describeTarget().'). Run php artisan config:clear and check .env.benchmark.');

            return self::FAILURE;
        }

        $runs = $this->runs();

        if ($runs === null) {
            $this->error('The --runs option must be a whole number from 1 to 20.');

            return self::FAILURE;
        }

        $organization = Organization::query()->whereRelation('owner', 'email', BenchmarkDatabase::OWNER_EMAIL)->first();

        if (! $organization) {
            $this->error('No benchmark organization found (owner '.BenchmarkDatabase::OWNER_EMAIL.'). Seed it first with php artisan --env=benchmark db:seed --class=VolumeBenchmarkSeeder --no-interaction.');

            return self::FAILURE;
        }

        try {
            app(TenantContext::class)->run($organization->id, function () use ($organization, $runs): void {
                $this->runBenchmark($organization, $runs);
            });
        } finally {
            app('auth')->guard('web')->forgetUser();
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return self::SUCCESS;
    }

    private function runs(): ?int
    {
        $option = $this->option('runs');

        if (! is_string($option) || preg_match('/^[0-9]{1,2}\z/', $option) !== 1) {
            return null;
        }

        $runs = (int) $option;

        return $runs >= 1 && $runs <= 20 ? $runs : null;
    }

    private function runBenchmark(Organization $organization, int $runs): void
    {
        $owner = $organization->owner;

        $contacts = Contact::query()->count();
        $companies = Company::query()->count();
        $deals = Deal::query()->count();
        $activities = Activity::query()->count();

        $this->line("{$organization->name} (#{$organization->id}): {$contacts} contacts, {$companies} companies, {$deals} deals, {$activities} activities.");
        $this->line('PHP '.PHP_VERSION.', APP_DEBUG '.(config('app.debug') ? 'on' : 'off').', OPcache '.(filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN) ? 'on' : 'off').", signed in as {$owner->email} (Owner).");
        $this->line("Times are server-side in one warm process: each row runs once untimed (queries and SQL ms come from that run), then {$runs} timed runs; framework boot is not included.");

        app('auth')->guard('web')->setUser($owner);
        app('auth')->shouldUse('web');

        $pageRows = array_map(
            fn (array $page): array => $this->pageRow($page['label'], $page['url'], $runs),
            $this->pages($organization),
        );

        $this->newLine();
        $this->line('Pages');
        $this->table(['Page', 'Status', 'Median ms', 'Max ms', 'Queries', 'SQL ms', 'Over 300 ms'], $pageRows);

        Filament::setTenant($organization);

        $errors = [];
        $widgetRows = [
            ...$this->widgetRows('Dashboard', app(Dashboard::class)->getWidgets(), $runs, $errors),
            ...$this->widgetRows('Reports', app(Reports::class)->getWidgets(), $runs, $errors),
        ];

        $this->newLine();
        $this->line('Widgets');
        $this->table(['Widget', 'Page', 'Median ms', 'Max ms', 'Queries', 'SQL ms', 'Over 300 ms'], $widgetRows);

        if ($errors !== []) {
            $this->newLine();
            $this->line('Widget errors:');

            foreach ($errors as $error) {
                $this->line($error);
            }
        }

        $slow = count(array_filter([...$pageRows, ...$widgetRows], fn (array $row): bool => $row[6] === 'yes'));

        $this->line('Timed '.count($pageRows).' pages and '.count($widgetRows)." widgets, {$runs} runs each after one warm-up. Over 300 ms: {$slow}.");
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function pages(Organization $organization): array
    {
        $pages = [
            ['Contacts list', ContactResource::getUrl('index', tenant: $organization)],
            ['Contacts list, search "Bench Contact 05"', $this->withQuery(ContactResource::getUrl('index', tenant: $organization), ['search' => 'Bench Contact 05'])],
            ['Contacts list, status Lead', $this->withQuery(ContactResource::getUrl('index', tenant: $organization), ['filters' => ['status' => ['values' => ['lead']]]])],
            ['Companies list', CompanyResource::getUrl('index', tenant: $organization)],
            ['Companies list, search "Bench Company 01"', $this->withQuery(CompanyResource::getUrl('index', tenant: $organization), ['search' => 'Bench Company 01'])],
            ['Deals list', DealResource::getUrl('index', tenant: $organization)],
            ['Deals list, search "Bench Deal 01"', $this->withQuery(DealResource::getUrl('index', tenant: $organization), ['search' => 'Bench Deal 01'])],
            ['Deals list, status Open', $this->withQuery(DealResource::getUrl('index', tenant: $organization), ['filters' => ['status' => ['value' => 'open']]])],
            ['Deal board', DealResource::getUrl('pipeline', tenant: $organization)],
            ['Tasks list', TaskResource::getUrl('index', tenant: $organization)],
            ['Tasks list, overdue', $this->withQuery(TaskResource::getUrl('index', tenant: $organization), ['filters' => ['overdue' => ['isActive' => 1]]])],
            ['Invoices list', InvoiceResource::getUrl('index', tenant: $organization)],
            ['Invoices list, overdue', $this->withQuery(InvoiceResource::getUrl('index', tenant: $organization), ['filters' => ['overdue' => ['isActive' => 1]]])],
        ];

        $contact = Contact::query()->withCount('activities')->orderByDesc('activities_count')->orderBy('id')->first();

        if ($contact) {
            $pages[] = ["Contact view: {$contact->name}", ContactResource::getUrl('view', ['record' => $contact], tenant: $organization)];
        }

        $company = Company::query()->withCount('contacts')->orderByDesc('contacts_count')->orderBy('id')->first();

        if ($company) {
            $pages[] = ["Company page: {$company->name}", CompanyResource::getUrl('edit', ['record' => $company], tenant: $organization)];
        }

        $deal = Deal::query()->withCount('activities')->orderByDesc('activities_count')->orderBy('id')->first();

        if ($deal) {
            $pages[] = ["Deal view: {$deal->title}", DealResource::getUrl('view', ['record' => $deal], tenant: $organization)];
        }

        $pages[] = ['Dashboard (page shell)', Dashboard::getUrl(tenant: $organization)];
        $pages[] = ['Reports (page shell)', Reports::getUrl(tenant: $organization)];

        return array_map(fn (array $page): array => ['label' => $page[0], 'url' => $page[1]], $pages);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function withQuery(string $url, array $query): string
    {
        return $url.'?'.http_build_query($query);
    }

    /**
     * @return array{string, int, int, int, int, int, string}
     */
    private function pageRow(string $label, string $url, int $runs): array
    {
        $kernel = app(Kernel::class);

        $measured = $this->measure(function () use ($kernel, $url): int {
            $request = Request::createFromBase(SymfonyRequest::create($url, 'GET'));
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response->getStatusCode();
        }, $runs);

        return [$label, $measured['result'], $measured['medianMs'], $measured['maxMs'], $measured['queries'], $measured['sqlMs'], $this->slowFlag($measured['medianMs'])];
    }

    /**
     * @param  array<int, class-string>  $widgets
     * @param  array<int, string>  $errors
     * @return list<array{string, string, int|string, int|string, int|string, int|string, string}>
     */
    private function widgetRows(string $page, array $widgets, int $runs, array &$errors): array
    {
        $rows = [];

        foreach ($widgets as $widget) {
            try {
                $measured = $this->measure(fn (): mixed => Livewire::mount($widget), $runs);
            } catch (Throwable $exception) {
                $errors[] = class_basename($widget).': '.Str::limit(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '', 120);
                $rows[] = [class_basename($widget), $page, 'error', '-', '-', '-', '-'];

                continue;
            }

            $rows[] = [class_basename($widget), $page, $measured['medianMs'], $measured['maxMs'], $measured['queries'], $measured['sqlMs'], $this->slowFlag($measured['medianMs'])];
        }

        return $rows;
    }

    private function slowFlag(int $medianMs): string
    {
        return $medianMs > self::SLOW_MS ? 'yes' : 'no';
    }

    /**
     * One untimed warm-up with the query log on (it gives the statement count and their summed time), then the timed
     * runs with the log off so that logging does not inflate the times.
     *
     * @return array{queries: int, sqlMs: int, medianMs: int, maxMs: int, result: mixed}
     */
    private function measure(Closure $run, int $runs): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $result = $run();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $times = [];

        for ($i = 0; $i < $runs; $i++) {
            $start = hrtime(true);
            $run();
            $times[] = (hrtime(true) - $start) / 1e6;
        }

        sort($times);

        return [
            'queries' => count($log),
            'sqlMs' => (int) round(array_sum(array_map(fn (array $entry): float => (float) $entry['time'], $log))),
            'medianMs' => (int) round($times[intdiv(count($times) - 1, 2)]),
            'maxMs' => (int) round(max($times)),
            'result' => $result,
        ];
    }
}
