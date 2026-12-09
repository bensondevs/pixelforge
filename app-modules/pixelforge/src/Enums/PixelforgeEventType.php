<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;
use InvalidArgumentException;

/**
 * The four events Pixelforge posts to a webhook endpoint, in its dotted wire form.
 *
 * `ping` is the odd one out: the dashboard sends it on demand, it carries a message
 * instead of a generation, and the docs expect a plain 2xx back. Telling it apart from
 * the three lifecycle events therefore has to be a property of the type rather than a
 * null check scattered through the ingest path, because a ping that is treated as a
 * generation event looks exactly like a missing generation.
 */
enum PixelforgeEventType: string
{
    use EnumExtension;

    case Processing = 'generation.processing';

    case Succeeded = 'generation.succeeded';

    case Failed = 'generation.failed';

    case Ping = 'ping';

    /**
     * Does this event describe a generation, as opposed to being a connectivity test?
     */
    public function describesGeneration(): bool
    {
        return ! $this->is(self::Ping);
    }

    /**
     * Terminal events settle a generation; processing only proves it is moving.
     */
    public function isTerminal(): bool
    {
        return $this->isIn([self::Succeeded, self::Failed]);
    }

    public static function tryFromProvider(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }

    /**
     * Reads a `Pixelforge-Event-Type` header value back into the enum.
     *
     * An unlisted event type is a provider change we have not accounted for, and the
     * ingest path must notice that rather than filing the event under a safe default.
     */
    public static function fromProvider(string $value): self
    {
        return self::tryFromProvider($value)
            ?? throw new InvalidArgumentException("Unknown Pixelforge event type [{$value}].");
    }

    public function label(): string
    {
        return match ($this) {
            self::Processing => 'Generation processing',
            self::Succeeded => 'Generation succeeded',
            self::Failed => 'Generation failed',
            self::Ping => 'Ping',
        };
    }
}
