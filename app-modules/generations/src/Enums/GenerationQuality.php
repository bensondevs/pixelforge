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

    /**
     * What the level buys, in the sentence the user reads under the picker.
     *
     * The words live here rather than in the .vue because the history page has to say the same thing
     * about a row that has already run, and a caption owned by the form would be a second copy nothing
     * keeps in step with the first.
     */
    public function description(): string
    {
        return match ($this) {
            self::Low => 'Cheapest and quickest, for the least finished picture. Good for trying a composition.',
            self::Medium => 'The balance point: a finished picture at a price worth checking.',
            self::High => 'The most effort and the most tokens. Use it when this picture is the deliverable.',
        };
    }

    /**
     * Every description keyed by the value the form posts, so a page can look the note up as the
     * selection moves instead of re-deriving it from a case it does not hold.
     *
     * All cases, not just the ones the picker lists: a row saved before a level was withdrawn still
     * deserves its explanation on the detail page.
     *
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        $descriptions = [];

        foreach (self::cases() as $case) {
            $descriptions[$case->value] = $case->description();
        }

        return $descriptions;
    }
}
