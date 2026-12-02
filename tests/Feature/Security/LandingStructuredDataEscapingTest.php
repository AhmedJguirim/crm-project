<?php

use Illuminate\Support\Facades\Blade;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    $this->withoutVite();
});

test('a description cannot break out of the JSON-LD script', function (string $payload) {
    $html = Blade::render('<x-layouts::landing :description="$description">x</x-layouts::landing>', ['description' => $payload]);

    expect(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches))->toBe(1);

    expect($matches[1])->not->toContain('<')->not->toContain("'");

    $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    expect($data['description'])->toBe($payload);

    expect(substr_count($html, '</script>'))->toBe(substr_count($html, '<script'));
})->with(array_merge(
    SecurityPayloads::xss(),
    [
        'script breakout' => ['</script><script>alert(1)</script>'],
        'quotes and ampersand' => ['what you\'re owed & "more"'],
    ],
));

test('a legal page escapes an app name with markup', function () {
    config(['app.name' => 'Acme <b onmouseover="x">& Co</b>']);

    $html = $this->get(route('terms'))->assertOk()->getContent();

    expect($html)->toContain('using Acme &lt;b onmouseover=&quot;x&quot;&gt;&amp; Co&lt;/b&gt; you agree')
        ->not->toContain('<b onmouseover');
});

test('a legal page does not read the app name as Markdown', function () {
    config(['app.name' => '*Acme* [x](https://evil.example)']);

    $html = $this->get(route('privacy'))->assertOk()->getContent();

    expect($html)->toContain('explains how *Acme* [x](https://evil.example) collects')
        ->not->toContain('<em>Acme</em>')
        ->not->toContain('href="https://evil.example"');
});

test('the app name cannot break out of the JSON-LD script', function (string $payload) {
    config(['app.name' => $payload]);

    $html = Blade::render('<x-layouts::landing>x</x-layouts::landing>');

    expect(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches))->toBe(1);

    expect($matches[1])->not->toContain('<')->not->toContain("'");

    $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    expect($data['name'])->toBe($payload);

    expect(substr_count($html, '</script>'))->toBe(substr_count($html, '<script'));
})->with(array_merge(
    SecurityPayloads::xss(),
    [
        'script breakout' => ['</script><script>alert(1)</script>'],
    ],
));
