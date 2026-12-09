<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\DataTransferObjects;

use InvalidArgumentException;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeGenerationPage;
use PromptEdit\Pixelforge\Tests\Support\PixelforgeFixture;

/**
 * One page of GET /v1/generations.
 *
 * The list endpoint is the only place the provider hands out a cursor, and the cursor is
 * opaque: it has to be passed back untouched or the caller silently re-reads page one.
 * Keeping the paging triple in a type instead of returning a raw array means the retry loop
 * in the admin report reads `->nextCursor` rather than guessing at key names, and an
 * endpoint that stops sending `has_more` degrades to "this was the last page" - the safe
 * reading, because inventing a cursor would loop forever.
 */
it('reads the generations and the paging triple', function () {
    $page = PixelforgeGenerationPage::fromPayload(PixelforgeFixture::payload('generation_list'));

    expect($page->data)->toHaveCount(2)
        ->and($page->data[0])->toBeInstanceOf(PixelforgeGeneration::class)
        ->and($page->data[0]->id)->toBe('gen_01JD1Y7K3M5W9P2Q8R4T6V0C1E')
        ->and($page->hasMore)->toBeTrue()
        ->and($page->nextCursor)->toBe('cur_01JC2Z8Q4N6V0M3H7X5T9R2B1K');
});

it('treats a missing has_more as the end of the list', function () {
    $payload = PixelforgeFixture::payload('generation_list');
    unset($payload['has_more'], $payload['next_cursor']);

    $page = PixelforgeGenerationPage::fromPayload($payload);

    expect($page->hasMore)->toBeFalse()
        ->and($page->nextCursor)->toBeNull()
        ->and($page->isLastPage())->toBeTrue();
});

it('reports an empty page without inventing generations', function () {
    $page = PixelforgeGenerationPage::fromPayload(['object' => 'list', 'data' => []]);

    expect($page->data)->toBe([])
        ->and($page->isEmpty())->toBeTrue()
        ->and($page->isLastPage())->toBeTrue();
});

it('refuses a payload whose data is not a list', function (mixed $payload) {
    expect(fn () => PixelforgeGenerationPage::fromPayload($payload))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'no data key' => [['object' => 'list']],
    'data is an object' => [['object' => 'list', 'data' => ['id' => 'gen_1']]],
    'a single generation' => [PixelforgeFixture::payload('generation_queued')],
]);
