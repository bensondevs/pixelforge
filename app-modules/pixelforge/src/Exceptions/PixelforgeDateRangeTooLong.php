<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;

/**
 * The requested window is wider than GET /v1/usage can answer.
 *
 * Pixelforge rejects it with a 422 like any other bad argument, and the module raises the same
 * failure before making the request: the caller asked for something the api cannot return, and
 * finding that out from a response would cost a round trip, a log row and a retry that cannot
 * succeed. Extending `PixelforgeValidationFailed` is what makes those two halves indistinguishable
 * to whoever has to report them - one catch block, one admin panel badge, one message that says
 * which argument was wrong.
 */
class PixelforgeDateRangeTooLong extends PixelforgeValidationFailed
{
    public static function window(int $days, int $limit): self
    {
        return new self(
            message: "A Pixelforge usage range has to cover between 1 and {$limit} UTC days; {$days} were asked for.",
            code: 422,
            errorCode: PixelforgeErrorCode::DateRangeTooLong,
            param: 'start_date',
        );
    }
}
