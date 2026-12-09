<?php

use App\Enums\OrganizationRole;
use App\Jobs\ExportQuotesJob;
use App\Jobs\Middleware\ReleasesImportExportSlot;
use App\Jobs\Middleware\WithTenantContext;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Support\TemporaryFile;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Storage::fake('local');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();

    $this->quote = fn (string $number, array $attributes = []): Quote => Quote::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'company_id' => Company::factory()->create(['organization_id' => $this->org->id])->id,
        'created_by' => $this->user->id,
        'quote_number' => $number,
        ...$attributes,
    ]);

    $this->exportRows = function (array $ids, string $format = 'xlsx', ?int $organizationId = null): array {
        DatabaseNotification::query()->delete();
        ExportQuotesJob::dispatchSync($ids, $organizationId ?? $this->org->id, $this->user->id, $format, "quotes-2026-12-09.{$format}");

        $files = Storage::disk('local')->files('exports');

        if ($files === []) {
            return [];
        }

        return SimpleExcelReader::create(Storage::disk('local')->path($files[0]), $format)->getRows()->all();
    };
});

it('tells the user the export is ready with a signed download link', function () {
    $ids = [($this->quote)('Q-A')->id, ($this->quote)('Q-B')->id, ($this->quote)('Q-C')->id];

    ($this->exportRows)($ids);

    $notification = DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    $url = $notification->data['actions'][0]['url'];
    $file = basename(Storage::disk('local')->files('exports')[0]);

    expect($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('3 quotes')
        ->and($notification->data['actions'][0]['label'])->toBe('Download')
        ->and($file)->toMatch('/^quotes-o'.$this->org->id.'-u'.$this->user->id.'-[A-Za-z0-9]{40}\.xlsx$/')
        ->and($url)->toContain('signature=')
        ->and($url)->toContain('name=quotes-2026-12-09.xlsx');

    $this->actingAs($this->user)->get($url)->assertOk()->assertDownload('quotes-2026-12-09.xlsx');
});

it('says "1 quote" for a single quote', function () {
    ($this->exportRows)([($this->quote)('Q-A')->id], 'csv');

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toBe('1 quote');
});

it('writes the quotes in the order of the given ids and skips missing ids', function () {
    $q1 = ($this->quote)('Q-1');
    ($this->quote)('Q-2');
    $q3 = ($this->quote)('Q-3');

    $rows = ($this->exportRows)([$q3->id, 999999, $q1->id]);

    expect(array_column($rows, 'number'))->toBe(['Q-3', 'Q-1'])
        ->and(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toBe('2 quotes');
});

it('reads the quotes in chunks of 500 and keeps the order across chunks', function () {
    $ids = [];

    foreach (range(1, 503) as $number) {
        $ids[] = Quote::factory()->create([
            'organization_id' => $this->org->id,

            'quote_number' => sprintf('Q-%03d', $number),
        ])->id;
    }

    $rows = ($this->exportRows)(array_reverse($ids), 'csv');

    expect($rows)->toHaveCount(503)
        ->and($rows[0]['number'])->toBe('Q-503')
        ->and($rows[502]['number'])->toBe('Q-001');
});

it('exports only quotes of its organization, whatever ids it is given', function () {
    $mine = ($this->quote)('Q-MINE');
    $other = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $theirs = Quote::factory()->create(['organization_id' => $other->id, 'quote_number' => 'Q-GLOBEX']);

    $rows = ($this->exportRows)([$mine->id, $theirs->id]);

    expect(array_column($rows, 'number'))->toBe(['Q-MINE'])
        ->and(json_encode($rows))->not->toContain('Q-GLOBEX');
});

it('filters by its own organization even when another tenant is the one in use', function () {
    $mine = ($this->quote)('Q-MINE');
    $other = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $theirs = Quote::factory()->create(['organization_id' => $other->id, 'quote_number' => 'Q-GLOBEX']);
    $other->members()->attach($this->user->id, ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($this->user);
    Filament::setTenant($other);

    $rows = ($this->exportRows)([$mine->id, $theirs->id]);

    expect(array_column($rows, 'number'))->toBe(['Q-MINE']);
});

it('gives no link and keeps no file when the user is no longer allowed to export', function () {
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $id = ($this->quote)('Q-A')->id;
    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    DatabaseNotification::query()->delete();

    ExportQuotesJob::dispatchSync([$id], $this->org->id, $admin->id, 'csv', 'quotes.csv');

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $admin->id)->count())->toBe(0);
});

it('writes the headers with the timezone of the organization and the dates in it', function () {
    $this->org->update(['timezone' => 'Pacific/Auckland']);
    $quote = ($this->quote)('Q-A');
    $quote->forceFill(['created_at' => '2026-07-01 22:30:00'])->saveQuietly();

    $rows = ($this->exportRows)([$quote->id], 'csv');

    expect(array_keys($rows[0]))->toContain('converted at (Pacific/Auckland)', 'created at (Pacific/Auckland)', 'updated at (Pacific/Auckland)')
        ->and($rows[0]['created at (Pacific/Auckland)'])->toBe('02-07-2026 10:30')
        ->and(Filament::getTenant())->toBeNull();
});

it('falls back to UTC when the timezone of the organization is not valid', function () {
    $this->org->forceFill(['timezone' => 'Mars/Olympus'])->saveQuietly();

    $rows = ($this->exportRows)([($this->quote)('Q-A')->id]);

    expect(array_keys($rows[0]))->toContain('created at (UTC)');
});

it('writes the converted invoice number', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'invoice_number' => 'INV-2026-0007']);
    $quote = ($this->quote)('Q-A', ['converted_invoice_id' => $invoice->id, 'converted_at' => now()]);

    $rows = ($this->exportRows)([$quote->id], 'csv');

    expect($rows[0]['converted invoice'])->toBe('INV-2026-0007')
        ->and($rows[0]['converted invoice id'])->toBe((string) $invoice->id);
});

it('neutralises a formula in a quote number in the file', function () {
    $rows = ($this->exportRows)([($this->quote)('=HYPERLINK("http://evil.test","x")')->id], 'csv');

    expect($rows[0]['number'])->toBe('\'=HYPERLINK("http://evil.test","x")');
});

it('leaves no temporary file behind', function () {
    $directory = sys_get_temp_dir().'/crm-export-tmp-'.uniqid();
    mkdir($directory);
    TemporaryFile::useDirectory($directory);

    ($this->exportRows)([($this->quote)('Q-A')->id], 'csv');

    $left = glob("{$directory}/*");
    TemporaryFile::useDirectory(null);
    rmdir($directory);

    expect($left)->toBe([]);
});

it('tells the user when the export fails', function () {
    (new ExportQuotesJob([1], $this->org->id, $this->user->id, 'xlsx', 'quotes.xlsx'))->failed(new RuntimeException('boom'));

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['title'])->toBe('Export failed');
});

it('runs on a queue a Horizon supervisor listens to, inside the tenant context of its organization', function () {
    $job = new ExportQuotesJob([1], $this->org->id, $this->user->id, 'xlsx', 'quotes.xlsx');
    $supervisor = collect(config('horizon.defaults'))->first(fn (array $supervisor): bool => in_array($job->queue, $supervisor['queue'], true));

    expect($job->queue)->toBe('exports')
        ->and($job->connection)->toBe(config('queue.long_running_connection'))
        ->and($supervisor['timeout'])->toBeGreaterThan($job->timeout)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->tries)->toBe(1)
        ->and($job->middleware())->toHaveCount(2)
        ->and($job->middleware()[0])->toBeInstanceOf(ReleasesImportExportSlot::class)
        ->and($job->middleware()[1])->toBeInstanceOf(WithTenantContext::class);
});

it('exports the relations of the quotes without a query per quote', function () {
    $ids = [];

    foreach (range(1, 6) as $number) {
        $ids[] = ($this->quote)("Q-{$number}")->id;
    }

    DB::enableQueryLog();
    ($this->exportRows)($ids, 'csv');
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    foreach (['contacts' => 1, 'companies' => 1, 'users' => 2] as $table => $expected) {
        expect($queries->filter(fn (string $query): bool => str_contains($query, "from \"{$table}\" where \"{$table}\".\"id\" in"))->count())->toBe($expected, $table);
    }
});
