<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;
use InvalidArgumentException;

/**
 * The lifecycle of one image generation, using the provider's own wire values.
 *
 * Pixelforge documents `queued -> processing -> succeeded|failed` and warns that
 * webhook deliveries arrive out of order and at least once, so "is this state ever
 * going to change again?" is the question every consumer really asks - the gateway's
 * wait loop, the ingest handler and the billing path all branch on it. Keeping that
 * on the enum instead of at each call site is what stops a fourth state appearing
 * later and being treated as terminal by half the module.
 */
enum PixelforgeGenerationStatus: string
{
    use EnumExtension;

    case Queued = 'queued';

    case Processing = 'processing';

    case Succeeded = 'succeeded';

    case Failed = 'failed';

    /**
     * Nothing downstream will ever change this generation again.
     */
    public function isTerminal(): bool
    {
        return $this->isIn([self::Succeeded, self::Failed]);
    }

    /**
     * Still moving, so a wait loop keeps polling and a webhook may still arrive.
     */
    public function isInProgress(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * Did the user owe money for this? A failed generation is documented as not
     * charged, and anything that has not finished is only a hold, never a capture.
     */
    public function isBillable(): bool
    {
        return $this->is(self::Succeeded);
    }

    public static function tryFromProvider(string $value): ?self
    {
        return self::tryFrom($value);
    }

    /**
     * Reads the `status` field back into the enum, refusing a value the API
     * reference does not document rather than guessing a state for it.
     */
    public static function fromProvider(string $value): self
    {
        return self::tryFromProvider($value)
            ?? throw new InvalidArgumentException("Unknown Pixelforge generation status [{$value}].");
    }

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
        };
    }
}
