<?php

use App\Mail\OrganizationInvitationMail;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\Security\LoggedAppAuthentication;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;

test('the app name comes from the config and defaults to Iterpipe', function () {
    expect(config('app.name'))->toBe('Iterpipe')
        ->and(config('mail.from.name'))->toBe('Iterpipe')
        ->and(file_get_contents(config_path('app.php')))->toContain("env('APP_NAME', 'Iterpipe')")
        ->and(file_get_contents(config_path('mail.php')))->toContain("env('MAIL_FROM_NAME', 'Iterpipe')");
});

test('the panel brand follows the config', function () {
    expect(Filament::getPanel('admin')->getBrandName())->toBe('Iterpipe');

    config(['app.name' => 'Acme Test']);

    expect(Filament::getPanel('admin')->getBrandName())->toBe('Acme Test');
});

test('a panel page title ends with the brand', function () {
    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $organization = $user->organizations()->first();

    $this->actingAs($user);
    Filament::setTenant($organization);

    $html = $this->get(Dashboard::getUrl(tenant: $organization))->assertOk()->getContent();

    expect($html)->toMatch('#<title>[^<]*-\s*Iterpipe\s*</title>#')
        ->not->toMatch('#<title>[^<]*-\s*CRM\s*</title>#');
});

test('new 2FA set-ups show the app name as the issuer', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(LoggedAppAuthentication::make()->getBrandName())->toBe('Iterpipe');

    config(['app.name' => 'Acme Test']);

    expect(LoggedAppAuthentication::make()->getBrandName())->toBe('Acme Test');
});

test('the invitation mail is signed with the app name', function () {
    $organization = Organization::factory()->create(['name' => 'Globex Demo']);
    $invite = OrganizationInvite::factory()->create(['organization_id' => $organization->id]);

    $html = (new OrganizationInvitationMail($invite, OrganizationInvite::generateToken()))->render();

    expect($html)->toContain('Iterpipe')
        ->and($html)->toContain('Globex Demo')
        ->not->toContain('Jugg CRM');
});

test('renaming the app keeps the session cookie, cache and Horizon prefixes', function () {
    expect(config('app.name'))->toBe('Iterpipe')
        ->and(config('session.cookie'))->toBe('laravel-session')
        ->and(config('cache.prefix'))->toStartWith('laravel-cache-')
        ->and(config('horizon.prefix'))->toBe('laravel_horizon:');
});

test('no config file other than app.php reads APP_NAME and the redis prefix is pinned', function () {
    foreach (glob(config_path('*.php')) as $file) {
        if (basename($file) === 'app.php') {
            continue;
        }

        expect(file_get_contents($file))->not->toContain('APP_NAME', basename($file));
    }

    expect(file_get_contents(config_path('database.php')))->toContain("env('REDIS_PREFIX', 'laravel-database-')");
});
