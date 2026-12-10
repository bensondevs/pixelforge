<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * The three canvases this app offers, each named for its shape with the pixels it means beside it.
 *
 * The values are the exact strings the provider expects, so the enum is both the UI's vocabulary and
 * the wire format - which matters because the estimate is computed from the same pixel count the
 * provider will bill against. A user-facing alias that drifted from these numbers would silently
 * price a landscape image as a square one.
 */
enum GenerationSize: string
{
    use EnumExtension;

    case Square = '1024x1024';

    case Landscape = '1536x1024';

    case Portrait = '1024x1536';

    /**
     * Composed from the backing value rather than written next to it, so the name and the number cannot
     * drift apart and a fourth canvas needs no edit here. The "x" the wire expects is replaced with a
     * multiplication sign for the eye; the string the form posts is untouched.
     */
    public function label(): string
    {
        return $this->name . ' (' . str_replace('x', '×', $this->value) . ')';
    }
}
