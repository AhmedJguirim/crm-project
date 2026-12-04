<?php

use App\Support\Mail\ContactMailBody;

/*
 * FEAT-190: the sanitiser, the HTML-to-text conversion and the problem() checks of the rich-text mail body.
 */

const HOSTILE_BODY = '<p style="color:red" onclick="x()">Hi <a href="javascript:alert(1)">bad</a> <a href="https://ex.com" target="_blank">ok</a> <a href="/relative">rel</a> <img src="https://t.test/p.gif"></p><script>alert(1)</script><h2>Head</h2><table><tr><td>cell</td></tr></table><iframe src="https://x"></iframe>';

const LINKS_BODY = '<p>See <a href="https://acme.test/offer">our offer</a>, <a href="mailto:mia@example.com">mia@example.com</a>.</p>';

test('the text part of a sanitised body', function (string $html, string $text) {
    expect(ContactMailBody::toText(ContactMailBody::sanitize($html)))->toBe($text);
})->with([
    'paragraphs, bold, list and line break' => [
        '<p>Hello Zoé Martin,</p><p></p><p>Here is <strong>the plan</strong>:</p><ul><li><p>Call on <em>Monday</em></p></li><li><p>Send the quote</p></li></ul><p>Kind regards,<br>Mia Member</p>',
        "Hello Zoé Martin,\n\nHere is the plan:\n\n- Call on Monday\n- Send the quote\n\nKind regards,\nMia Member",
    ],
    'links' => [
        '<p>See <a href="https://acme.test/offer">our offer</a>, <a href="https://acme.test">https://acme.test</a> or <a href="mailto:mia@example.com">mia@example.com</a>.</p>',
        'See our offer (https://acme.test/offer), https://acme.test or mia@example.com.',
    ],
    'ordered, nested list and quote' => [
        '<ol><li><p>One</p></li><li><p>Two</p><ul><li><p>Two a</p></li></ul></li></ol><blockquote><p>Quoted line</p><p>Second</p></blockquote>',
        "1. One\n2. Two\n  - Two a\n\n> Quoted line\n>\n> Second",
    ],
    'entities are decoded, never HTML' => [
        '<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; Tom</p>',
        '<script>alert(1)</script> & Tom',
    ],
    'whitespace runs and padded lines' => [
        "<p>  a \n  b   <br>  c  </p>",
        "a b\nc",
    ],
    'bare text without a paragraph' => ['Body', 'Body'],
    'a link with trailing slash shown once' => [
        '<p><a href="https://acme.test/">https://acme.test</a></p>',
        'https://acme.test',
    ],
]);

test('hostile html is reduced to the allow-list', function () {
    $clean = ContactMailBody::sanitize(HOSTILE_BODY);

    expect($clean)->toBe('<p>Hi <a rel="noopener noreferrer">bad</a> <a href="https://ex.com" rel="noopener noreferrer">ok</a> <a rel="noopener noreferrer">rel</a> </p>')
        ->and(ContactMailBody::toText($clean))->toBe('Hi bad ok (https://ex.com) rel');
});

test('links keep http, https and mailto with rel and the result is stable', function () {
    $clean = ContactMailBody::sanitize(LINKS_BODY);

    expect($clean)->toBe('<p>See <a href="https://acme.test/offer" rel="noopener noreferrer">our offer</a>, <a href="mailto:mia&#64;example.com" rel="noopener noreferrer">mia&#64;example.com</a>.</p>')
        ->and(ContactMailBody::sanitize($clean))->toBe($clean)
        ->and(ContactMailBody::sanitize('<p></p><p>x</p>'))->toBe('<p><br /></p><p>x</p>');
});

test('other schemes, styles, event attributes and images never survive', function (string $payload) {
    $clean = ContactMailBody::sanitize($payload);

    expect($clean)->not->toMatch('/<(script|img|style|iframe|svg|object)\b/i')
        ->and($clean)->not->toMatch('/\son\w+=/i')
        ->and($clean)->not->toMatch('/style=/i')
        ->and($clean)->not->toMatch('/(javascript|data|vbscript):/i');
})->with([
    'javascript link' => '<a href="javascript:alert(1)">x</a>',
    'data link' => '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>',
    'upper-case scheme' => '<a href="JaVaScRiPt:alert(1)">x</a>',
    'entity-encoded scheme' => '<a href="&#106;avascript:alert(1)">x</a>',
    'style and handler' => '<p style="position:fixed" onmouseover="x()">x</p>',
    'image and svg' => '<img src="https://evil.example/p.gif" onerror="x()"><svg onload="x()"></svg>',
    'script' => '<script>alert(1)</script>',
]);

test('problem() answers', function (string $html, ?string $answer) {
    expect(ContactMailBody::problem($html))->toBe($answer);
})->with([
    'normal' => ['<p>Hi</p>', null],
    'empty string' => ['', 'Write a message before sending.'],
    'blank paragraphs' => ['<p> </p><p></p>', 'Write a message before sending.'],
    'only an image' => ['<p><img src="https://t.test/p.gif"></p>', 'Write a message before sending.'],
    'exactly 10000 characters' => ['<p>'.str_repeat('m', 10000).'</p>', null],
    '10001 characters' => ['<p>'.str_repeat('m', 10001).'</p>', 'The message must not be longer than 10,000 characters.'],
    '10000 multibyte characters' => ['<p>'.str_repeat('é', 10000).'</p>', null],
    'too many bytes' => ['<p>'.str_repeat('<strong>a</strong>', 6000).'</p>', 'The message has too much formatting. Remove some formatting or shorten it.'],
]);

test('the byte cap is checked before sanitising, at the limit', function () {
    $atLimit = '<p>'.str_repeat('a', ContactMailBody::MAX_HTML_BYTES - 7).'</p>';

    expect(strlen($atLimit))->toBe(ContactMailBody::MAX_HTML_BYTES)
        ->and(ContactMailBody::problem($atLimit))->toBe('The message must not be longer than 10,000 characters.')
        ->and(ContactMailBody::problem($atLimit.'a'))->toBe('The message has too much formatting. Remove some formatting or shorten it.');
});
