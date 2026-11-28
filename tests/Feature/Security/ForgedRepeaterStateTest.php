<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\RepeaterState;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * FEAT-162: a forged state that is not a list in any repeater is refused and logged, never a 500.
 */

beforeEach(function () {
    config(['app.debug' => true]);

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->log = fakeSecurityLog();
    $this->repeaterLines = fn (): array => collect(securityLogEntries($this->log))
        ->where('event', 'request.forged_value')
        ->where('context.guard', RepeaterState::GUARD)
        ->values()
        ->all();
});

test('a forged non-list state in the invoice lines is refused, logged once and writes nothing', function (mixed $forged) {
    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id])
        ->set('data.lines', $forged)
        ->call('create');

    expect($page->errors()->get('data.lines'))->toBe(['An invoice needs at least one line.'])
        ->and(($this->repeaterLines)())->toHaveCount(1)
        ->and(Invoice::query()->count())->toBe(0)
        ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'a string' => 'oops',
    'an integer' => 5,
    'a float' => 1.5,
    'true' => true,
]);

test('the log line carries the guard and the component, never the value', function () {
    Livewire::test(CreateInvoice::class)->set('data.lines', 'secret-forged-value');

    $lines = ($this->repeaterLines)();

    expect($lines)->toHaveCount(1)
        ->and(json_encode($lines))->not->toContain('secret-forged-value');
});

test('a forged non-list state on the edit page leaves the stored lines untouched', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'amount' => '100.00', 'status' => InvoiceStatus::Draft, 'amount_paid' => 0, 'paid_at' => null]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('A', '1', '100.00')]);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.lines', 'oops')
        ->call('save');

    expect($page->errors()->get('data.lines'))->toBe(['An invoice needs at least one line.'])
        ->and(($this->repeaterLines)())->toHaveCount(1)
        ->and($invoice->refresh()->amount)->toBe('100.00')
        ->and($invoice->lines->pluck('description')->all())->toBe(['A']);
});

test('a legitimate list, an empty list and a list of junk items log nothing', function (array $state) {
    Livewire::test(CreateInvoice::class)->set('data.lines', $state);

    expect(($this->repeaterLines)())->toBe([]);
})->with([
    'one line' => [[invoiceLineState()]],
    'no line' => [[]],
    'a junk item' => [['oops']],
]);

test('the guard is on every repeater and keeps the own afterStateUpdated callbacks', function () {
    $repeater = Repeater::make('items')->afterStateUpdated(fn (): null => null);

    expect((fn () => $this->afterStateUpdated)->call($repeater))->toHaveCount(2);
});
