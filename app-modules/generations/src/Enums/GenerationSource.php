<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * What asked for this generation, which is the only way to tell a resubmit from a first attempt.
 *
 * The distinction is not cosmetic. A retry reuses the prompt and the stored estimate rather than
 * re-pricing at today's rates, and an admin replay must never be mistaken for a user who paid twice -
 * so the money path and the history page both need this recorded at write time, not inferred later
 * from timestamps.
 */
enum GenerationSource: string
{
    use EnumExtension;

    case Form = 'form';

    case Retry = 'retry';

    case AdminReplay = 'admin_replay';

    public function label(): string
    {
        return match ($this) {
            self::Form => 'Form',
            self::Retry => 'Retry',
            self::AdminReplay => 'Admin replay',
        };
    }
}
