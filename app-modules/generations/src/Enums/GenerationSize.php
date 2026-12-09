<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * The three canvases this app offers, named for their shape rather than their pixels.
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

    public function label(): string
    {
        return match ($this) {
            self::Square => 'Square',
            self::Landscape => 'Landscape',
            self::Portrait => 'Portrait',
        };
    }
}
