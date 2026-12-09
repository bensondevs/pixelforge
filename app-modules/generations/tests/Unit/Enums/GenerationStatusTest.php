<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Unit\Enums;

use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Pixelforge\Enums\GenerationStatus as PixelforgeGenerationStatus;

/**
 * The lifecycle this app owns, and the one rule that keeps its money honest.
 *
 * Pixelforge documents that webhook deliveries arrive out of order and at least once, so "has this
 * generation already finished?" is a question three different writers ask - the submit response, the
 * webhook and the poller. Encoding the answer in the enum's ordering is what makes all three agree
 * without coordinating: a state may move forward, may move to either terminal state, and may never
 * move once it is terminal.
 */
it('orders the states the way the lifecycle runs', function () {
    expect(GenerationStatus::Submitting->rank())->toBeLessThan(GenerationStatus::Queued->rank())
        ->and(GenerationStatus::Queued->rank())->toBeLessThan(GenerationStatus::Processing->rank())
        ->and(GenerationStatus::Processing->rank())->toBeLessThan(GenerationStatus::Succeeded->rank())
        ->and(GenerationStatus::Succeeded->rank())->toBe(GenerationStatus::Failed->rank());
});

it('knows which states still move', function () {
    expect(GenerationStatus::Submitting->isInProgress())->toBeTrue()
        ->and(GenerationStatus::Queued->isInProgress())->toBeTrue()
        ->and(GenerationStatus::Processing->isInProgress())->toBeTrue()
        ->and(GenerationStatus::Succeeded->isTerminal())->toBeTrue()
        ->and(GenerationStatus::Failed->isTerminal())->toBeTrue()
        ->and(GenerationStatus::Failed->isInProgress())->toBeFalse();
});

it('lists the moving states as cases, not as strings', function () {
    // The scopes hand these straight to whereIn(), so a list of backing values would be the shape
    // that silently keeps matching rows only while nobody refactors the column.
    expect(GenerationStatus::terminalCases())
        ->toEqual([GenerationStatus::Succeeded, GenerationStatus::Failed])
        ->and(GenerationStatus::inProgressCases())
        ->toEqual([GenerationStatus::Submitting, GenerationStatus::Queued, GenerationStatus::Processing]);
});

it('names every state in exactly one of the two lists', function () {
    foreach (GenerationStatus::cases() as $status) {
        expect(in_array($status, GenerationStatus::inProgressCases(), true))
            ->toBe($status->isInProgress())
            ->and(in_array($status, GenerationStatus::terminalCases(), true))
            ->toBe($status->isTerminal());
    }
});

it('only bills a generation that actually produced an image', function () {
    foreach (GenerationStatus::cases() as $status) {
        expect($status->isBillable())->toBe($status === GenerationStatus::Succeeded);
    }
});

it('refuses to move a finished generation anywhere, even to the same finish', function () {
    // A duplicate `succeeded` delivery is the common case, and the guard has to answer it: the row is
    // already settled, so a writer that returned true here would run the settle path a second time.
    expect(GenerationStatus::Succeeded->canTransitionTo(GenerationStatus::Succeeded))->toBeFalse()
        ->and(GenerationStatus::Succeeded->canTransitionTo(GenerationStatus::Failed))->toBeFalse()
        ->and(GenerationStatus::Failed->canTransitionTo(GenerationStatus::Succeeded))->toBeFalse()
        ->and(GenerationStatus::Failed->canTransitionTo(GenerationStatus::Processing))->toBeFalse();
});

it('refuses a downgrade but allows a skip forward', function () {
    expect(GenerationStatus::Processing->canTransitionTo(GenerationStatus::Queued))->toBeFalse()
        ->and(GenerationStatus::Queued->canTransitionTo(GenerationStatus::Processing))->toBeTrue()
        // Submitting straight to processing is legitimate: a webhook can land before our own job
        // records the create response, and losing that event would leave the row held forever.
        ->and(GenerationStatus::Submitting->canTransitionTo(GenerationStatus::Processing))->toBeTrue()
        ->and(GenerationStatus::Queued->canTransitionTo(GenerationStatus::Failed))->toBeTrue()
        ->and(GenerationStatus::Processing->canTransitionTo(GenerationStatus::Processing))->toBeTrue();
});

it('maps every status the provider can name', function () {
    expect(GenerationStatus::fromProvider(PixelforgeGenerationStatus::Queued))->toBe(GenerationStatus::Queued)
        ->and(GenerationStatus::fromProvider(PixelforgeGenerationStatus::Processing))->toBe(GenerationStatus::Processing)
        ->and(GenerationStatus::fromProvider(PixelforgeGenerationStatus::Succeeded))->toBe(GenerationStatus::Succeeded)
        ->and(GenerationStatus::fromProvider(PixelforgeGenerationStatus::Failed))->toBe(GenerationStatus::Failed);
});

it('has no state of its own for a status the provider never sends', function () {
    // `submitting` exists only here: it is the row's state between the hold and the provider
    // answering, and no Pixelforge object can ever name it.
    expect(GenerationStatus::tryFrom('cancelling'))->toBeNull()
        ->and(GenerationStatus::tryFrom('submitting'))->toBe(GenerationStatus::Submitting);
});

it('labels itself for the history table without a caller repeating the list', function () {
    expect(GenerationStatus::Submitting->label())->toBe('Submitting')
        ->and(GenerationStatus::Succeeded->label())->toBe('Succeeded')
        ->and(GenerationStatus::options())->toBe([
            'submitting' => 'Submitting',
            'queued' => 'Queued',
            'processing' => 'Processing',
            'succeeded' => 'Succeeded',
            'failed' => 'Failed',
        ]);
});
