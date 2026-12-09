<?php

use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->quote = Quote::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'quote_number' => 'Q-2026-001',
    ]);
    app(QuoteLines::class)->replace($this->quote, [['description' => 'A', 'quantity' => '1', 'unit_price' => '100.00']]);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('the four pages load', function () {
    Livewire::test(ListQuotes::class)->assertOk();
    Livewire::test(CreateQuote::class)->assertOk();
    Livewire::test(ViewQuote::class, ['record' => $this->quote->id])->assertOk();
    Livewire::test(EditQuote::class, ['record' => $this->quote->id])->assertOk();
});

test('quotes is a child of invoices in the menu and never a top-level item', function () {
    $groups = collect(Filament::getNavigation());
    $operations = $groups->first(fn (NavigationGroup $group): bool => $group->getLabel() === 'Operations');
    $invoices = collect($operations->getItems())->first(fn (NavigationItem $item): bool => $item->getLabel() === 'Invoices');

    expect($invoices->getChildItems())->toHaveCount(1)
        ->and(collect($invoices->getChildItems())->first()->getLabel())->toBe('Quotes')
        ->and($groups->flatMap(fn (NavigationGroup $group) => $group->getItems())->filter(fn (NavigationItem $item): bool => $item->getLabel() === 'Quotes'))->toHaveCount(0);
});

test('the list shows the quotes of my organization only', function () {
    $foreign = Quote::factory()->create(['organization_id' => Organization::factory()->create()->id, 'quote_number' => 'Q-2026-777']);

    Livewire::test(ListQuotes::class)
        ->assertCanSeeTableRecords([$this->quote])
        ->assertCanNotSeeTableRecords([$foreign])
        ->assertSee('Q-2026-001')
        ->assertDontSee('Q-2026-777');
});

test('the list shows the trashed contact and company with a deleted label', function () {
    $this->contact->delete();

    Livewire::test(ListQuotes::class)->assertSee('Jane Roe (deleted)');
});

test('another organization quote URL answers 404', function () {
    $foreign = Quote::factory()->create(['organization_id' => Organization::factory()->create()->id]);

    $this->get(QuoteResource::getUrl('view', ['record' => $foreign], tenant: $this->org))->assertNotFound();
    $this->get(QuoteResource::getUrl('edit', ['record' => $foreign], tenant: $this->org))->assertNotFound();
});

test('roles', function (OrganizationRole $role, int $create, int $view, int $edit, ?bool $delete) {
    ($this->actAs)($role);

    $this->get(QuoteResource::getUrl('index', tenant: $this->org))->assertOk();
    $this->get(QuoteResource::getUrl('create', tenant: $this->org))->assertStatus($create);
    $this->get(QuoteResource::getUrl('view', ['record' => $this->quote], tenant: $this->org))->assertStatus($view);
    $this->get(QuoteResource::getUrl('edit', ['record' => $this->quote], tenant: $this->org))->assertStatus($edit);

    if ($delete === null) {
        return;
    }

    $page = Livewire::test(EditQuote::class, ['record' => $this->quote->id]);

    $delete ? $page->assertActionVisible(DeleteAction::class) : $page->assertActionHidden(DeleteAction::class);
})->with([
    'owner' => [OrganizationRole::Owner, 200, 200, 200, true],
    'admin' => [OrganizationRole::Admin, 200, 200, 200, true],
    'member' => [OrganizationRole::Member, 200, 200, 200, false],
    'viewer' => [OrganizationRole::Viewer, 403, 200, 403, null],
]);

test('a member calling the delete action does not delete the quote', function () {
    ($this->actAs)(OrganizationRole::Member);

    Livewire::test(EditQuote::class, ['record' => $this->quote->id])
        ->call('mountAction', 'delete')
        ->call('callMountedAction');

    expect(Quote::query()->whereKey($this->quote->id)->exists())->toBeTrue();
});

test('an admin deletes a quote with its lines', function () {
    ($this->actAs)(OrganizationRole::Admin);
    app(QuoteLines::class)->replace($this->quote, [
        ['description' => 'A', 'quantity' => '1', 'unit_price' => '1'],
        ['description' => 'B', 'quantity' => '1', 'unit_price' => '2'],
    ]);

    Livewire::test(EditQuote::class, ['record' => $this->quote->id])->callAction(DeleteAction::class);

    expect(Quote::query()->count())->toBe(0)
        ->and(DB::table('quote_lines')->count())->toBe(0);
});

test('the status filter and the sorting work', function () {
    $sent = Quote::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'status' => QuoteStatus::Sent]);

    Livewire::test(ListQuotes::class)
        ->filterTable('status', [QuoteStatus::Sent->value])
        ->assertCanSeeTableRecords([$sent])
        ->assertCanNotSeeTableRecords([$this->quote])
        ->removeTableFilters()
        ->sortTable('amount', 'desc')
        ->assertSuccessful();
});
