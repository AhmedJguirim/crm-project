<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Exceptions\QuoteConversionRefused;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Services\Invoices\InvoiceNumbers;
use App\Services\Quotes\QuoteConversion;
use App\Services\Quotes\QuoteLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->forceFill(['timezone' => 'UTC'])->save();

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->ada = ($this->member)(OrganizationRole::Admin, 'Ada');

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->makeQuote = function (User $creator, array $attributes = []): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->contact->id,
            'quote_number' => 'Q-2026-001',
            'currency' => Currency::Eur,
            'default_tax_rate' => '19.00',
            'created_by' => $creator->id,
            ...$attributes,
        ]);
        app(QuoteLines::class)->replace($quote, [
            invoiceLineState('Design', '2', '50.00', '19'),
            invoiceLineState('Hosting', '1', '33.33', '7'),
        ]);
        $quote->forceFill(['status' => QuoteStatus::Accepted])->save();

        return $quote->refresh();
    };

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->org);
    };

    ($this->as)($this->owner);

    $this->forged = fn ($page, string $action) => $page
        ->call('mountAction', $action, [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');
});

test('only the owner, admins and the creator see Convert to Invoice', function (string $who, bool $visible) {
    $quote = ($this->makeQuote)($this->mia);
    ($this->as)($who === 'owner' ? $this->owner : $this->{$who});

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $visible ? $page->assertActionVisible('convertToInvoice') : $page->assertActionHidden('convertToInvoice');
})->with([
    'owner' => ['owner', true],
    'admin' => ['ada', true],
    'creator' => ['mia', true],
]);

test('a member who is not the creator does not see Convert to Invoice', function () {
    $quote = ($this->makeQuote)($this->owner);
    ($this->as)($this->mia);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertActionHidden('convertToInvoice');
});

test('a non-creator member forging the conversion creates nothing', function () {
    $quote = ($this->makeQuote)($this->owner);
    ($this->as)($this->mia);

    ($this->forged)(Livewire::test(ViewQuote::class, ['record' => $quote->id]), 'convertToInvoice');

    expect(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($quote->fresh()->converted_at)->toBeNull();
});

test('the creator demoted to viewer while the view page is open is refused', function () {
    $quote = ($this->makeQuote)($this->mia);
    ($this->as)($this->mia);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $this->org->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $page->call('mountAction', 'convertToInvoice', [], [])->assertActionNotMounted()->call('callMountedAction');

    expect(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($quote->fresh()->converted_at)->toBeNull();
});

test('a forged mark_deal_won and extra keys on a quote without a deal change nothing', function () {
    $other = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'title' => 'Other deal']);
    $quote = ($this->makeQuote)($this->owner);
    ($this->as)($this->owner);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->set('mountedActions.0.data', ['mark_deal_won' => true, 'deal_id' => $other->id, 'amount' => '1.00', 'currency' => 'USD'])
        ->callMountedAction();

    $invoice = Invoice::query()->sole();

    expect($invoice->deal_id)->toBeNull()
        ->and($invoice->amount)->toBe('154.66')
        ->and($invoice->currency)->toBe(Currency::Eur)
        ->and($other->fresh()->status)->toBe(DealStatus::Open);
});

test('a forged mark_deal_won never moves a deal other than the quote deal', function () {
    $other = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'title' => 'Other deal']);
    $own = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'title' => 'Own deal']);
    $quote = ($this->makeQuote)($this->owner, ['deal_id' => $own->id]);
    ($this->as)($this->owner);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->setActionData(['mark_deal_won' => true, 'deal_id' => $other->id])
        ->callMountedAction();

    expect(Invoice::query()->sole()->deal_id)->toBe($own->id)
        ->and($own->fresh()->status)->toBe(DealStatus::Won)
        ->and($other->fresh()->status)->toBe(DealStatus::Open);
});

test('a deal title with markup stays a plain string in the checkbox helper text', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'title' => '<script>alert(1)</script>']);
    $quote = ($this->makeQuote)($this->owner, ['deal_id' => $deal->id]);

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('convertToInvoice');

    $schema = (fn () => $this->getMountedActionSchema())->call($page->instance());
    $checkbox = $schema->getFlatComponents()['mark_deal_won'] ?? null;
    $text = $checkbox?->getChildSchema('below_content')?->getComponents()[0] ?? null;

    expect($text)->not->toBeNull()
        ->and($text->getContent())->toBeString()
        ->and($text->getContent())->toBe('Moves the deal "<script>alert(1)</script>" to Won.');
});

test('double conversion creates one invoice', function () {
    $quote = ($this->makeQuote)($this->owner);
    ($this->as)($this->owner);

    $stale = Quote::query()->findOrFail($quote->id);

    app(QuoteConversion::class)->convert($quote, false);

    expect(fn () => app(QuoteConversion::class)->convert($stale, false))
        ->toThrow(QuoteConversionRefused::class, 'This quote was already converted to an invoice.');

    $next = InvoiceNumbers::withNextNumber($this->org, fn (string $number): Invoice => Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'invoice_number' => $number,
    ]));

    expect(Invoice::query()->where('invoice_number', 'INV-2026-001')->count())->toBe(1)
        ->and(Invoice::query()->count())->toBe(2)
        ->and($next->invoice_number)->toBe('INV-2026-002');
});

test('a user of another organization cannot reach the quote', function () {
    $quote = ($this->makeQuote)($this->owner);
    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Gus']);
    $this->actingAs($gus);
    Filament::setTenant($gus->personalOrganization());

    $this->get(QuoteResource::getUrl('edit', ['record' => $quote], tenant: $gus->personalOrganization()))->assertNotFound();

    expect(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($quote->fresh()->converted_at)->toBeNull();
});

test('the service cannot convert a quote of another organization', function () {
    $quote = ($this->makeQuote)($this->owner);
    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Gus']);
    $this->actingAs($gus);
    Filament::setTenant($gus->personalOrganization());

    expect(fn () => app(QuoteConversion::class)->convert($quote, true))
        ->toThrow(QuoteConversionRefused::class, 'This quote was deleted. Reload the page.');

    expect(Invoice::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Quote::query()->withoutGlobalScopes()->findOrFail($quote->id)->converted_at)->toBeNull();
});
