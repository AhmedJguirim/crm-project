<?php

namespace App\Support\Mail;

use App\Models\User;

/**
 * A user's email signature (FEAT-192): one rich-text block per user, written on the profile page, sanitised with the
 * contact-mail allow-list on every write and again on use, and put at the end of the message in the Send email modal.
 * Nothing is added at send time: what the editor shows is what is sent.
 */
final class EmailSignature
{
    public const int MAX_HTML_BYTES = 10_000;

    public const int MAX_TEXT_LENGTH = 1_000;

    /**
     * Why this editor HTML cannot be saved as a signature, or null when it can (an empty signature is valid): too many
     * bytes, too many characters of text, or a `{{ … }}` merge-field token (the signature is put in the editor as is).
     */
    public static function problem(string $html): ?string
    {
        if (strlen($html) > self::MAX_HTML_BYTES) {
            return 'The signature has too much formatting. Remove some formatting or shorten it.';
        }

        $sanitized = ContactMailBody::sanitize($html);

        if (mb_strlen(ContactMailBody::toText($sanitized)) > self::MAX_TEXT_LENGTH) {
            return 'The signature must not be longer than '.number_format(self::MAX_TEXT_LENGTH).' characters.';
        }

        if (preg_match(MergeFields::TOKEN_PATTERN, $sanitized) === 1) {
            return 'A signature cannot contain merge fields like {{user.name}}. Type the text itself.';
        }

        return null;
    }

    /**
     * The user's signature as safe HTML, sanitised again on use (defence in depth), or null when there is none.
     */
    public static function of(User $user): ?string
    {
        $stored = $user->email_signature;

        if ($stored === null) {
            return null;
        }

        $clean = ContactMailBody::sanitize($stored);

        return ContactMailBody::toText($clean) === '' ? null : $clean;
    }

    /**
     * The message with the signature after it, one empty paragraph in between; the message alone when there is none.
     */
    public static function append(string $messageHtml, ?string $signature): string
    {
        return $signature === null ? $messageHtml : $messageHtml.'<p></p>'.$signature;
    }
}
