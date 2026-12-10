<?php

declare(strict_types=1);

namespace PromptEdit\Generations\DataTransferObjects;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Generations\Models\Generation;

/**
 * A generation row in the shape a page or an API response wants, with the guesswork taken out.
 *
 * Two things here cannot be read straight off the row, and both are the presenter's job rather than
 * the caller's. The first is which picture to show: the copy this app stored, or the provider's link,
 * which is gone a day later - deciding that in the view layer means every list of generations
 * re-implements it, and the branch people forget is the one that renders a broken image. The second
 * is the difference between "this generation cost nothing" and "nobody has worked out what it cost
 * yet", which is the difference between a settled row and one still held.
 *
 * Money leaves as both an integer and a string: the integer is what another program should sum, the
 * string is what a human should read. No caller is left dividing cents by 100.
 *
 * The prompt and the reference urls travel with the row because they are the only part of a generation
 * a person recognises: a history page that lists money and statuses describes what happened to twenty
 * requests without saying what any of them were. The row's own clock travels with it for the same
 * reason - a gallery that cannot say when a picture landed cannot put it beside the one from five minutes
 * ago, and neither timestamp is guessable from anything else in the row.
 */
final readonly class GenerationPresenter
{
    private function __construct(private Generation $generation) {}

    public static function for(Generation $generation): self
    {
        return new self($generation);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $status = $this->generation->status;

        return [
            'uuid' => $this->generation->uuid,
            'prompt' => $this->generation->prompt,
            'referenceImages' => $this->generation->referenceImageUrls(),
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'inProgress' => $status->isInProgress(),
            // Both leave as ISO-8601 with the offset, the spelling `CreditLedgerEntry` uses, so a page
            // formats them in the reader's zone instead of reading UTC to the second as local time. A
            // null `completedAt` is not "long ago": it is a row that has not finished.
            'createdAt' => $this->generation->created_at?->format(DATE_ATOM),
            'completedAt' => $this->generation->completed_at?->format(DATE_ATOM),
            'size' => $this->generation->size->value,
            'sizeLabel' => $this->generation->size->label(),
            'quality' => $this->generation->quality->value,
            'qualityLabel' => $this->generation->quality->label(),
            // The same sentence the generate form shows under its select, because a row read a week later
            // asks the same question as the setting being chosen: what did "high" actually buy.
            'qualityDescription' => $this->generation->quality->description(),
            'user' => $this->user(),
            'image' => $this->image(),
            'estimated' => $this->estimated(),
            'actual' => $this->actual(),
            'markupPercent' => (int) config('finance.markup_percent'),
            'error' => [
                'code' => $this->generation->provider_error_code,
                'message' => $this->generation->provider_error_message,
            ],
        ];
    }

    /**
     * @return array{id: int|string, name: string, email: string}|null
     */
    private function user(): ?array
    {
        // The loaded check comes first because it is the reason this does not query: a history page
        // lists one user's own generations, and reaching for the relation anyway turns 20 rows into 21.
        if (! $this->generation->relationLoaded('user') || ! $this->generation->user instanceof User) {
            return null;
        }

        return [
            'id' => $this->generation->user->getKey(),
            'name' => $this->generation->user->name,
            'email' => $this->generation->user->email,
        ];
    }

    /**
     * The one picture this row can actually deliver, in the shape the page renders without thinking.
     *
     * Every arm is a situation the row can be in, and the method it picks says what the page gets and
     * why. The order is the whole logic: our own copy wins whenever we have one, because the provider's
     * link is the part that rots; a row with neither has simply nothing to show.
     *
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function image(): array
    {
        return match (true) {
            $this->hasStoredCopy() => $this->imageFromStoredCopy(),
            $this->hasNoProviderLink() => $this->imageWithNothingToRender(),
            $this->providerLinkExpired() => $this->imageFromDeadProviderLink(),
            default => $this->imageFromLiveProviderLink(),
        };
    }

    /**
     * Whether the store job got the picture onto a disk we control.
     *
     * A path is the only evidence that counts: it is written when the copy lands, and it outlives every
     * url the provider ever handed back.
     */
    private function hasStoredCopy(): bool
    {
        return filled($this->generation->image_path);
    }

    /**
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function imageFromStoredCopy(): array
    {
        return [
            'url' => Storage::disk($this->generation->image_disk ?? config('filesystems.default'))
                ->url($this->generation->image_path),
            'stored' => true,
            'expired' => false,
        ];
    }

    /**
     * Whether there was ever a link to fall back on - the case for a row still queued, running or
     * refused before it made an image, where the absence of a picture is the truth rather than a bug.
     */
    private function hasNoProviderLink(): bool
    {
        return blank($this->generation->image_url);
    }

    /**
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function imageWithNothingToRender(): array
    {
        return [
            'url' => null,
            'stored' => false,
            'expired' => false,
        ];
    }

    /**
     * Whether the provider's link has passed its own expiry - the narrow failure where the store job
     * never ran and a day has gone by, so the url is still in the row but no longer resolves.
     */
    private function providerLinkExpired(): bool
    {
        return $this->generation->image_url_expires_at?->isPast() ?? false;
    }

    /**
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function imageFromDeadProviderLink(): array
    {
        return [
            'url' => null,
            'stored' => false,
            'expired' => true,
        ];
    }

    /**
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function imageFromLiveProviderLink(): array
    {
        return [
            'url' => $this->generation->image_url,
            'stored' => false,
            'expired' => false,
        ];
    }

    /**
     * @return array{costNanodollars: int|null, costUsd: string|null, chargedCents: int|null, charged: string|null, maxChargedCents: int|null}
     */
    private function estimated(): array
    {
        $cost = $this->generation->estimated_provider_cost_nanodollars;

        return [
            'costNanodollars' => $cost?->toInt(),
            'costUsd' => $cost?->toUsdString(9),
            'chargedCents' => $cents = $this->generation->estimated_charged_cents,
            'charged' => blank($cents) ? null : CreditFormatter::usd($cents),
            'maxChargedCents' => $this->generation->max_charged_cents,
        ];
    }

    /**
     * @return array{costNanodollars: int|null, costUsd: string|null, chargedCents: int|null, charged: string|null}
     */
    private function actual(): array
    {
        $cost = $this->generation->provider_cost_nanodollars;

        return [
            'costNanodollars' => $cost?->toInt(),
            'costUsd' => $cost?->toUsdString(9),
            'chargedCents' => $cents = $this->generation->charged_cents,
            'charged' => blank($cents) ? null : CreditFormatter::usd($cents),
        ];
    }
}
