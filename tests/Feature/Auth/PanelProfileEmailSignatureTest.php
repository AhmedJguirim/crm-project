<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * FEAT-192: the email signature section of the panel profile page.
 */
const PPES_SIGNATURE = '<p><strong>Mia Member</strong><br>Account manager, Acme Studio</p>';
const PPES_STORED = '<p><strong>Mia Member</strong><br />Account manager, Acme Studio</p>';
const PPES_MERGE_MESSAGE = 'A signature cannot contain merge fields like {{user.name}}. Type the text itself.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 09:00:00', 'UTC'));
    Notification::fake();
    $this->ann = User::factory()->onboardingCompleted()->withPersonalOrganization()->create([
        'name' => 'Ann',
        'email' => 'ann@example.com',
        'password' => Hash::make('password'),
        'email_verified_at' => CarbonImmutable::parse('2026-11-01 08:00:00', 'UTC'),
    ]);
    $this->bob = User::factory()->create(['email' => 'bob@example.com']);
    $this->actingAs($this->ann);
});

test('the section is shown, empty', function () {
    $this->get(Filament::getProfileUrl())
        ->assertOk()
        ->assertSee('Email signature')
        ->assertSee('Signature')
        ->assertSee('Leave it empty for no signature.');

    $page = Livewire::test(EditProfile::class);

    expect($page->get('data.email_signature'))->toBe(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => []]]]);
});

test('saving a signature needs no password and stores it sanitised', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email_signature', PPES_SIGNATURE)
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Saved');

    expect($this->ann->fresh())
        ->email_signature->toBe(PPES_STORED)
        ->name->toBe('Ann')
        ->email->toBe('ann@example.com');
});

test('the saved signature is shown when the page opens again', function () {
    $this->ann->forceFill(['email_signature' => PPES_STORED])->save();

    Livewire::test(EditProfile::class)->assertSchemaStateSet(['email_signature' => PPES_SIGNATURE], 'form');
});

test('clearing the editor saves no signature', function (?string $value) {
    $this->ann->forceFill(['email_signature' => PPES_STORED])->save();

    Livewire::test(EditProfile::class)
        ->set('data.email_signature', $value)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->ann->fresh()->email_signature)->toBeNull();
})->with([
    'an empty paragraph' => '<p></p>',
    'null' => null,
    'blanks only' => '<p>   </p>',
]);

test('a signature that cannot be saved shows its error and saves nothing', function (string $value, string $error) {
    $this->ann->forceFill(['email_signature' => PPES_STORED])->save();

    $page = Livewire::test(EditProfile::class)
        ->set('data.name', 'Ann B')
        ->set('data.email_signature', $value)
        ->call('save');

    expect($page->errors()->get('data.email_signature'))->toBe([$error])
        ->and($this->ann->fresh())->email_signature->toBe(PPES_STORED)->name->toBe('Ann');
})->with([
    'too many characters' => [fn () => '<p>'.str_repeat('a', 1001).'</p>', 'The signature must not be longer than 1,000 characters.'],
    'too much formatting' => [fn () => '<p>'.str_repeat('<strong>a</strong>b', 700).'</p>', 'The signature has too much formatting. Remove some formatting or shorten it.'],
    'a known merge field' => ['<p>Regards, {{user.name}}</p>', PPES_MERGE_MESSAGE],
    'an unknown merge field' => ['<p>Regards, {{ anything }}</p>', PPES_MERGE_MESSAGE],
]);

test('exactly 1,000 characters is accepted', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email_signature', '<p>'.str_repeat('a', 1000).'</p>')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->ann->fresh()->email_signature)->toBe('<p>'.str_repeat('a', 1000).'</p>');
});

test('single braces are not a merge field', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email_signature', '<p>{name} on the road</p>')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->ann->fresh()->email_signature)->toBe('<p>{name} on the road</p>');
});

test('the signature is saved together with a new address request', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email', 'ann.new@example.com')
        ->set('data.currentPassword', 'password')
        ->set('data.email_signature', PPES_SIGNATURE)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->ann->fresh())->pending_email->toBe('ann.new@example.com')->email_signature->toBe(PPES_STORED);
});

test('a refused email change saves the signature neither', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email', 'bob@example.com')
        ->set('data.currentPassword', 'password')
        ->set('data.email_signature', PPES_SIGNATURE)
        ->call('save');

    expect($this->ann->fresh())->email_signature->toBeNull()->pending_email->toBeNull();
});

test('saving changes only the signed-in user', function () {
    $this->bob->forceFill(['email_signature' => '<p>Bob</p>'])->save();

    Livewire::test(EditProfile::class)
        ->set('data.email_signature', PPES_SIGNATURE)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->bob->fresh()->email_signature)->toBe('<p>Bob</p>')
        ->and($this->ann->fresh()->email_signature)->toBe(PPES_STORED);
});
