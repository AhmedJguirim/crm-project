<?php

namespace App\Support;

use App\Models\Organization;
use finfo;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class OrganizationLogo
{
    public const MAX_PIXELS = 4_000_000;

    public const PRINTABLE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * The organization's logo as a `data:` URI for the invoice PDF, or null when there is no logo that can be printed
     * safely: the path is outside `organization-logos/`, the file is missing, its content is not a raster image of a
     * printable type, or it has too many pixels to decode. The PDF is then rendered without a logo.
     */
    public static function dataUri(Organization $organization): ?string
    {
        try {
            $path = $organization->logo_path;

            if (! is_string($path) || preg_match('/^organization-logos\/[A-Za-z0-9_-][A-Za-z0-9._-]*\z/', $path) !== 1) {
                return null;
            }

            $bytes = Storage::disk('local')->get($path);

            if ($bytes === null || $bytes === '') {
                return null;
            }

            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

            if (! in_array($mime, self::PRINTABLE_MIME_TYPES, true)) {
                return null;
            }

            $size = getimagesizefromstring($bytes);

            if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
                return null;
            }

            return 'data:'.$mime.';base64,'.base64_encode($bytes);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
