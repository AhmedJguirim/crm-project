<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use App\Support\Security\LoggedAppAuthentication;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PragmaRX\Google2FAQRCode\Google2FA;
use PragmaRX\Google2FAQRCode\QRCode\QRCodeServiceContract;

beforeEach(function () {
    $this->ann = User::factory()->onboardingCompleted()->create(['email' => 'ann@example.test']);
    $this->actingAs($this->ann);
});

test('the panel provider returns a single data URI', function () {
    $provider = Filament::getPanel('admin')->getMultiFactorAuthenticationProviders()['app'];

    $uri = $provider->generateQrCodeDataUri('JBSWY3DPEHPK3PXP');

    expect($uri)->toMatch('#^data:image/(svg\+xml|png);base64,#');

    $payload = base64_decode(substr($uri, strpos($uri, ',') + 1), true);

    expect($payload)->not->toBeFalse()
        ->and($payload)->not->toStartWith('data:');

    if (str_starts_with($uri, 'data:image/png')) {
        expect($payload)->toStartWith("\x89PNG");
    } else {
        expect($payload)->toStartWith('<?xml')->toContain('<svg');
    }
});

test('a service that returns a raw SVG string is wrapped once', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"></svg>';

    $service = new class($svg) implements QRCodeServiceContract
    {
        public function __construct(private string $svg) {}

        public function getQRCodeInline($string, $size = 200, $encoding = 'utf-8')
        {
            return $this->svg;
        }
    };

    $provider = new LoggedAppAuthentication(new Google2FA($service));

    expect($provider->generateQrCodeDataUri('JBSWY3DPEHPK3PXP'))
        ->toBe('data:image/svg+xml;base64,'.base64_encode($svg));
});

test('the set-up modal renders the QR image', function () {
    $component = Livewire::test(EditProfile::class)
        ->mountAction(TestAction::make('setUpAppAuthentication')->schemaComponent('app', schema: 'content'))
        ->instance();

    $html = (fn () => $this->getMountedActionSchema()->toHtml())->call($component);

    expect($html)
        ->toMatch('#src="data:image/(svg\+xml;base64,PD94|png;base64,iVBOR)#')
        ->not->toContain('base64,ZGF0YTpp');
});
