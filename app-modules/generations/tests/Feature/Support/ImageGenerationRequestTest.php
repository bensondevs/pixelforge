<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Feature\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PromptEdit\Generations\Jobs\SubmitGenerationToProvider;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\ImageGenerationRequest;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * How long one submission is allowed to block, and what it has to fit inside.
 *
 * Pixelforge documents a two-minute ceiling on its own generations, and the SDK will happily sit on a
 * connection for that long. This app cannot: a queue worker has a timeout, and the database queue has a
 * `retry_after` that decides when an unfinished job is handed to somebody else. A wait that outruns
 * either of those does not merely look slow - it either dies mid-request with a generation still
 * running, or starts the same submission twice.
 *
 * So the row's patience is clipped to what one attempt can afford, and the arithmetic between the three
 * numbers is the part worth pinning down, because every one of them lives in a different file.
 */
it('clips the wait it asks the SDK for to what a single attempt can afford', function () {
    config(['generations.wait_timeout' => 120]);

    expect(ImageGenerationRequest::waitBudget(Generation::factory()->create()))
        ->toBe(ImageGenerationRequest::WAIT_CEILING_SECONDS)
        ->and(ImageGenerationRequest::WAIT_CEILING_SECONDS)->toBeLessThan(60);
});

it('honours a shorter patience the deployment asked for instead of padding it out', function () {
    config(['generations.wait_timeout' => 10]);

    expect(ImageGenerationRequest::waitBudget(Generation::factory()->create()))->toBe(10);
});

it('falls back to its own ceiling when the row has no opinion', function () {
    config(['generations.wait_timeout' => null]);

    expect(Generation::factory()->create()->waitTimeoutSeconds())->toBeNull()
        ->and(ImageGenerationRequest::waitBudget(Generation::factory()->create()))
        ->toBe(ImageGenerationRequest::WAIT_CEILING_SECONDS);
});

it('fits one attempt inside the clocks that run it', function () {
    $seconds = (new SubmitGenerationToProvider(Generation::factory()->create()))->timeout;

    // The three numbers have to stay in this order or the failure is invisible until production: the
    // wait must end before the job's own timeout, the job before the queue re-reserves it, and the
    // create lock must outlive the call it guards rather than expire with the submission still in it.
    expect($seconds)->toBeGreaterThan(ImageGenerationRequest::WAIT_CEILING_SECONDS)
        ->and($seconds)->toBeLessThan((int) config('queue.connections.database.retry_after'))
        ->and(SubmitGenerationToProvider::LOCK_LEASE_SECONDS)->toBeGreaterThanOrEqual($seconds);
});
