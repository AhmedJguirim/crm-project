<?php

namespace App\Filament\Support;

use App\Support\Security\SecurityLog;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * A forged path to a file already on the disk is refused on every file upload and logged (SEC-76). The browser sends an
 * upload's state; a string in it is a stored path, which is only accepted when it is the record's saved value. A forged
 * state that is not an array of uploads and paths is normalised on arrival and before validation, so it is refused, not
 * a 500 (BUG-103).
 */
final class FileUploadState
{
    public const string GUARD = 'file_upload_path';

    /**
     * Turns Filament's path tampering rule on for every file upload of the app. Its allow callback only runs for a
     * path that is not the record's saved value, so it logs the refusal and refuses. Two hooks normalise the state: one
     * when the browser updates it (so the preview and remove calls never see a scalar) and one before validation.
     */
    public static function register(): void
    {
        FileUpload::configureUsing(fn (FileUpload $component): FileUpload => $component
            ->preventFilePathTampering(allowFilePathUsing: function (): bool {
                SecurityLog::forgedValue(self::GUARD);

                return false;
            })
            ->afterStateUpdated(function (FileUpload $component): void {
                $state = $component->getRawState();
                $normalised = self::normalise($state);

                if ($normalised !== $state) {
                    $component->rawState($normalised);
                }
            })
            ->mutateStateForValidationUsing(fn (mixed $state): ?array => self::normalise($state)));
    }

    /**
     * A legitimate upload state is an array of uploaded files and stored paths. Anything else is turned into a list of
     * paths, an unusable item becoming an empty path, so Filament never receives a scalar and SEC-76's tampering rule
     * refuses it (BUG-103).
     *
     * @return array<array-key, TemporaryUploadedFile|string>|null
     */
    public static function normalise(mixed $state): ?array
    {
        if (blank($state)) {
            return null;
        }

        $items = [];

        foreach (Arr::wrap($state) as $key => $item) {
            $items[$key] = ($item instanceof TemporaryUploadedFile || is_string($item)) ? $item : '';
        }

        return $items;
    }
}
