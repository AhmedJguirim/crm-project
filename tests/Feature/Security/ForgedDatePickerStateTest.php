<?php

use App\Enums\ExportFormat;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Support\StateCasts\ScalarDateTimeStateCast;
use App\Jobs\ExportActivitiesJob;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\StateCasts\DateTimeStateCast;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * @return ScalarDateTimeStateCast the cast a date picker gets from the container
 */
function forgedDatePickerCast(): DateTimeStateCast
{
    return app(DateTimeStateCast::class, ['format' => 'Y-m-d', 'internalFormat' => 'Y-m-d', 'timezone' => 'UTC']);
}

test('the container gives date pickers the forged-state-safe cast', function () {
    expect(forgedDatePickerCast())->toBeInstanceOf(ScalarDateTimeStateCast::class);
});

test('a state that is neither a scalar nor a date counts as empty', function (mixed $state) {
    $cast = forgedDatePickerCast();

    expect($cast->set($state))->toBeNull()
        ->and($cast->get($state))->toBeNull();
})->with([
    'list' => [['abc']],
    'map' => [['a' => '1']],
    'nested list' => [[['x']]],
    'object' => [fn () => new stdClass],
]);

test('a real date is unchanged', function () {
    $cast = forgedDatePickerCast();

    expect($cast->set('2026-03-01'))->toBe('2026-03-01')
        ->and($cast->get('2026-03-01'))->toBe('2026-03-01')
        ->and($cast->get(CarbonImmutable::parse('2026-03-01 00:00:00', 'UTC')))->toBe('2026-03-01')
        ->and($cast->set('abc'))->toBeNull()
        ->and($cast->get(null))->toBeNull();
});

test('a date with a calendar day that does not exist counts as empty instead of rolling over', function (string $state) {
    $cast = forgedDatePickerCast();

    expect($cast->set($state))->toBeNull()
        ->and($cast->get($state))->toBeNull();
})->with([
    'february 30' => ['2026-02-30'],
    'february 30 with a time' => ['2026-02-30 10:00:00'],
    'month 13' => ['2026-13-01'],
    'april 31' => ['2026-04-31'],
]);

test('a leap day is kept', function () {
    $cast = forgedDatePickerCast();

    expect($cast->set('2024-02-29'))->toBe('2024-02-29')
        ->and($cast->get('2024-02-29'))->toBe('2024-02-29');
});

test('an impossible date posted to a form date field is refused, never saved rolled over', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    $page = Livewire::test(CreateDeal::class)
        ->fillForm(['title' => 'Retainer'])
        ->set('data.expected_close_date', '2026-02-30')
        ->call('create');

    expect($page->errors()->get('data.expected_close_date'))->toContain('The Expected Close Date field must be a valid date.')
        ->and(Deal::query()->where('title', 'Retainer')->exists())->toBeFalse();
});

test('a forged array in a form date field is still a validation error', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    $page = Livewire::test(CreateDeal::class)
        ->fillForm(['title' => 'Retainer'])
        ->set('data.expected_close_date', ['x'])
        ->call('create');

    expect($page->errors()->get('data.expected_close_date'))->toContain('The Expected Close Date field must be a valid date.')
        ->and(Deal::query()->where('title', 'Retainer')->exists())->toBeFalse();
});

test('a string Carbon cannot read counts as empty in get and set', function (string $state) {
    $cast = forgedDatePickerCast();

    expect($cast->get($state))->toBeNull()
        ->and($cast->set($state))->toBeNull();
})->with([
    'words' => ['not-a-date'],
    'short' => ['abc'],
    'letters inside a date' => ['2026-xx-01'],
]);

test('a forged non-date in a live invoice date picker never throws and is a validation error', function () {
    Repeater::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());
    $contact = Contact::factory()->create(['organization_id' => $user->personalOrganization()->id]);

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $contact->id, 'lines' => [invoiceLineState('A', '1', '100.00')]])
        ->set('data.issued_at', 'not-a-date')
        ->call('create');

    expect($page->errors()->has('data.issued_at'))->toBeTrue()
        ->and(Invoice::query()->count())->toBe(0);
});

test('a forged non-date in a live quote date picker never throws and is a validation error', function () {
    Repeater::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    $page = Livewire::test(CreateQuote::class)
        ->set('data.issued_at', 'not-a-date')
        ->call('create');

    expect($page->errors()->has('data.issued_at'))->toBeTrue()
        ->and(Quote::query()->count())->toBe(0);
});

test('a number or a boolean counts as empty in get and set', function (mixed $state) {
    $cast = forgedDatePickerCast();

    expect($cast->get($state))->toBeNull()
        ->and($cast->set($state))->toBeNull();
})->with([
    'huge float' => [1e300],
    'largest float' => [1e308],
    'float over int' => [1.0e19],
    'largest int' => [PHP_INT_MAX],
    'smallest int' => [PHP_INT_MIN],
    'unix timestamp' => [1735689600],
    'small float' => [1.5],
    'true' => [true],
    'false' => [false],
]);

test('a forged huge float in a live invoice date picker never throws and is a validation error', function () {
    Repeater::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());
    $contact = Contact::factory()->create(['organization_id' => $user->personalOrganization()->id]);

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $contact->id, 'lines' => [invoiceLineState('A', '1', '100.00')]])
        ->set('data.issued_at', 1e300)
        ->call('create');

    expect($page->errors()->has('data.issued_at'))->toBeTrue()
        ->and(Invoice::query()->count())->toBe(0);
});

test('a forged huge int in a live quote date picker never throws and is a validation error', function () {
    Repeater::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    $page = Livewire::test(CreateQuote::class)
        ->set('data.issued_at', PHP_INT_MAX)
        ->call('create');

    expect($page->errors()->has('data.issued_at'))->toBeTrue()
        ->and(Quote::query()->count())->toBe(0);
});

test('a forged number in the quote validity date never throws and is a validation error', function (mixed $state) {
    Repeater::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    $page = Livewire::test(CreateQuote::class)
        ->set('data.valid_until', $state)
        ->call('create');

    expect($page->errors()->has('data.valid_until'))->toBeTrue()
        ->and(Quote::query()->count())->toBe(0);
})->with([
    'huge float' => [1e300],
    'largest int' => [PHP_INT_MAX],
    'true' => [true],
]);

test('a forged number in the activity export dates never throws and exports nothing', function (string $field, mixed $state) {
    Queue::fake();
    config(['app.debug' => true]);
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($user);
    Filament::setTenant($user->personalOrganization());

    Livewire::test(ListContacts::class)
        ->mountAction('exportActivities')
        ->setActionData(['format' => ExportFormat::Xlsx->value, $field => $state])
        ->callMountedAction()
        ->assertHasActionErrors([$field]);

    Queue::assertNotPushed(ExportActivitiesJob::class);
})->with([
    'from int' => ['from', PHP_INT_MAX],
    'from float' => ['from', 1e300],
    'until int' => ['until', PHP_INT_MAX],
    'until bool' => ['until', true],
]);
