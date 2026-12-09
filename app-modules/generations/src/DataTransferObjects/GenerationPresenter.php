<?php

declare(strict_types=1);

namespace PromptEdit\Generations\DataTransferObjects;

use Illuminate\Support\Facades\Storage;
use PromptEdit\Finance\Support\CreditFormatter;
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
            'status' => $status->value,
            'statusLabel' => $status->label(),
            'inProgress' => $status->isInProgress(),
            'size' => $this->generation->size->value,
            'sizeLabel' => $this->generation->size->label(),
            'quality' => $this->generation->quality->value,
            'qualityLabel' => $this->generation->quality->label(),
            'user' => $this->user(),
            'image' => $this->image(),
            'estimated' => $this->estimated(),
            'actual' => $this->actual(),
            'markupPercent' => (int) config('finance.markup_percent', 25),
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
        // Only when the relation is already loaded: a history page lists a user's own generations,
        // and a presenter that triggered a query per row would turn 20 rows into 21.
        if (! $this->generation->relationLoaded('user') || $this->generation->user === null) {
            return null;
        }

        return [
            'id' => $this->generation->user->getKey(),
            'name' => $this->generation->user->name,
            'email' => $this->generation->user->email,
        ];
    }

    /**
     * @return array{url: string|null, stored: bool, expired: bool}
     */
    private function image(): array
    {
        if ($this->generation->image_path !== null) {
            return [
                'url' => Storage::disk($this->generation->image_disk ?? config('filesystems.default'))
                    ->url($this->generation->image_path),
                'stored' => true,
                'expired' => false,
            ];
        }

        if ($this->generation->image_url === null) {
            return ['url' => null, 'stored' => false, 'expired' => false];
        }

        // The expiry is what decides this, not the presence of a url: the provider's link outlives
        // nothing, and showing it after it dies is a broken image with no explanation attached.
        if ($this->generation->image_url_expires_at?->isPast() === true) {
            return ['url' => null, 'stored' => false, 'expired' => true];
        }

        return ['url' => $this->generation->image_url, 'stored' => false, 'expired' => false];
    }

    /**
     * @return array{costNanodollars: int|null, costUsd: string|null, chargedCents: int|null, charged: string|null, maxChargedCents: int|null}
     */
    private function estimated(): array
    {
        $cost = $this->generation->estimated_provider_cost_nanodollars;
        $cents = $this->generation->estimated_charged_cents;

        return [
            'costNanodollars' => $cost?->toInt(),
            'costUsd' => $cost?->toUsdString(9),
            'chargedCents' => $cents,
            'charged' => $cents === null ? null : CreditFormatter::usd($cents),
            'maxChargedCents' => $this->generation->max_charged_cents,
        ];
    }

    /**
     * @return array{costNanodollars: int|null, costUsd: string|null, chargedCents: int|null, charged: string|null}
     */
    private function actual(): array
    {
        $cost = $this->generation->provider_cost_nanodollars;
        $cents = $this->generation->charged_cents;

        return [
            'costNanodollars' => $cost?->toInt(),
            'costUsd' => $cost?->toUsdString(9),
            'chargedCents' => $cents,
            'charged' => $cents === null ? null : CreditFormatter::usd($cents),
        ];
    }
}
