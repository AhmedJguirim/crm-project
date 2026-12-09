<?php

use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Jobs\ExportQuotesJob;
use App\Models\Quote;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Queue::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'Pacific/Auckland']);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };

    $this->quote = fn (string $number, string $issuedAt, QuoteStatus $status = QuoteStatus::Draft): Quote => Quote::factory()->create([
        'organization_id' => $this->org->id,

        'created_by' => $this->owner->id,
        'quote_number' => $number,
        'issued_at' => $issuedAt,
        'status' => $status,
    ]);

    $this->first = ($this->quote)('Q-2026-0001', '2026-11-01');
    $this->second = ($this->quote)('Q-2026-0002', '2026-11-02', QuoteStatus::Sent);
    $this->third = ($this->quote)('Q-2026-0003', '2026-11-03', QuoteStatus::Accepted);

    $this->pushedJob = function (): array {
        return Queue::pushed(ExportQuotesJob::class)
            ->map(fn (ExportQuotesJob $job): array => (fn (): array => [
                'ids' => $this->quoteIds,
                'organization' => $this->organizationId,
                'user' => $this->userId,
                'format' => $this->format,
                'name' => $this->downloadName,
            ])->call($job))
            ->values()
            ->all();
    };
});

describe('an admin', function () {
    beforeEach(function () {
        $this->admin = ($this->actAs)(OrganizationRole::Admin);
    });

    it('exports what the list shows, in its default order', function () {
        Livewire::test(ListQuotes::class)
            ->callAction('exportQuotes', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Export queued');

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toBe([$this->third->id, $this->second->id, $this->first->id])
            ->and($jobs[0]['organization'])->toBe($this->org->id)
            ->and($jobs[0]['user'])->toBe($this->admin->id)
            ->and($jobs[0]['format'])->toBe('csv');
    });

    it('follows the status filter', function () {
        Livewire::test(ListQuotes::class)
            ->filterTable('status', [QuoteStatus::Sent->value])
            ->callAction('exportQuotes', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->second->id]);
    });

    it('exports only the quotes of the organization in use', function () {
        Quote::factory()->create(['organization_id' => User::factory()->withPersonalOrganization()->create()->personalOrganization()->id, 'quote_number' => 'Q-GLOBEX']);

        Livewire::test(ListQuotes::class)->callAction('exportQuotes', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->third->id, $this->second->id, $this->first->id]);
    });

    it('names the file with the local date of the organization', function () {
        $this->travelTo(CarbonImmutable::parse('2026-10-06 22:30:00', 'UTC'));

        Livewire::test(ListQuotes::class)->callAction('exportQuotes', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['name'])->toBe('quotes-2026-10-07.csv');
    });

    it('defaults to Excel and refuses another format', function () {
        Livewire::test(ListQuotes::class)
            ->mountAction('exportQuotes')
            ->assertSchemaStateSet(['format' => ExportFormat::Xlsx])
            ->setActionData(['format' => 'pdf'])
            ->callMountedAction()
            ->assertHasActionErrors(['format']);

        Queue::assertNotPushed(ExportQuotesJob::class);
    });

    it('warns when there is nothing to export', function () {
        Livewire::test(ListQuotes::class)
            ->searchTable('nobody matches this')
            ->callAction('exportQuotes', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Nothing to export.');

        Queue::assertNotPushed(ExportQuotesJob::class);
    });

    it('exports the selected quotes', function () {
        Livewire::test(ListQuotes::class)
            ->callTableBulkAction('exportSelected', [$this->first, $this->third], ['format' => ExportFormat::Csv->value])
            ->assertNotified('Export queued');

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toEqualCanonicalizing([$this->first->id, $this->third->id])
            ->and($jobs[0]['format'])->toBe('csv');
    });

    it('exports nothing of another organization when the selection is forged', function () {
        $foreign = Quote::factory()->create(['organization_id' => User::factory()->withPersonalOrganization()->create()->personalOrganization()->id, 'quote_number' => 'Q-GLOBEX']);

        Livewire::test(ListQuotes::class)
            ->set('isTrackingDeselectedTableRecords', false)
            ->set('selectedTableRecords', [(string) $this->first->id, (string) $foreign->id])
            ->set('deselectedTableRecords', [])
            ->call('mountAction', 'exportSelected', [], ['table' => true, 'bulk' => true])
            ->fillForm(['format' => ExportFormat::Csv->value])
            ->callMountedAction();

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toBe([$this->first->id])
            ->and($jobs[0]['ids'])->not->toContain($foreign->id);
    });

    it('writes a file with only the selected quotes', function () {
        Storage::fake('local');

        Livewire::test(ListQuotes::class)
            ->set('isTrackingDeselectedTableRecords', false)
            ->set('selectedTableRecords', [(string) $this->first->id, (string) $this->third->id])
            ->set('deselectedTableRecords', [])
            ->call('mountAction', 'exportSelected', [], ['table' => true, 'bulk' => true])
            ->fillForm(['format' => ExportFormat::Csv->value])
            ->callMountedAction();

        Queue::pushed(ExportQuotesJob::class)->sole()->handle();

        $file = Storage::disk('local')->files('exports')[0];
        $rows = SimpleExcelReader::create(Storage::disk('local')->path($file), 'csv')->getRows()->all();

        expect(array_column($rows, 'number'))->toEqualCanonicalizing(['Q-2026-0001', 'Q-2026-0003']);
    });

    it('refuses a third export while two are queued for the same user', function () {
        ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $this->admin->id, 'slot-a');
        ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $this->admin->id, 'slot-b');

        Livewire::test(ListQuotes::class)
            ->callAction('exportQuotes', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Export not queued');

        Queue::assertNotPushed(ExportQuotesJob::class);
    });

    it('logs the queued export without a name', function () {
        $log = fakeSecurityLog();

        Livewire::test(ListQuotes::class)->callAction('exportQuotes', ['format' => ExportFormat::Csv->value]);

        $line = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');

        expect($line['context']['list'])->toBe('quotes')
            ->and($line['context']['format'])->toBe('csv')
            ->and($line['context']['rows'])->toBe(3)
            ->and(json_encode($line['context']))->not->toContain('Q-2026');
    });
});

describe('the owner', function () {
    it('exports too', function () {
        $this->actingAs($this->owner);
        Filament::setTenant($this->org);

        Livewire::test(ListQuotes::class)
            ->assertActionVisible('exportQuotes')
            ->assertTableBulkActionVisible('exportSelected')
            ->callAction('exportQuotes', ['format' => ExportFormat::Xlsx->value]);

        Queue::assertPushed(ExportQuotesJob::class, 1);
    });
});

describe('a member or a viewer', function () {
    it('sees neither export action', function (OrganizationRole $role) {
        ($this->actAs)($role);

        Livewire::test(ListQuotes::class)
            ->assertActionHidden('exportQuotes')
            ->assertTableBulkActionHidden('exportSelected');
    })->with([OrganizationRole::Member, OrganizationRole::Viewer]);

    it('is refused when calling the actions anyway', function (OrganizationRole $role) {
        ($this->actAs)($role);

        Livewire::test(ListQuotes::class)
            ->call('mountAction', 'exportQuotes', [], [])
            ->assertActionNotMounted()
            ->call('callMountedAction');

        Livewire::test(ListQuotes::class)
            ->set('selectedTableRecords', [$this->first->getKey()])
            ->call('mountAction', 'exportSelected', [], ['table' => true, 'bulk' => true])
            ->assertActionNotMounted()
            ->call('callMountedAction');

        Queue::assertNotPushed(ExportQuotesJob::class);
    })->with([OrganizationRole::Member, OrganizationRole::Viewer]);
});
