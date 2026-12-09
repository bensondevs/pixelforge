<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;

/**
 * The requested window is wider than GET /v1/usage can answer.
 *
 * Pixelforge answers this with a 422, but the module raises it before making the request: the
 * caller asked for something the api cannot return, and finding that out from a response would
 * cost a round trip, a log row and a retry that cannot succeed. The status and code are still the
 * documented ones, so a locally raised failure and a provider raised one look identical to whoever
 * has to report it.
 */
class PixelforgeDateRangeTooLong extends PixelforgeException
{
    public static function window(int $days, int $limit): self
    {
        return new self(
            "A Pixelforge usage range has to cover between 1 and {$limit} UTC days; {$days} were asked for.",
            422,
            errorCode: PixelforgeErrorCode::DateRangeTooLong,
        );
    }
}
