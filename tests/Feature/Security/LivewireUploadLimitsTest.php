<?php

use App\Http\Middleware\LimitTemporaryUploadFiles;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Spatie\SimpleExcel\SimpleExcelWriter;

beforeEach(function () {
    Storage::fake('tmp-for-tests');

    $this->uploadMessage = fn (int $minutes): string => 'Too many uploads in a short time. Please try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.';

    $this->postUpload = function (?User $user, string $name = 'logo.png') {
        $url = (new GenerateSignedUploadUrl)->forLocal();
        $request = $user === null ? $this : $this->actingAs($user);

        return $request->post($url, ['files' => [UploadedFile::fake()->create($name, 10)]], ['Accept' => 'application/json']);
    };

    $this->typeMessage = 'This file type is not accepted. Check the accepted types under the field.';

    $this->realFile = function (string $clientName, string $content): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'sec54');
        file_put_contents($path, $content);

        return new UploadedFile($path, $clientName, null, null, true);
    };

    $this->postFile = fn (User $user, UploadedFile $file) => $this->actingAs($user)
        ->post((new GenerateSignedUploadUrl)->forLocal(), ['files' => [$file]], ['Accept' => 'application/json']);

    $this->uploadedFiles = fn (): array => Storage::disk('tmp-for-tests')->allFiles('livewire-tmp');
});

it('lets a signed-in user upload a temporary file', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    ($this->postUpload)($user)->assertOk()->assertJsonCount(1, 'paths');

    expect(($this->uploadedFiles)())->toHaveCount(2);
});

it('refuses a guest holding a valid signed url and writes nothing', function () {
    ($this->postUpload)(null, 'x.bin')->assertUnauthorized();

    expect(($this->uploadedFiles)())->toBeEmpty();
});

it('redirects a guest posting without the json header to the login page and writes nothing', function () {
    $url = (new GenerateSignedUploadUrl)->forLocal();

    $this->post($url, ['files' => [UploadedFile::fake()->create('x.bin', 10)]])->assertRedirect(route('login'));

    expect(($this->uploadedFiles)())->toBeEmpty();
});

it('refuses the eleventh upload in a minute with a message on the field', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    foreach (range(1, 10) as $ignored) {
        ($this->postUpload)($user)->assertOk();
    }

    $response = ($this->postUpload)($user)->assertStatus(422);

    expect($response->json('errors')['files.0'][0])->toBe(($this->uploadMessage)(1))
        ->and($response->json('message'))->toBe(($this->uploadMessage)(1))
        ->and($response->headers->has('Retry-After'))->toBeTrue()
        ->and(($this->uploadedFiles)())->toHaveCount(20);
});

it('gives the minute budget back after a minute', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00:00', 'UTC'));

    foreach (range(1, 10) as $ignored) {
        ($this->postUpload)($user)->assertOk();
    }

    ($this->postUpload)($user)->assertStatus(422);

    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:01:01', 'UTC'));

    ($this->postUpload)($user)->assertOk();
});

it('gives each user their own budget', function () {
    $ana = User::factory()->create(['email' => 'ana@example.com']);
    $ben = User::factory()->create(['email' => 'ben@example.com']);

    foreach (range(1, 10) as $ignored) {
        ($this->postUpload)($ana)->assertOk();
    }

    ($this->postUpload)($ana)->assertStatus(422);
    ($this->postUpload)($ben)->assertOk();
});

it('refuses an upload over the hourly budget and says how long to wait', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00:00', 'UTC'));

    foreach (range(1, 3) as $round) {
        foreach (range(1, 10) as $ignored) {
            ($this->postUpload)($user)->assertOk();
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00:00', 'UTC')->addMinutes($round * 2));
    }

    $response = ($this->postUpload)($user)->assertStatus(422);

    expect($response->json('errors')['files.0'][0])->toStartWith('Too many uploads in a short time. Please try again in ')
        ->and($response->json('errors')['files.0'][0])->toEndWith(' minutes.')
        ->and($response->json('errors')['files.0'][0])->not->toContain('1 minutes');
});

it('defines the minute, hour and day budgets per user', function () {
    $user = User::factory()->create();
    $request = Request::create('/livewire/upload-file', 'POST');
    $request->setUserResolver(fn () => $user);

    $limits = RateLimiter::limiter('livewire-uploads')($request);

    expect($limits)->toHaveCount(3)
        ->and(collect($limits)->pluck('maxAttempts')->all())->toBe([10, 30, 100])
        ->and(collect($limits)->pluck('decaySeconds')->all())->toBe([60, 3600, 86400])
        ->and(collect($limits)->pluck('key')->all())->toBe(['minute|'.$user->id, 'hour|'.$user->id, 'day|'.$user->id]);
});

it('words the refusal in whole minutes from the retry-after header', function (int $seconds, string $expected) {
    $user = User::factory()->create();
    $request = Request::create('/livewire/upload-file', 'POST');
    $request->setUserResolver(fn () => $user);

    foreach (RateLimiter::limiter('livewire-uploads')($request) as $limit) {
        $json = ($limit->responseCallback)($request, ['Retry-After' => $seconds]);

        expect($json->getStatusCode())->toBe(422)
            ->and($json->getData(true)['errors']['files.0'])->toBe([$expected])
            ->and($json->getData(true)['message'])->toBe($expected)
            ->and($json->headers->get('Retry-After'))->toBe((string) $seconds);
    }
})->with([
    'no wait left' => [0, 'Too many uploads in a short time. Please try again in 1 minute.'],
    'under a minute' => [45, 'Too many uploads in a short time. Please try again in 1 minute.'],
    'two minutes rounded up' => [61, 'Too many uploads in a short time. Please try again in 2 minutes.'],
    'an hour' => [3600, 'Too many uploads in a short time. Please try again in 60 minutes.'],
]);

it('refuses a post carrying more than one file with a message on the field and writes nothing', function (array $keys) {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $url = (new GenerateSignedUploadUrl)->forLocal();

    $payload = match ($keys) {
        ['files', 'files'] => ['files' => [UploadedFile::fake()->create('a.png', 10), UploadedFile::fake()->create('b.png', 10)]],
        ['files', 'other'] => ['files' => [UploadedFile::fake()->create('a.png', 10)], 'other' => [UploadedFile::fake()->create('b.png', 10)]],
        default => ['files' => [[UploadedFile::fake()->create('a.png', 10), UploadedFile::fake()->create('b.png', 10)]]],
    };

    $response = $this->actingAs($user)->post($url, $payload, ['Accept' => 'application/json'])->assertStatus(422);

    expect($response->json('message'))->toBe('Upload one file at a time.')
        ->and($response->json('errors')['files.0'])->toBe(['Upload one file at a time.'])
        ->and(($this->uploadedFiles)())->toBeEmpty();
})->with([
    'two files under files' => [['files', 'files']],
    'one under files and one under another key' => [['files', 'other']],
    'two files nested one level deeper' => [['nested']],
]);

it('spends the budget on a refused multi-file post', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $url = (new GenerateSignedUploadUrl)->forLocal();

    foreach (range(1, 10) as $ignored) {
        $this->actingAs($user)
            ->post($url, ['files' => [UploadedFile::fake()->create('a.png', 10), UploadedFile::fake()->create('b.png', 10)]], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Upload one file at a time.');
    }

    $response = ($this->postUpload)($user)->assertStatus(422);

    expect($response->json('message'))->toBe(($this->uploadMessage)(1))
        ->and(($this->uploadedFiles)())->toBeEmpty();
});

it('refuses a guest posting several files at the sign-in step and writes nothing', function () {
    $url = (new GenerateSignedUploadUrl)->forLocal();

    $this->post($url, ['files' => [UploadedFile::fake()->create('a.png', 10), UploadedFile::fake()->create('b.png', 10)]], ['Accept' => 'application/json'])
        ->assertUnauthorized();

    expect(($this->uploadedFiles)())->toBeEmpty();
});

it('runs the one-file guard after sign-in and the throttle on the upload route', function () {
    $middleware = Route::getRoutes()->getByName('livewire.upload-file')->gatherMiddleware();

    expect(array_values(array_filter($middleware, fn ($class): bool => is_string($class) && ! in_array($class, ['web']))))
        ->toBe(['auth', 'throttle:livewire-uploads', LimitTemporaryUploadFiles::class]);
});

it('stores a file of an accepted type', function (string $name, string $content) {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    ($this->postFile)($user, ($this->realFile)($name, $content))->assertOk()->assertJsonCount(1, 'paths');

    expect(($this->uploadedFiles)())->toHaveCount(2);
})->with([
    'a semicolon csv, sniffed as text/plain' => ['contacts.csv', "email;name\nana@example.com;Ana\n"],
    'a csv with a utf-8 bom' => ['contacts.csv', "\xEF\xBB\xBFemail;prénom\nana@example.com;Zoé\n"],
    'a comma csv, sniffed as text/csv' => ['contacts.csv', "email,first_name,last_name\na@example.com,Ana,Lopez\n"],
    'a windows-1252 csv' => ['contacts.csv', mb_convert_encoding("email;prénom\nana@example.com;Zoé\n", 'Windows-1252', 'UTF-8')],
]);

it('stores a real xlsx written by the import template writer', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $path = tempnam(sys_get_temp_dir(), 'sec54').'.xlsx';
    SimpleExcelWriter::create($path)->addRow(['email' => 'ana@example.com', 'name' => 'Ana'])->close();

    ($this->postFile)($user, new UploadedFile($path, 'contacts.xlsx', null, null, true))->assertOk()->assertJsonCount(1, 'paths');

    expect(($this->uploadedFiles)())->toHaveCount(2);
});

it('stores a real png logo', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();

    ($this->postFile)($user, ($this->realFile)('logo.png', $png))->assertOk()->assertJsonCount(1, 'paths');

    expect(($this->uploadedFiles)())->toHaveCount(2);
});

it('refuses a php file named logo.png before writing it', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    $response = ($this->postFile)($user, ($this->realFile)('logo.png', '<?php echo 1;'))->assertStatus(422);

    expect($response->json('errors')['files.0'])->toBe([$this->typeMessage])
        ->and(($this->uploadedFiles)())->toBeEmpty();
});

it('refuses an html file named contacts.csv before writing it', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    $response = ($this->postFile)($user, ($this->realFile)('contacts.csv', '<html><body>x</body></html>'))->assertStatus(422);

    expect($response->json('errors')['files.0'])->toBe([$this->typeMessage])
        ->and(($this->uploadedFiles)())->toBeEmpty();
});

it('refuses a zip and an unknown binary before writing them', function (UploadedFile $file) {
    $user = User::factory()->create(['email' => 'ana@example.com']);

    $response = ($this->postFile)($user, $file)->assertStatus(422);

    expect($response->json('errors')['files.0'])->toBe([$this->typeMessage])
        ->and(($this->uploadedFiles)())->toBeEmpty();
})->with([
    'a zip' => fn () => UploadedFile::fake()->create('archive.zip', 10, 'application/zip'),
    'a bin file' => fn () => UploadedFile::fake()->create('x.bin', 10),
]);

it('stores a real pdf for the attachments of the contact Send email and refuses a real zip with the new sentence', function () {
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $zipPath = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('a.txt', 'x');
    $zip->close();

    ($this->postFile)($user, ($this->realFile)('report.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"))->assertOk()->assertJsonCount(1, 'paths');

    $stored = ($this->uploadedFiles)();
    $response = ($this->postFile)($user, ($this->realFile)('archive.zip', (string) file_get_contents($zipPath)))->assertStatus(422);

    expect($response->json('errors')['files.0'])->toBe(['This file type is not accepted. Check the accepted types under the field.'])
        ->and(($this->uploadedFiles)())->toBe($stored);
});

it('does not mention the word files in the type message, which livewire rewrites', function () {
    expect(trans('validation.custom')['files.*']['mimetypes'])->not->toContain('files');
});

it('keeps the maximum size rule next to the type rule', function () {
    $rules = config('livewire.temporary_file_upload.rules');

    expect($rules)->toContain('required', 'file', 'max:12288')
        ->and(collect($rules)->filter(fn (string $rule): bool => str_starts_with($rule, 'mimetypes:'))->count())->toBe(1);
});
