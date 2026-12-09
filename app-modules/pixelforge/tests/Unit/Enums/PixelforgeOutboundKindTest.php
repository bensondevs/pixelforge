<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Tests\Unit\Enums;

use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;

/**
 * What each recorded outbound call was for.
 *
 * The request log is the debugging surface for the whole integration, so the kind has to
 * say both which endpoint was hit and whether the body is worth storing - an image download
 * response is megabytes of PNG that nobody should ever read into a database column.
 */
it('names every call the module makes', function () {
    expect(PixelforgeOutboundKind::values())->toBe([
        'generation_create',
        'generation_retrieve',
        'generation_list',
        'image_download',
        'pricing',
        'usage',
    ]);
});

it('only stores a stub for the image download', function () {
    expect(PixelforgeOutboundKind::ImageDownload->carriesBinaryBody())->toBeTrue();

    foreach ([
        PixelforgeOutboundKind::GenerationCreate,
        PixelforgeOutboundKind::GenerationRetrieve,
        PixelforgeOutboundKind::GenerationList,
        PixelforgeOutboundKind::Pricing,
        PixelforgeOutboundKind::Usage,
    ] as $kind) {
        expect($kind->carriesBinaryBody())->toBeFalse("{$kind->value} should be JSON");
    }
});

it('ties the generation calls to a provider generation', function () {
    expect(PixelforgeOutboundKind::GenerationCreate->relatesToGeneration())->toBeTrue()
        ->and(PixelforgeOutboundKind::ImageDownload->relatesToGeneration())->toBeTrue()
        ->and(PixelforgeOutboundKind::Pricing->relatesToGeneration())->toBeFalse()
        ->and(PixelforgeOutboundKind::Usage->relatesToGeneration())->toBeFalse();
});

it('labels itself for the admin request viewer', function () {
    expect(PixelforgeOutboundKind::GenerationCreate->label())->toBe('Create generation')
        ->and(PixelforgeOutboundKind::Pricing->label())->toBe('Pricing');
});
