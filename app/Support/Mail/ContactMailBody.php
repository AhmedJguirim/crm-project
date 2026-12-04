<?php

namespace App\Support\Mail;

use App\Services\Contacts\ContactEmails;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The rich-text body of a contact mail (FEAT-190). The HTML comes from the browser, so it is never trusted: `sanitize()`
 * cuts it down to a strict allow-list (no `style`, no event attributes, no images, links http, https and mailto only),
 * `toText()` turns the sanitised HTML into the plain-text part of the mail and the text of the Email activity, and
 * `problem()` tells the sender why a body cannot be sent.
 */
final class ContactMailBody
{
    public const int MAX_HTML_BYTES = 100_000;

    private const array LINK_SCHEMES = ['http', 'https', 'mailto'];

    /**
     * The body cut down to `p`, `br`, `strong`, `em`, `u`, `a[href]`, `ul`, `ol`, `li` and `blockquote`. Links keep only
     * http, https and mailto and get `rel="noopener noreferrer"`. An empty paragraph becomes `<p><br /></p>` so an
     * empty line typed in the editor stays an empty line. Sanitising the result again changes nothing. Input longer than
     * `MAX_HTML_BYTES` is cut by the sanitizer, so callers check `problem()` first.
     */
    public static function sanitize(string $html): string
    {
        $config = (new HtmlSanitizerConfig)
            ->defaultAction(HtmlSanitizerAction::Drop)
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('u')
            ->allowElement('a', ['href'])
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('blockquote')
            ->allowLinkSchemes(self::LINK_SCHEMES)
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(self::MAX_HTML_BYTES);

        return str_replace('<p></p>', '<p><br /></p>', (new HtmlSanitizer($config))->sanitize($html));
    }

    /**
     * The plain text of a sanitised body: blocks separated by one blank line, `- ` and `1. ` list items, `> ` quotes,
     * a link as `text (url)`, entities decoded. The result is text, never HTML.
     */
    public static function toText(string $sanitizedHtml): string
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$sanitizedHtml.'</body></html>', LIBXML_NOERROR);

        if ($document->body === null) {
            return '';
        }

        return implode("\n\n", self::blocks($document->body));
    }

    /**
     * Why this editor HTML cannot be sent, or null when it can: too many bytes, no text, or more than
     * `ContactEmails::MAX_MESSAGE_LENGTH` characters of text.
     */
    public static function problem(string $html): ?string
    {
        if (strlen($html) > self::MAX_HTML_BYTES) {
            return 'The message has too much formatting. Remove some formatting or shorten it.';
        }

        $text = self::toText(self::sanitize($html));

        if ($text === '') {
            return 'Write a message before sending.';
        }

        if (mb_strlen($text) > ContactEmails::MAX_MESSAGE_LENGTH) {
            return 'The message must not be longer than '.number_format(ContactEmails::MAX_MESSAGE_LENGTH).' characters.';
        }

        return null;
    }

    /**
     * @return list<string> the non-empty blocks of a container, in order
     */
    private static function blocks(Node $container): array
    {
        $blocks = [];
        $inline = '';

        $flush = function () use (&$blocks, &$inline): void {
            $text = self::tidy($inline);
            $inline = '';

            if ($text !== '') {
                $blocks[] = $text;
            }
        };

        foreach ($container->childNodes as $child) {
            $name = $child instanceof Element ? strtolower($child->localName) : null;

            if ($name === 'p') {
                $flush();
                $inline = self::inline($child);
                $flush();

                continue;
            }

            if ($name === 'ul' || $name === 'ol') {
                $flush();
                $list = implode("\n", self::listLines($child, $name === 'ol'));

                if ($list !== '') {
                    $blocks[] = $list;
                }

                continue;
            }

            if ($name === 'blockquote') {
                $flush();
                $quote = implode("\n\n", self::blocks($child));

                if ($quote !== '') {
                    $blocks[] = implode("\n", array_map(
                        fn (string $line): string => $line === '' ? '>' : '> '.$line,
                        explode("\n", $quote),
                    ));
                }

                continue;
            }

            $inline .= self::inline($child);
        }

        $flush();

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private static function listLines(Element $list, bool $ordered): array
    {
        $lines = [];
        $number = 0;

        foreach ($list->childNodes as $item) {
            if (! $item instanceof Element || strtolower($item->localName) !== 'li') {
                continue;
            }

            $number++;
            $prefix = $ordered ? $number.'. ' : '- ';
            $itemLines = [];
            $nested = [];

            foreach (self::blocksOfItem($item) as $block) {
                if (is_array($block)) {
                    array_push($nested, ...$block);

                    continue;
                }

                array_push($itemLines, ...explode("\n", $block));
            }

            if ($itemLines === [] && $nested === []) {
                $number--;

                continue;
            }

            foreach ($itemLines as $index => $line) {
                $lines[] = $index === 0 ? $prefix.$line : str_repeat(' ', strlen($prefix)).$line;
            }

            if ($itemLines === []) {
                $lines[] = rtrim($prefix);
            }

            foreach ($nested as $line) {
                $lines[] = '  '.$line;
            }
        }

        return $lines;
    }

    /**
     * The parts of a list item in order: text blocks as strings, nested lists as a list of their lines.
     *
     * @return list<string|list<string>>
     */
    private static function blocksOfItem(Element $item): array
    {
        $parts = [];
        $inline = '';

        $flush = function () use (&$parts, &$inline): void {
            $text = self::tidy($inline);
            $inline = '';

            if ($text !== '') {
                $parts[] = $text;
            }
        };

        foreach ($item->childNodes as $child) {
            $name = $child instanceof Element ? strtolower($child->localName) : null;

            if ($name === 'p') {
                $flush();
                $inline = self::inline($child);
                $flush();

                continue;
            }

            if ($name === 'ul' || $name === 'ol') {
                $flush();
                $parts[] = self::listLines($child, $name === 'ol');

                continue;
            }

            if ($name === 'blockquote') {
                $flush();
                $parts[] = implode("\n", self::blocks($child));

                continue;
            }

            $inline .= self::inline($child);
        }

        $flush();

        return $parts;
    }

    /**
     * The inline content of a node as text with `\n` for a line break (whitespace is tidied by the caller).
     */
    private static function inline(Node $node): string
    {
        if ($node instanceof Text) {
            return preg_replace('/[\s\x{00A0}]+/u', ' ', $node->data) ?? '';
        }

        if (! $node instanceof Element) {
            return '';
        }

        $name = strtolower($node->localName);

        if ($name === 'br') {
            return "\n";
        }

        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= self::inline($child);
        }

        if ($name !== 'a') {
            return $text;
        }

        $url = trim((string) $node->getAttribute('href'));

        if ($url === '') {
            return $text;
        }

        $shown = str_starts_with(strtolower($url), 'mailto:') ? substr($url, 7) : $url;
        $label = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($label === '') {
            return $shown;
        }

        if ($label === $shown || $label === rtrim($shown, '/') || $label === $url) {
            return $text;
        }

        return $text.' ('.$shown.')';
    }

    /**
     * Collapses runs of whitespace to one space inside each line, trims every line and the whole text.
     */
    private static function tidy(string $text): string
    {
        $lines = array_map(
            fn (string $line): string => trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $line) ?? ''),
            explode("\n", $text),
        );

        return trim(implode("\n", $lines));
    }
}
