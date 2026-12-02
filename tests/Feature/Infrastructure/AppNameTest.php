<?php

use App\Mail\OrganizationInvitationMail;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\User;
use App\Support\Security\LoggedAppAuthentication;
use Carbon\CarbonImmutable;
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

test('the landing page names the app for a guest', function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'UTC'));

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('<title>Iterpipe — CRM for consultants, freelancers and small sales teams</title>')
        ->toContain('<meta property="og:title" content="Iterpipe — CRM for consultants, freelancers and small sales teams">')
        ->toContain('<meta property="og:site_name" content="Iterpipe">')
        ->toContain('<meta property="og:image:alt" content="Iterpipe: your clients, deals and invoices, in one place.">')
        ->toContain('© 2027 Iterpipe')
        ->not->toMatch('#>\s*CRM\s*<#');

    expect(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches))->toBe(1)
        ->and(json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['name'])->toBe('Iterpipe');
});

test('the landing page follows a renamed app', function () {
    $this->withoutVite();
    config(['app.name' => 'Acme Test']);

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('<title>Acme Test — CRM for consultants, freelancers and small sales teams</title>')
        ->toContain('<meta property="og:site_name" content="Acme Test">')
        ->not->toContain('Iterpipe')
        ->and(preg_match_all('#>\s*Acme Test\s*<#', $html))->toBeGreaterThanOrEqual(3)
        ->and(preg_match_all('/\bCRM\b/', $html))->toBe(5);

    expect(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches))->toBe(1)
        ->and(json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['name'])->toBe('Acme Test');
});

test('a legal page follows a renamed app', function (string $route, string $title, string $description, string $bodyText) {
    $this->withoutVite();
    config(['app.name' => 'Acme Test']);

    $html = $this->get(route($route))->assertOk()->getContent();

    expect($html)->toContain("<title>{$title} — Acme Test</title>")
        ->toContain('<meta name="description" content="'.$description.'">')
        ->toContain($bodyText)
        ->not->toContain(':app_name')
        ->not->toContain('Iterpipe')
        ->and(preg_match_all('/\bCRM\b/', $html))->toBe(1);
})->with([
    'privacy' => ['privacy', 'Privacy Policy', 'How Acme Test collects, uses and protects personal data.', 'This Privacy Policy explains how Acme Test collects'],
    'terms' => ['terms', 'Terms of Service', 'The terms for using Acme Test, including how we process the data you store in it.', 'By creating an account or using Acme Test you agree to these terms.'],
]);
