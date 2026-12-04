<?php

use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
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

/*
 * FEAT-198: filling a template with the values of the records at hand.
 */

function mergeValuesForFill(array $overrides = []): array
{
    return $overrides + [
        'contact.name' => 'Zoé Martin',
        'contact.first_name' => 'Zoé',
        'contact.email' => 'zoe@client.test',
        'company.name' => 'Client & Co',
        'deal.name' => 'Website redesign',
        'user.name' => 'Mia Member',
        'user.email' => 'mia@example.com',
        'organization.name' => 'Acme Studio',
    ];
}

const MERGE_FILL_BODY = '<p>Hello {{contact.first_name}},</p><p>About {{deal.name}} for {{company.name}}.</p><p>{{user.name}}<br>{{organization.name}}</p>';

it('fills every field of an html body, escaped as text', function () {
    expect(MergeFields::fill(MERGE_FILL_BODY, mergeValuesForFill(), asHtml: true))
        ->toBe('<p>Hello Zoé,</p><p>About Website redesign for Client &amp; Co.</p><p>Mia Member<br />Acme Studio</p>');
});

it('keeps a field without a value exactly as written', function () {
    $filled = MergeFields::fill(MERGE_FILL_BODY, mergeValuesForFill(['deal.name' => null, 'company.name' => '  ']), asHtml: true);

    expect($filled)->toBe('<p>Hello Zoé,</p><p>About {{deal.name}} for {{company.name}}.</p><p>Mia Member<br />Acme Studio</p>')
        ->and(MergeFields::knownIn($filled))->toBe(['deal.name', 'company.name']);
});

it('fills a plain text subject without escaping it', function () {
    expect(MergeFields::fill('Next steps for {{company.name}}', mergeValuesForFill(), asHtml: false))->toBe('Next steps for Client & Co')
        ->and(MergeFields::fill('Next steps for {{company.name}}', mergeValuesForFill(['company.name' => null]), asHtml: false))->toBe('Next steps for {{company.name}}')
        ->and(MergeFields::fill('Hi {{contact.name}}', mergeValuesForFill(['contact.name' => "Zoé\r\n  Martin"]), asHtml: false))->toBe('Hi Zoé Martin');
});

it('treats a value as text, never as markup or as another token', function (string $name, string $html) {
    expect(MergeFields::fill('<p>Hi {{contact.name}}</p>', ['contact.name' => $name], asHtml: true))->toBe($html);
})->with([
    'tags' => ["Zoé <b>O'Brien</b>", '<p>Hi Zoé &lt;b&gt;O&#039;Brien&lt;/b&gt;</p>'],
    'an image with a handler' => ['<img src=x onerror=alert(1)>', '<p>Hi &lt;img src&#61;x onerror&#61;alert(1)&gt;</p>'],
    'a token in a value is not expanded again' => ['Ann {{deal.name}}', '<p>Hi Ann {{deal.name}}</p>'],
]);

it('leaves unknown tokens and fills spaced ones', function () {
    expect(MergeFields::fill('<p>{{foo.bar}} {{ organization.name }}</p>', mergeValuesForFill(), asHtml: true))->toBe('<p>{{foo.bar}} Acme Studio</p>')
        ->and(MergeFields::knownIn('<p>{{foo.bar}} {{ deal.name }} {{deal.name}}</p>'))->toBe(['deal.name'])
        ->and(MergeFields::knownIn('Price {{total}} {contact.name}'))->toBe([]);
});

it('rebalances the tags when a token holds formatting', function () {
    expect(MergeFields::fill('<p><strong>{{contact</strong>.name}} x</p>', mergeValuesForFill(['contact.name' => "Zoë O'Brien"]), asHtml: true))
        ->toBe('<p><strong>Zoë O&#039;Brien x</strong></p>');
});

it('builds the values of the records, one key per field', function () {
    $organization = Organization::factory()->create(['name' => 'Acme Studio']);
    $user = User::factory()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $contact = Contact::factory()->make(['name' => '  Ana  María Lopez', 'email' => ' Ana@Client.TEST ']);

    $values = MergeFields::valuesFor($contact, null, null, $user, $organization);

    expect(array_keys($values))->toBe(array_keys(MergeFields::FIELDS))
        ->and($values['contact.first_name'])->toBe('Ana')
        ->and($values['contact.email'])->toBe('ana@client.test')
        ->and($values['company.name'])->toBeNull()
        ->and($values['deal.name'])->toBeNull()
        ->and($values['user.name'])->toBe('Mia Member')
        ->and($values['organization.name'])->toBe('Acme Studio')
        ->and(MergeFields::valuesFor(null, null, null, $user, $organization)['contact.name'])->toBeNull()
        ->and(MergeFields::valuesFor(Contact::factory()->make(['name' => 'Ana', 'email' => '  ']), null, null, $user, $organization)['contact.email'])->toBeNull();
});

it('words the unfilled-field sentence', function () {
    expect(MergeFields::unfilledMessage(['deal.name']))->toBe('The merge field {{deal.name}} is not filled in. Replace it with your own words.')
        ->and(MergeFields::unfilledMessage(['deal.name', 'company.name']))->toBe('The merge fields {{deal.name}}, {{company.name}} are not filled in. Replace them with your own words.');
});
