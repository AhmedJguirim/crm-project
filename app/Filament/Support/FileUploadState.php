<?php

namespace App\Filament\Support;

use App\Support\Security\SecurityLog;
use Filament\Forms\Components\FileUpload;

/**
 * A forged path to a file already on the disk is refused on every file upload and logged (SEC-76). The browser sends an
 * upload's state; a string in it is a stored path, which is only accepted when it is the record's saved value.
 */
final class FileUploadState
{
    public const string GUARD = 'file_upload_path';

    /**
     * Turns Filament's path tampering rule on for every file upload of the app. Its allow callback only runs for a
     * path that is not the record's saved value, so it logs the refusal and refuses.
     */
    public static function register(): void
    {
        FileUpload::configureUsing(fn (FileUpload $component): FileUpload => $component->preventFilePathTampering(allowFilePathUsing: function (): bool {
            SecurityLog::forgedValue(self::GUARD);

            return false;
        }));
    }
}
