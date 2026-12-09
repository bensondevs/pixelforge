<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Jobs;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PromptEdit\Generations\Jobs\StoreGenerationImage;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Tests\Support\GenerationPayload;
use PromptEdit\Pixelforge\Exceptions\Transport\RequestFailed;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Pixelforge's image link is good for about a day, and a history page has to show a month later.
 *
 * So the app keeps its own copy of every picture it billed for. This runs as a job rather than inline
 * with the settlement because the two callers reach it from opposite ends of a request: the submit path
 * still holds the bytes, while a webhook-settled generation has nothing but a url to fetch. One code
 * path for both is the point - a copy stored only from the response would silently be missing for every
 * generation the app learnt about late.
 *
 * What it must never do is write a path for bytes it does not have. A row claiming a stored image that
 * was never written turns a working provider link into a broken thumbnail.
 */
const PNG_BYTES = "\x89PNG\r\n\x1a\n";

beforeEach(function () {
    config()->set('ai.providers.pixelforge', [
        'driver' => 'pixelforge',
        'key' => 'pk_test_0123456789abcdef',
        'url' => 'https://pixelforge.test/v1',
        'webhook_secret' => 'whsec_test_0123456789abcdef',
        'model' => 'pixelforge-image-1',
    ]);

    Storage::fake('public');
});

/**
 * A generation the provider has finished and this app has billed, waiting for its copy.
 *
 * @param  array<string, mixed>  $overrides
 */
function stored(array $overrides = []): Generation
{
    return Generation::factory()->succeeded()->create([
        'image_url' => GenerationPayload::imageUrl(),
        'image_url_expires_at' => now()->addDay(),
        'image_path' => null,
        'image_disk' => null,
        ...$overrides,
    ]);
}

function store(Generation $generation): void
{
    (new StoreGenerationImage($generation))->handle(app(GenerationsHttpClient::class));
}

function expectedPath(Generation $generation): string
{
    return rtrim((string) config('generations.image_path'), '/') . '/' . $generation->uuid . '.png';
}

it('keeps its own copy of a picture the provider will stop serving tomorrow', function () {
    $generation = stored();

    Http::fake(['https://pixelforge.test/*' => Http::response(PNG_BYTES, 200, ['Content-Type' => 'image/png'])]);

    store($generation);

    $disk = (string) config('generations.image_disk');

    Storage::disk($disk)->assertExists(expectedPath($generation));

    $fresh = $generation->fresh();

    expect($fresh?->image_path)->toBe(expectedPath($generation))
        ->and($fresh?->image_disk)->toBe($disk);
});

it('puts the copy on a disk that can answer with a url', function () {
    $disk = (string) config('generations.image_disk');

    // Pixelforge's own link dies in a day, so the durable copy is what the history page shows, and the
    // page links straight at it rather than streaming bytes through a controller. The private default
    // disk has no url root at all - asking it for one throws - so inheriting FILESYSTEM_DISK would
    // turn every stored generation into a 500 the first time somebody opened their history.
    expect($disk)->not->toBe((string) config('filesystems.default'))
        ->and(config("filesystems.disks.{$disk}.url"))->not->toBeNull();
});

it('fetches the bytes over the signed url without the api credentials', function () {
    $generation = stored();

    Http::fake(['https://pixelforge.test/*' => Http::response(PNG_BYTES, 200, ['Content-Type' => 'image/png'])]);

    store($generation);

    Http::assertSent(
        fn (Request $request): bool => $request->url() === GenerationPayload::imageUrl()
        && $request->method() === 'GET'
        && ! $request->hasHeader('Authorization'),
    );
});

it('leaves a generation that already has a copy on disk alone', function () {
    $generation = stored(['image_path' => 'generations/already.png', 'image_disk' => 'public']);

    Http::fake(['https://pixelforge.test/*' => Http::response(PNG_BYTES, 200)]);

    store($generation);

    Http::assertNothingSent();

    expect($generation->fresh()?->image_path)->toBe('generations/already.png');
});

it('does not chase a link that expired before this job got to it', function () {
    $generation = stored(['image_url_expires_at' => now()->subHour()]);

    Http::fake(['https://pixelforge.test/*' => Http::response(PNG_BYTES, 200)]);

    store($generation);

    Http::assertNothingSent();

    expect($generation->fresh()?->image_path)->toBeNull()
        ->and($generation->fresh()?->image_disk)->toBeNull();
});

it('records nothing when the provider has no picture to give', function () {
    $generation = stored(['image_url' => null]);

    Http::fake(['https://pixelforge.test/*' => Http::response(PNG_BYTES, 200)]);

    store($generation);

    Http::assertNothingSent();

    expect($generation->fresh()?->image_path)->toBeNull();
});

it('fails rather than record a copy it never wrote', function () {
    $generation = stored();

    Http::fake(['https://pixelforge.test/*' => Http::response('the link has expired', 404)]);

    // A revoked signed link answers from the cdn with no error envelope, so the client reports a plain
    // failed request. Either way the job raises rather than recording a copy it never wrote.
    expect(fn () => store($generation))->toThrow(RequestFailed::class);

    $fresh = $generation->fresh();

    expect($fresh?->image_path)->toBeNull()
        ->and(Storage::disk((string) config('generations.image_disk'))->missing(expectedPath($generation)))->toBeTrue();
});
