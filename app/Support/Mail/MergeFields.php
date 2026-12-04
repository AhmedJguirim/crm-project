<?php

namespace App\Support\Mail;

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
