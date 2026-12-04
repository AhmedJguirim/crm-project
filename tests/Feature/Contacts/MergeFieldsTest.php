<?php

use App\Support\Mail\ContactMailBody;
use App\Support\Mail\MergeFields;

/*
 * FEAT-191: the fixed merge-field list and the unknown-token check.
 */

it('finds the unknown merge fields of sanitised html', function (string $html, array $unknown) {
    expect(MergeFields::unknownIn(ContactMailBody::sanitize($html)))->toBe($unknown);
})->with([
    'known fields, spaces and formatting inside a token' => [
        '<p>Hi {{contact.first_name}}, {{ deal.name }} and {{<strong>contact</strong>.name}}</p>',
        [],
    ],
    'unknown, wrong case, empty, split over paragraphs, repeated' => [
        '<p>{{contact.</p><p>name}} {{Contact.Name}} {{contact.firstname}} {{}} {{ user.email}} {{contact.firstname}}</p>',
        ['Contact.Name', 'contact.firstname', ''],
    ],
    'a token cannot span a link, single braces are text' => [
        '<p>{{<a href="https://x.test">contact.name</a>}} {contact.name}</p>',
        [],
    ],
    'an unknown name cannot hide inside a link or over two paragraphs' => [
        '<p>{{<a href="https://x.test">bad.field</a>}}</p><p>{{bad.</p><p>field}}</p>',
        [],
    ],
    'entities are decoded' => [
        '<p>{{ contact.name &amp; x }}</p>',
        ['contact.name & x'],
    ],
]);

it('checks plain subjects', function () {
    expect(MergeFields::unknownIn('Offer for {{company.name}} from {{organization.name}}'))->toBe([])
        ->and(MergeFields::unknownIn('Hello {{contact.title}}'))->toBe(['contact.title']);
});

it('words the refusal and the helper text', function () {
    expect(MergeFields::unknownMessage(['contact.title']))->toBe('Unknown merge field {{contact.title}}. Use one of the merge fields listed below.')
        ->and(MergeFields::unknownMessage(['Contact.Name', 'contact.firstname']))->toBe('Unknown merge fields {{Contact.Name}}, {{contact.firstname}}. Use one of the merge fields listed below.')
        ->and(MergeFields::helperText())->toBe('Merge fields: {{contact.name}}, {{contact.first_name}}, {{contact.email}}, {{company.name}}, {{deal.name}}, {{user.name}}, {{user.email}}, {{organization.name}}.');
});

it('keeps the list closed and lower case', function () {
    expect(array_keys(MergeFields::FIELDS))->toHaveCount(8)
        ->and(array_keys(MergeFields::FIELDS))->each->toMatch('/^[a-z_]+\.[a-z_]+\z/');
});
