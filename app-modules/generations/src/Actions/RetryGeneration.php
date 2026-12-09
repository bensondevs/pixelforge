<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Actions;

use App\Models\User;
use DomainException;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Models\Generation;

/**
 * Asks Pixelforge for the same picture again, as a second generation.
 *
 * A retry never touches the row it started from. That row is terminal: its money is already captured
 * or already given back, its `event_sequence` is the last one the provider ever reported for it, and
 * rewriting it would destroy the only record of what the first attempt cost. The honest history is two
 * rows, and the second one is what `SubmitGeneration` knows how to build - held, queued, priced.
 *
 * The new row is priced at today's snapshot rather than from the old row's stored estimate. Rates
 * change, and the hold has to cover the worst case the provider can now bill for this prompt; a retry
 * that reused an estimate from last month would hold an amount that no longer covers the picture, and
 * the settle path would then take more than the user was quoted.
 *
 * The refusal below is a domain rule rather than a validation failure. A row still running has not
 * given its money back or taken it yet, so a second submission would be a second hold for one picture
 * - and the page's retry button is only ever rendered on a finished row, which makes getting here a
 * stale page rather than a bad request.
 */
final class RetryGeneration
{
    public function __construct(private readonly SubmitGeneration $submitGeneration) {}

    /**
     * @throws DomainException the generation has not finished, or has nobody to bill
     * @throws \PromptEdit\Finance\Exceptions\InsufficientCredits the owner cannot cover the worst case again
     */
    public function __invoke(Generation $generation): Generation
    {
        if (! $generation->isTerminal()) {
            throw new DomainException(
                'This generation is still ' . $generation->status->value . ', so there is nothing to retry yet.',
            );
        }

        $owner = $generation->user;

        if (! $owner instanceof User) {
            throw new DomainException('This generation belongs to nobody, so nobody can be asked to pay again.');
        }

        return ($this->submitGeneration)(
            user: $owner,
            prompt: $generation->prompt,
            size: $generation->size,
            quality: $generation->quality,
            referenceImageUrls: $generation->referenceImageUrls(),
            source: GenerationSource::Retry,
        );
    }
}
