<?php

use App\Enums\ImportMode;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Jobs\ProcessContactImportJob;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use App\Support\MergedRecordText;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

const CHAIN_SUBHEADING = 'Merged into Carla Final. This record is read-only.';
const CHAIN_FALLBACK_SUBHEADING = 'This record was merged and is read-only.';

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-27 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olive Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->carla = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Carla Final', 'email' => 'carla@example.test']);
    $this->bea = Contact::factory()->mergedInto($this->carla)->create(['name' => 'Bea Middle', 'email' => 'bea@example.test']);
    $this->al = Contact::factory()->mergedInto($this->bea)->create(['name' => 'Al First', 'email' => 'al@example.test']);

    $this->importFile = function (string $content, ImportMode $mode): DatabaseNotification {
        $path = 'contact-imports/test-'.uniqid().'.csv';
        Storage::disk('local')->put($path, $content);
        DatabaseNotification::query()->delete();

        ProcessContactImportJob::dispatchSync($path, $this->org->id, $this->owner->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->owner->id)->latest('created_at')->firstOrFail();
    };
});

it('keeps the first link after a real two-step merge and names the final survivor', function () {
    $al = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Al', 'email' => 'real-al@example.test']);
    $bea = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Bea', 'email' => 'real-bea@example.test']);
    $carla = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Real Carla', 'email' => 'real-carla@example.test']);

    app(ContactMerger::class)->merge($bea, $al, [], $this->owner);
    app(ContactMerger::class)->merge($carla, $bea->fresh(), [], $this->owner);

    $al = Contact::withTrashed()->find($al->id);

    expect($al->merged_into_id)->toBe($bea->id)
        ->and(MergedRecordText::finalSurvivor($al)?->is($carla))->toBeTrue()
        ->and(MergedRecordText::survivor($al))->toBe("Real Carla (id {$carla->id})")
        ->and(MergedRecordText::survivor($al, false))->toBe('Real Carla');
});

it('points the view and edit pages of a chained contact to the final survivor', function (string $page) {
    Livewire::test($page === 'view' ? ViewContact::class : EditContact::class, ['record' => $this->al->id])
        ->assertOk()
        ->assertSee(CHAIN_SUBHEADING)
        ->assertActionVisible('mergedInto')
        ->assertActionHasLabel('mergedInto', 'Merged into Carla Final')
        ->assertActionHasUrl('mergedInto', ContactResource::getUrl('view', ['record' => $this->carla]));
})->with(['view', 'edit']);

it('names the final survivor when a save is forced on a chained contact', function () {
    Livewire::test(EditContact::class, ['record' => $this->al->id])
        ->fillForm(['name' => 'Hacked'])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Al First was merged into Carla Final and can't be edited."));

    expect(Contact::withTrashed()->find($this->al->id)->name)->toBe('Al First');
});

it('names the final survivor in the contact form email error', function () {
    $page = Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Al Again', 'email' => 'al@example.test'])
        ->call('create');

    expect($page->errors()->get('data.email')[0] ?? null)
        ->toBe('This email belongs to a contact merged into Carla Final. Use that contact instead.')
        ->and(Contact::withTrashed()->where('name', 'Al Again')->exists())->toBeFalse();
});

it('names the final survivor in the import messages', function (string $mode, string $csv, string $message) {
    $count = Contact::withTrashed()->count();
    $replace = fn (string $text): string => str_replace(['{al}', '{carla}'], [(string) $this->al->id, (string) $this->carla->id], $text);

    $notification = ($this->importFile)($replace($csv), ImportMode::from($mode));

    expect($notification->data['body'])->toContain('Row 1: '.$replace($message))
        ->and(Contact::withTrashed()->count())->toBe($count)
        ->and(Contact::withTrashed()->find($this->al->id)->merged_into_id)->toBe($this->bea->id);
})->with([
    'create, by email' => ['create', "name,email\nAl Again,al@example.test\n", "The contact with email 'al@example.test' was merged into Carla Final (id {carla}). Use that contact instead."],
    'update, by id' => ['update', "id,name\n{al},Al Again\n", 'The contact with id {al} was merged into Carla Final (id {carla}). Use that contact instead.'],
]);

it('keeps a one-hop merge unchanged', function () {
    expect(MergedRecordText::finalSurvivor($this->bea)?->is($this->carla))->toBeTrue()
        ->and(MergedRecordText::finalSurvivor($this->carla))->toBeNull()
        ->and(MergedRecordText::survivor($this->bea))->toBe("Carla Final (id {$this->carla->id})");
});

it('treats a plain trashed record as the end of the chain', function () {
    $this->carla->delete();

    expect(MergedRecordText::finalSurvivor($this->al)?->is($this->carla))->toBeTrue();
});

it('stops after the hop cap', function () {
    $chain = [Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Hop 0'])];

    foreach (range(1, 11) as $i) {
        $chain[] = Contact::factory()->mergedInto($chain[$i - 1])->create(['name' => "Hop {$i}"]);
    }

    expect(MergedRecordText::MAX_CHAIN_HOPS)->toBe(10)
        ->and(MergedRecordText::finalSurvivor($chain[10])?->is($chain[0]))->toBeTrue()
        ->and(MergedRecordText::finalSurvivor($chain[11]))->toBeNull()
        ->and(MergedRecordText::survivor($chain[11]))->toBe('another contact');

    Livewire::test(ViewContact::class, ['record' => $chain[11]->id])
        ->assertSee(CHAIN_FALLBACK_SUBHEADING)
        ->assertActionHidden('mergedInto');
});

it('ends a cycle in corrupt data instead of looping', function () {
    Contact::withTrashed()->whereKey($this->carla->id)->toBase()->update(['merged_into_id' => $this->al->id]);

    expect(MergedRecordText::finalSurvivor($this->al->fresh()))->toBeNull()
        ->and(MergedRecordText::survivor($this->al->fresh()))->toBe('another contact');
});

it('names nothing from another organization when a chain hop leaves the organization', function () {
    $other = Organization::factory()->create();
    $zara = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Zara Secret', 'email' => 'zara@example.test']);
    $bea = Contact::factory()->mergedInto($zara)->create(['organization_id' => $this->org->id, 'name' => 'Bea Corrupt', 'email' => 'bea-corrupt@example.test']);
    $al = Contact::factory()->mergedInto($bea)->create(['name' => 'Al Corrupt', 'email' => 'al-corrupt@example.test']);

    expect(MergedRecordText::finalSurvivor($al))->toBeNull()
        ->and(MergedRecordText::survivor($al))->toBe('another contact');

    Livewire::test(ViewContact::class, ['record' => $al->id])
        ->assertDontSee('Zara Secret')
        ->assertSee(CHAIN_FALLBACK_SUBHEADING)
        ->assertActionHidden('mergedInto');

    Livewire::test(EditContact::class, ['record' => $al->id])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Al Corrupt was merged into another record and can't be edited."));
});

it('walks the chain in the organization of the starting record whatever the current tenant is', function () {
    Filament::setTenant(Organization::factory()->create());

    expect(MergedRecordText::finalSurvivor($this->al)?->is($this->carla))->toBeTrue()
        ->and(MergedRecordText::survivor($this->al, false))->toBe('Carla Final');
});
