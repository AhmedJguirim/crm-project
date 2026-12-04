<?php

namespace App\Support\Mail;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\User;

/**
 * The fixed list of merge fields an email template may contain (FEAT-191). A field is written `{{contact.name}}`; the
 * list is closed, so text is only ever compared with it and never evaluated.
 */
final class MergeFields
{
    /**
     * Field name => label.
     *
     * @var array<string, string>
     */
    public const array FIELDS = [
        'contact.name' => 'Contact name',
        'contact.first_name' => 'Contact first name',
        'contact.email' => 'Contact email',
        'company.name' => 'Company name',
        'deal.name' => 'Deal name',
        'user.name' => 'Your name',
        'user.email' => 'Your email',
        'organization.name' => 'Organization name',
    ];

    /**
     * Matches `{{…}}` whose inside holds no brace and no tag except inline formatting, so a field never spans two
     * paragraphs or a link. Group 1 is the inside.
     */
    public const string TOKEN_PATTERN = '/\{\{((?:[^{}<]|<\/?(?:strong|em|u)>)*)\}\}/';

    /**
     * The field name written inside a token: formatting tags removed, entities decoded, trimmed.
     */
    public static function nameOf(string $inner): string
    {
        return trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * The tokens of the text (plain text or sanitised HTML) that are not in the list, each once, in order of appearance.
     * Text that only looks like a field (`{contact.name}`) is not a token.
     *
     * @return list<string>
     */
    public static function unknownIn(string $text): array
    {
        preg_match_all(self::TOKEN_PATTERN, $text, $matches);

        $unknown = [];

        foreach ($matches[1] as $inner) {
            $name = self::nameOf($inner);

            if (! array_key_exists($name, self::FIELDS) && ! in_array($name, $unknown, true)) {
                $unknown[] = $name;
            }
        }

        return $unknown;
    }

    /**
     * The tokens of the text (plain text or sanitised HTML) that are in the list, each once, in order of appearance.
     *
     * @return list<string>
     */
    public static function knownIn(string $text): array
    {
        preg_match_all(self::TOKEN_PATTERN, $text, $matches);

        $known = [];

        foreach ($matches[1] as $inner) {
            $name = self::nameOf($inner);

            if (array_key_exists($name, self::FIELDS) && ! in_array($name, $known, true)) {
                $known[] = $name;
            }
        }

        return $known;
    }

    /**
     * The validation sentence for known fields that are still in a subject or a message (FEAT-198).
     *
     * @param  list<string>  $names
     */
    public static function unfilledMessage(array $names): string
    {
        $listed = implode(', ', array_map(fn (string $name): string => '{{'.$name.'}}', $names));

        return count($names) === 1
            ? "The merge field {$listed} is not filled in. Replace it with your own words."
            : "The merge fields {$listed} are not filled in. Replace them with your own words.";
    }

    /**
     * The value of every field for the records at hand (FEAT-198): exactly the keys of `FIELDS`, null when there is no
     * value (no record, or a blank one).
     *
     * @return array<string, ?string>
     */
    public static function valuesFor(?Contact $contact, ?Company $company, ?Deal $deal, User $user, Organization $organization): array
    {
        $name = $contact?->name;
        $words = $name === null ? [] : preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $email = $contact === null ? '' : mb_strtolower(trim((string) $contact->email));

        $values = [
            'contact.name' => $name,
            'contact.first_name' => $words[0] ?? null,
            'contact.email' => $email,
            'company.name' => $company?->name,
            'deal.name' => $deal?->title,
            'user.name' => $user->name,
            'user.email' => $user->email,
            'organization.name' => $organization->name,
        ];

        return array_map(fn (?string $value): ?string => $value === null || trim($value) === '' ? null : $value, $values);
    }

    /**
     * Replaces every token of a known field that has a value by that value, whitespace collapsed (escaped as text when
     * `$asHtml`, and the result then cut down to the contact-mail allow-list). Any other token stays as written. One
     * pass: a value holding `{{…}}` is not expanded again. The text is never evaluated.
     *
     * @param  array<string, ?string>  $values
     */
    public static function fill(string $text, array $values, bool $asHtml): string
    {
        $filled = preg_replace_callback(self::TOKEN_PATTERN, function (array $match) use ($values, $asHtml): string {
            $name = self::nameOf($match[1]);
            $value = array_key_exists($name, self::FIELDS) ? ($values[$name] ?? null) : null;

            if ($value === null || trim($value) === '') {
                return $match[0];
            }

            $value = (string) preg_replace('/\s+/u', ' ', trim($value));

            return $asHtml ? e($value) : $value;
        }, $text);

        $filled = $filled ?? $text;

        return $asHtml ? ContactMailBody::sanitize($filled) : $filled;
    }

    /**
     * The validation sentence for unknown fields.
     *
     * @param  list<string>  $unknown
     */
    public static function unknownMessage(array $unknown): string
    {
        $listed = implode(', ', array_map(fn (string $name): string => '{{'.$name.'}}', $unknown));
        $noun = count($unknown) === 1 ? 'field' : 'fields';

        return "Unknown merge {$noun} {$listed}. Use one of the merge fields listed below.";
    }

    /**
     * The helper text listing every field.
     */
    public static function helperText(): string
    {
        $listed = implode(', ', array_map(fn (string $name): string => '{{'.$name.'}}', array_keys(self::FIELDS)));

        return "Merge fields: {$listed}.";
    }
}
