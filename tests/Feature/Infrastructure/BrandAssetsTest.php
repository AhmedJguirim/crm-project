<?php

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Blade;

const BRAND_MARK_PATTERN = '#<svg xmlns="http://www.w3.org/2000/svg" viewBox="64 270 896 494" class="[^"]*" aria-hidden="true">#';

test('the logo component draws the Iterpipe mark in the current colour', function () {
    $html = Blade::render('<x-app-logo-icon class="size-9 text-black" />');

    expect($html)
        ->toContain('viewBox="64 270 896 494"')
        ->toContain('class="size-9 text-black"')
        ->toContain('stroke="currentColor"')
        ->toContain('<g fill="currentColor">')
        ->not->toContain('M17.2 5.633');
    expect(substr_count($html, '<circle'))->toBe(3)
        ->and(strtolower($html))->not->toContain('#3b82f6');
});

test('the landing page shows the mark next to the name', function () {
    $this->withoutVite();

    $html = $this->get('/')->assertOk()->getContent();

    expect(preg_match_all(BRAND_MARK_PATTERN, $html))->toBe(3)
        ->and(substr_count($html, '<span>Iterpipe</span>'))->toBe(3)
        ->and($html)->toContain('<link rel="icon" href="/favicon.ico" sizes="any">')
        ->toContain('<link rel="icon" href="/favicon.svg" type="image/svg+xml">')
        ->toContain('<link rel="apple-touch-icon" href="/apple-touch-icon.png">');
});

test('the legal page header shows the mark', function () {
    $this->withoutVite();

    $html = $this->get(route('privacy'))->assertOk()->getContent();

    expect(preg_match_all(BRAND_MARK_PATTERN, $html))->toBe(2)
        ->and($html)->toContain('<span>Iterpipe</span>');
});

test('the panel uses the Iterpipe logo and favicon', function () {
    $this->withoutVite();
    $panel = Filament::getPanel('admin');

    expect($panel->getFavicon())->toBe(asset('favicon.svg'));

    $html = $this->get($panel->getLoginUrl())->assertOk()->getContent();

    expect($html)->toContain('<link rel="icon" href="'.asset('favicon.svg').'" />')
        ->toMatch('#<div[^>]*class="fi-logo[^"]*"[^>]*>\s*<span class="flex h-full items-center gap-2">\s*<svg xmlns="http://www.w3.org/2000/svg" viewBox="64 270 896 494"#')
        ->toContain('<span>Iterpipe</span>');
});

test('the panel logo follows a renamed app', function () {
    $this->withoutVite();
    config(['app.name' => 'Acme Test']);

    $html = $this->get(Filament::getPanel('admin')->getLoginUrl())->assertOk()->getContent();

    expect($html)->toContain('<span>Acme Test</span>')
        ->not->toContain('<span>Iterpipe</span>');
});

test('a hostile app name is escaped in the panel logo and the landing brand', function () {
    $this->withoutVite();
    config(['app.name' => '<script>alert(1)</script>']);

    $login = $this->get(Filament::getPanel('admin')->getLoginUrl())->assertOk()->getContent();
    $landing = $this->get('/')->assertOk()->getContent();

    expect($login)->toContain('<span>&lt;script&gt;alert(1)&lt;/script&gt;</span>')
        ->not->toContain('<span><script>alert(1)</script></span>')
        ->and(substr_count($landing, '<span>&lt;script&gt;alert(1)&lt;/script&gt;</span>'))->toBe(3)
        ->and($landing)->not->toContain('<span><script>alert(1)</script></span>');
});

test('the brand files have the agreed formats', function () {
    $svg = file_get_contents(public_path('favicon.svg'));

    expect($svg)->toContain('viewBox="64 69 896 896"')
        ->toContain('#3B82F6')
        ->not->toContain('M17.2 5.633');

    expect(getimagesize(public_path('apple-touch-icon.png')))->toMatchArray([0 => 180, 1 => 180, 'mime' => 'image/png']);
    $png = imagecreatefrompng(public_path('apple-touch-icon.png'));
    expect(imagecolorat($png, 0, 0))->toBe(0xFFFFFF);

    $ico = file_get_contents(public_path('favicon.ico'));
    expect(array_values(unpack('v3', substr($ico, 0, 6))))->toBe([0, 1, 2])
        ->and(ord($ico[6]))->toBe(16)
        ->and(ord($ico[22]))->toBe(32);
});
