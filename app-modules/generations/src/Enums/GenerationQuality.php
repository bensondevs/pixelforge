<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * How much effort the provider should put in, in the words the user picks.
 *
 * The values are the provider's own, and the pricing snapshot keys its output-token table on them,
 * so this enum is the join between the generate form and the price shown before anything runs.
 */
enum GenerationQuality: string
{
    use EnumExtension;

    case Low = 'low';

    case Medium = 'medium';

    case High = 'high';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Low',
            self::Medium => 'Medium',
            self::High => 'High',
        };
    }
}
