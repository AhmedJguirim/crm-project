<?php

use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Contact;
use App\Models\Quote;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->carl = ($this->member)(OrganizationRole::Member, 'Carl');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->ada = ($this->member)(OrganizationRole::Admin, 'Ada');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->makeQuote = fn (QuoteStatus $status): Quote => Quote::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'created_by' => $this->carl->id,
        'quote_number' => 'Q-2026-001',
        'status' => $status,
    ]);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->org);
    };

    $this->forged = fn ($page, string $action) => $page
        ->call('mountAction', $action, [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');
});

test('the status actions are shown to the owner, admins and the creator only', function (string $who, QuoteStatus $status, string $action, bool $visible) {
    $quote = ($this->makeQuote)($status);
    ($this->as)($who === 'owner' ? $this->owner : $this->{$who});

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $visible ? $page->assertActionVisible($action) : $page->assertActionHidden($action);
})->with([
    'owner' => ['owner', QuoteStatus::Draft, 'markAsSent', true],
    'admin' => ['ada', QuoteStatus::Draft, 'markAsSent', true],
    'creator' => ['carl', QuoteStatus::Draft, 'markAsSent', true],
    'other member' => ['mia', QuoteStatus::Draft, 'markAsSent', false],
    'creator accepts' => ['carl', QuoteStatus::Sent, 'markAsAccepted', true],
    'other member accepts' => ['mia', QuoteStatus::Sent, 'markAsAccepted', false],
    'other member back to draft' => ['mia', QuoteStatus::Sent, 'backToDraft', false],
]);

test('a viewer cannot open the edit page at all', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Draft);
    ($this->as)($this->vic);

    $this->get(QuoteResource::getUrl('edit', ['record' => $quote], tenant: $this->org))->assertForbidden();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft);
});

test('a viewer opens the view page without any status action', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Sent);
    ($this->as)($this->vic);

    $this->get(QuoteResource::getUrl('view', ['record' => $quote], tenant: $this->org))->assertOk();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertActionHidden('markAsAccepted')->assertActionHidden('backToDraft');

    ($this->forged)($page, 'markAsAccepted');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent);
});

test('a non-creator member forging a status action changes nothing', function (string $action, QuoteStatus $from) {
    $quote = ($this->makeQuote)($from);
    ($this->as)($this->mia);

    ($this->forged)(Livewire::test(ViewQuote::class, ['record' => $quote->id]), $action);

    expect($quote->fresh()->status)->toBe($from);
})->with([
    'sent' => ['markAsSent', QuoteStatus::Draft],
    'accepted' => ['markAsAccepted', QuoteStatus::Sent],
    'back to draft' => ['backToDraft', QuoteStatus::Sent],
]);

test('the creator demoted to viewer while the view page is open is refused on the next request', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Draft);
    ($this->as)($this->carl);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $this->org->members()->updateExistingPivot($this->carl->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->carl->fresh());

    $page->call('mountAction', 'markAsSent', [], [])->assertActionNotMounted()->call('callMountedAction');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft);
});

test('a user of another organization cannot reach the quote', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Draft);
    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Gus']);
    $this->actingAs($gus);
    Filament::setTenant($gus->personalOrganization());

    $this->get(QuoteResource::getUrl('view', ['record' => $quote], tenant: $gus->personalOrganization()))->assertNotFound();
    $this->get(QuoteResource::getUrl('edit', ['record' => $quote], tenant: $gus->personalOrganization()))->assertNotFound();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft);
});
