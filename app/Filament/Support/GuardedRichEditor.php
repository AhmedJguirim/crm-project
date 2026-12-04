<?php

namespace App\Filament\Support;

use App\Support\Security\SecurityLog;
use Filament\Forms\Components\RichEditor;
use Throwable;

/**
 * The only rich-text editor of the app (FEAT-190, `tests/Arch/RichEditorFieldsTest.php`). Filament's editor turns a
 * non-array state into a document before any `afterStateUpdated()` callback runs, and a forged value (a number, a
 * list that is no document) throws there, so the guard has to be a subclass: a state the editor cannot read is
 * refused as it arrives, logged, and emptied, so the form's own rules answer with a validation error.
 */
final class GuardedRichEditor extends RichEditor
{
    public const string GUARD = 'rich_editor_state';

    /**
     * Whether the editor can turn this state into HTML: nothing, an HTML string or a document whose `content` is a list.
     */
    public static function isReadable(RichEditor $editor, mixed $state): bool
    {
        if ($state === null) {
            return true;
        }

        if (! is_string($state) && ! is_array($state)) {
            return false;
        }

        if (is_array($state) && ! is_array($state['content'] ?? null)) {
            return false;
        }

        try {
            $editor->getTipTapEditor()->setContent($state)->getHTML();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The backstop for a state that arrived without a path of this field (a parent path such as the whole action data
     * is updated): it is logged, the real state is emptied (Filament's `getState()` re-reads it after validation) and
     * validation sees `null`.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mutateStateForValidationUsing(function (mixed $state): mixed {
            if (self::isReadable($this, $state)) {
                return $state;
            }

            SecurityLog::forgedValue(self::GUARD);

            $this->rawState(null);

            return null;
        });
    }

    public function callAfterStateUpdated(bool $shouldBubbleToParents = true): static
    {
        if (! self::isReadable($this, $this->getRawState())) {
            SecurityLog::forgedValue(self::GUARD);

            $this->rawState(null);
        }

        return parent::callAfterStateUpdated($shouldBubbleToParents);
    }
}
