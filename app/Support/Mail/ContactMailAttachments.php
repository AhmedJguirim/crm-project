<?php

namespace App\Support\Mail;

use App\Support\Security\SecurityLog;
use App\Support\Security\VirusScanner;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * The files attached to a contact mail (FEAT-193). Nothing the browser says about a file is trusted: the type is read
 * from the file's content and must match the extension, the size is measured on the server and the name is cleaned
 * before it reaches a mail header or a note. A file waits on the private `local` disk under a server-built name
 * (`o{organization}-{ulid}.{extension}`, the client name never reaches a path) until its ledger row is final, then it
 * is deleted (`ContactMail`), with `uploads:prune` as the backstop.
 */
final class ContactMailAttachments
{
    public const string DISK = 'local';

    public const string DIRECTORY = 'contact-mail-attachments';

    public const int MAX_FILES = 5;

    public const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    public const int MAX_TOTAL_BYTES = 15 * 1024 * 1024;

    /**
     * The allow-list: extension => the content types it may sniff as. The first type is the one sent in the mail.
     * No archives, executables, scripts, HTML, SVG, legacy or macro Office formats.
     *
     * @var array<string, list<string>>
     */
    public const array TYPES = [
        'pdf' => ['application/pdf'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'odt' => ['application/vnd.oasis.opendocument.text'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'txt' => ['text/plain'],
    ];

    private const string TYPES_SENTENCE = 'Attach a PDF, an image (PNG, JPEG, GIF or WebP), a Word, Excel or PowerPoint file (.docx, .xlsx, .pptx), an OpenDocument file (.odt, .ods), a CSV or a text file.';

    /**
     * What the field's browser-side type rule accepts: every type of `TYPES`, plus the type Windows browsers give a .csv.
     *
     * @return list<string>
     */
    public static function acceptedFileTypes(): array
    {
        return array_values(array_unique([...array_merge(...array_values(self::TYPES)), 'application/vnd.ms-excel']));
    }

    /**
     * The sentence shown when a file's type is not on the list (also the field's `mimetypes` message).
     */
    public static function typeMessage(): string
    {
        return 'This file type cannot be attached. '.self::TYPES_SENTENCE;
    }

    /**
     * The client's file name made safe for a mail header and a note: no control characters (CR, LF, NUL), no bidi
     * overrides, no slashes, no path, at most 100 characters before the lower-cased extension of letters and digits.
     */
    public static function displayName(string $clientName): string
    {
        $extension = self::extensionOf($clientName);
        $base = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\/\\\\]/u', '', pathinfo($clientName, PATHINFO_FILENAME));
        $base = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $base), ' .'), 0, 100);

        return ($base === '' ? 'attachment' : $base).($extension === '' ? '' : '.'.$extension);
    }

    /**
     * Why this one file cannot be attached (first match wins), or null. The type is sniffed from the file itself
     * with `finfo`, never taken from `getMimeType()` or the browser.
     */
    public static function fileProblem(mixed $file, int $totalBytes): ?string
    {
        if (! $file instanceof TemporaryUploadedFile || ! $file->exists()) {
            return 'Attach the files again.';
        }

        $name = self::displayName($file->getClientOriginalName());
        $extension = self::extensionOf($file->getClientOriginalName());

        if (! array_key_exists($extension, self::TYPES)) {
            return "{$name} cannot be attached. ".self::TYPES_SENTENCE;
        }

        $size = $file->getSize();

        if ($size === 0) {
            return "{$name} is empty.";
        }

        if ($size > self::MAX_FILE_BYTES) {
            return "{$name} is larger than 10 MB.";
        }

        if ($totalBytes > self::MAX_TOTAL_BYTES) {
            return 'The attachments are larger than 15 MB together. Remove some files or send them in separate emails.';
        }

        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());

        if (! is_string($sniffed) || ! in_array($sniffed, self::TYPES[$extension], true)) {
            return "{$name} does not look like a .{$extension} file. Attach the original file.";
        }

        return null;
    }

    /**
     * Why these files cannot be attached, or null: more than `MAX_FILES`, or the first file that fails `fileProblem()`.
     *
     * @param  array<array-key, mixed>  $files
     */
    public static function problem(array $files): ?string
    {
        if (count($files) > self::MAX_FILES) {
            return 'You can attach at most 5 files.';
        }

        $totalBytes = self::totalBytes($files);

        foreach ($files as $file) {
            $problem = self::fileProblem($file, $totalBytes);

            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * Scans the uploaded files with ClamAV (FEAT-199), after `problem()` accepted them, and returns why they cannot be
     * sent, or null. Nothing is scanned when `security.antivirus.enabled` is not true or no item is an upload. An infected
     * file is deleted at once and stops the loop (reason `virus`, with the cleaned signature, which is logged and never
     * shown). When clamd cannot answer, the reason is `scanner_unavailable` unless `when_unavailable` is exactly `allow`:
     * then one `contact_mail.attachment_not_scanned` warning is logged, scanning stops and the files pass.
     *
     * @param  array<array-key, mixed>  $files
     * @return array{reason: 'virus'|'scanner_unavailable', message: string, signature: ?string}|null
     */
    public static function scanProblem(array $files): ?array
    {
        if (config('security.antivirus.enabled') !== true) {
            return null;
        }

        foreach ($files as $file) {
            if (! $file instanceof TemporaryUploadedFile) {
                continue;
            }

            $result = app(VirusScanner::class)->scan((string) $file->getRealPath());

            if ($result->isInfected()) {
                $name = self::displayName($file->getClientOriginalName());
                rescue(fn (): bool => $file->delete());

                return [
                    'reason' => 'virus',
                    'message' => "{$name} looks like it contains a virus, so the email was not sent. Remove the file and try again.",
                    'signature' => $result->signature,
                ];
            }

            if ($result->isClean()) {
                continue;
            }

            if (config('security.antivirus.when_unavailable') !== 'allow') {
                return [
                    'reason' => 'scanner_unavailable',
                    'message' => 'The virus scan of the attachments is not available right now, so the email was not sent. Try again in a few minutes, or send the email without attachments.',
                    'signature' => null,
                ];
            }

            SecurityLog::warning('contact_mail.attachment_not_scanned', auth()->user(), ['file_count' => count($files)]);

            return null;
        }

        return null;
    }

    /**
     * The sum of the sizes of the uploaded files in the list (anything else counts for nothing).
     *
     * @param  array<array-key, mixed>  $files
     */
    public static function totalBytes(array $files): int
    {
        $total = 0;

        foreach ($files as $file) {
            if ($file instanceof TemporaryUploadedFile && $file->exists()) {
                $total += (int) $file->getSize();
            }
        }

        return $total;
    }

    /**
     * Copies each checked file to the private disk under a server-built name and returns what the queued mail holds.
     * When one cannot be written, what this call stored is deleted again.
     *
     * @param  list<TemporaryUploadedFile>  $files
     * @return list<array{path: string, name: string, mime: string}>
     *
     * @throws RuntimeException when a file could not be stored
     */
    public static function store(int $organizationId, array $files): array
    {
        $stored = [];

        foreach ($files as $file) {
            $extension = self::extensionOf($file->getClientOriginalName());
            $path = self::DIRECTORY.'/o'.$organizationId.'-'.strtolower((string) Str::ulid()).'.'.$extension;
            $stream = $file->readStream();
            $written = is_resource($stream) && array_key_exists($extension, self::TYPES) && Storage::disk(self::DISK)->writeStream($path, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $written || ! Storage::disk(self::DISK)->exists($path)) {
                self::delete($organizationId, [...$stored, ['path' => $path, 'name' => '', 'mime' => '']]);

                throw new RuntimeException('Attachment not stored.');
            }

            $stored[] = [
                'path' => $path,
                'name' => self::displayName($file->getClientOriginalName()),
                'mime' => self::TYPES[$extension][0],
            ];
        }

        return $stored;
    }

    /**
     * Whether the path is one this class builds for this organization: nothing else is ever read or deleted.
     */
    public static function isStoredPath(int $organizationId, string $path): bool
    {
        $extensions = implode('|', array_keys(self::TYPES));

        return preg_match('/\A'.self::DIRECTORY.'\/o'.$organizationId.'-[0-9a-z]{26}\.(?:'.$extensions.')\z/', $path) === 1;
    }

    /**
     * Deletes the stored files of the organization in the list. A path that is not this organization's is skipped, and a
     * failure is reported, never thrown.
     *
     * @param  list<array{path: string, name: string, mime: string}>  $attachments
     */
    public static function delete(int $organizationId, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            if (! self::isStoredPath($organizationId, $attachment['path'])) {
                continue;
            }

            rescue(fn (): bool => Storage::disk(self::DISK)->delete($attachment['path']));
        }
    }

    private static function extensionOf(string $clientName): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($clientName, PATHINFO_EXTENSION)));
    }
}
