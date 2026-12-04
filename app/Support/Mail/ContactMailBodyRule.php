<?php

namespace App\Support\Mail;

use App\Filament\Support\GuardedRichEditor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The validation rule of the message field (FEAT-190). It is implicit, so it also runs on a null state (an empty or
 * refused editor state), and fails with the sentence of `ContactMailBody::problem()`.
 */
final class ContactMailBodyRule implements ValidationRule
{
    public bool $implicit = true;

    public function __construct(private readonly GuardedRichEditor $editor) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $html = $value === null ? '' : $this->editor->getTipTapEditor()->setContent($value)->getHTML();
        $problem = ContactMailBody::problem($html);

        if ($problem !== null) {
            $fail($problem);
        }
    }
}
