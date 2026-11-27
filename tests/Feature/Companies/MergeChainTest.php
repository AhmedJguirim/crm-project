<?php

use App\Enums\ImportMode;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Jobs\ProcessCompanyImportJob;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use App\Services\Companies\CompanyMatcher;
use App\Services\Companies\CompanyMerger;
use App\Support\MergedRecordText;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-27 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olive Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex', 'website' => 'globex.test']);
    $this->mid = Company::factory()->mergedInto($this->globex)->create(['name' => 'Globex Mid', 'website' => 'globex-mid.test']);
    $this->old = Company::factory()->mergedInto($this->mid)->create(['name' => 'Globex Old', 'website' => 'globex-old.test']);

    $this->importFile = function (string $content, ImportMode $mode): DatabaseNotification {
        $path = 'company-imports/test-'.uniqid().'.csv';
        Storage::disk('local')->put($path, $content);
        DatabaseNotification::query()->delete();

        ProcessCompanyImportJob::dispatchSync($path, $this->org->id, $this->owner->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->owner->id)->latest('created_at')->firstOrFail();
    };
});

it('keeps the first link after a real two-step merge and names the final survivor', function () {
    $old = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Old', 'website' => 'real-old.test']);
    $mid = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Mid', 'website' => 'real-mid.test']);
    $final = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Final', 'website' => 'real-final.test']);

    app(CompanyMerger::class)->merge($mid, $old, [], $this->owner);
    app(CompanyMerger::class)->merge($final, $mid->fresh(), [], $this->owner);

    $old = Company::withTrashed()->find($old->id);

    expect($old->merged_into_id)->toBe($mid->id)
        ->and(MergedRecordText::finalSurvivor($old)?->is($final))->toBeTrue()
        ->and(MergedRecordText::survivor($old))->toBe("Real Final (id {$final->id})");
});

it('points the edit page of a chained company to the final survivor and refuses a forced save', function () {
    Livewire::test(EditCompany::class, ['record' => $this->old->id])
        ->assertOk()
        ->assertSee('Merged into Globex. This record is read-only.')
        ->assertActionVisible('mergedInto')
        ->assertActionHasLabel('mergedInto', 'Merged into Globex')
        ->assertActionHasUrl('mergedInto', CompanyResource::getUrl('edit', ['record' => $this->globex]))
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Globex Old was merged into Globex and can't be edited."));

    expect(Company::withTrashed()->find($this->old->id)->name)->toBe('Globex Old');
});

it('names the final survivor in the company import by id', function () {
    $count = Company::withTrashed()->count();

    $notification = ($this->importFile)("id,name\n{$this->old->id},X\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain("Row 1: The company with id {$this->old->id} was merged into Globex (id {$this->globex->id}). Use that company instead.")
        ->and(Company::withTrashed()->count())->toBe($count)
        ->and(Company::withTrashed()->find($this->old->id)->name)->toBe('Globex Old');
});

it('names the final survivor in the company matcher', function () {
    $match = CompanyMatcher::forOrganization($this->org->id)->match('Globex Old', null);

    expect($match->isFailed())->toBeTrue()
        ->and($match->reason)->toBe("The company Globex Old was merged into Globex (id {$this->globex->id}). Use that company instead.");
});

it('names nothing from another organization when a chain hop leaves the organization', function () {
    $other = Organization::factory()->create();
    $secret = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Zara Secret']);
    $mid = Company::factory()->mergedInto($secret)->create(['organization_id' => $this->org->id, 'name' => 'Mid Corrupt']);
    $old = Company::factory()->mergedInto($mid)->create(['name' => 'Old Corrupt']);

    expect(MergedRecordText::finalSurvivor($old))->toBeNull()
        ->and(MergedRecordText::survivor($old))->toBe('another company');

    Livewire::test(EditCompany::class, ['record' => $old->id])
        ->assertDontSee('Zara Secret')
        ->assertSee('This record was merged and is read-only.')
        ->assertActionHidden('mergedInto');
});
