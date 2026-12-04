<?php

use Symfony\Component\Finder\Finder;

/*
 * FEAT-190: every rich-text editor of the app is a GuardedRichEditor, which refuses a forged editor state
 * (a plain RichEditor answers it with a 500).
 */

test('no file under app/ builds a plain RichEditor', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/app')->name('*.php') as $file) {
        if (preg_match('/(?<!\w)RichEditor::make\s*\(/', $file->getContents()) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([], 'Use App\Filament\Support\GuardedRichEditor::make() instead of RichEditor::make(): '.implode(', ', $offenders));
});

test('the pattern tells a plain editor from the guarded one', function () {
    $pattern = '/(?<!\w)RichEditor::make\s*\(/';

    expect(preg_match($pattern, 'RichEditor::make(\'x\')'))->toBe(1)
        ->and(preg_match($pattern, '\Filament\Forms\Components\RichEditor::make (\'x\')'))->toBe(1)
        ->and(preg_match($pattern, 'GuardedRichEditor::make(\'x\')'))->toBe(0);
});
