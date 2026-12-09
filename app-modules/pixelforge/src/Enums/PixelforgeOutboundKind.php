<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Enums;

use BensonDevs\SuperchargedEnums\EnumExtension;

/**
 * Which Pixelforge call a recorded outbound request was.
 *
 * The request log is the debugging surface for the entire integration, so the kind has
 * to carry the two facts the recorder needs without a switch statement in three places:
 * whether the response body is worth storing (an image download is kilobytes of PNG that
 * no database column should ever receive) and whether the row can be linked to a
 * generation for the admin's "show me everything about this image" view.
 */
enum PixelforgeOutboundKind: string
{
    use EnumExtension;

    case GenerationCreate = 'generation_create';

    case GenerationRetrieve = 'generation_retrieve';

    case GenerationList = 'generation_list';

    case ImageDownload = 'image_download';

    case Pricing = 'pricing';

    case Usage = 'usage';

    /**
     * Store a stub instead of the bytes for this kind of response.
     */
    public function carriesBinaryBody(): bool
    {
        return $this->is(self::ImageDownload);
    }

    /**
     * Can this row be tied to a provider generation id?
     */
    public function relatesToGeneration(): bool
    {
        return $this->isIn([
            self::GenerationCreate,
            self::GenerationRetrieve,
            self::GenerationList,
            self::ImageDownload,
        ]);
    }

    public function label(): string
    {
        return match ($this) {
            self::GenerationCreate => 'Create generation',
            self::GenerationRetrieve => 'Retrieve generation',
            self::GenerationList => 'List generations',
            self::ImageDownload => 'Image download',
            self::Pricing => 'Pricing',
            self::Usage => 'Usage',
        };
    }
}
