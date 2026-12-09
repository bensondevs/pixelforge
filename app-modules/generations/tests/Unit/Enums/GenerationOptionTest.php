<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Unit\Enums;

use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

/**
 * The two pickers the generate form is built from.
 *
 * Neither enum writes these lists out: the enum extension's `options()` derives them from the cases,
 * keyed by backing value and labelled by `label()`. That is worth a test because the form submits the
 * key and the row stores the case, so a map whose keys stopped being the enum's own values would let
 * a browser submit a size the rules accept and the provider has never heard of.
 */
it('offers the three canvases keyed by the exact strings Pixelforge expects', function () {
    expect(GenerationSize::options())->toBe([
        '1024x1024' => 'Square',
        '1536x1024' => 'Landscape',
        '1024x1536' => 'Portrait',
    ]);
});

it('offers the three effort levels keyed by the exact strings Pixelforge expects', function () {
    expect(GenerationQuality::options())->toBe([
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ]);
});

it('offers every case once, and reads every offered value back as that case', function (string $enum) {
    $options = $enum::options();
    $keys = array_keys($options);

    $cases = array_map(static fn ($case) => $case->value, $enum::cases());

    expect($keys)->toBe($cases)
        ->and($options)->not->toContain('');

    foreach ($keys as $key) {
        expect($enum::from($key)->label())->toBe($options[$key]);
    }
})->with([
    GenerationSize::class,
    GenerationQuality::class,
]);
