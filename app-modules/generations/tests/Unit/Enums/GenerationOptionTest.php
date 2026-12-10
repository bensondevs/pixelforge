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
 *
 * The size label carries the pixels beside the name it is keyed by, which is the one place the two
 * spellings are allowed to meet: a picker that says only "Landscape" cannot be checked against the
 * canvas the estimate was priced from, and a caption written in the .vue would be a second copy of the
 * provider's dimension strings that nothing keeps in step.
 */
it('offers the three canvases keyed by the exact strings Pixelforge expects', function () {
    expect(GenerationSize::options())->toBe([
        '1024x1024' => 'Square (1024×1024)',
        '1536x1024' => 'Landscape (1536×1024)',
        '1024x1536' => 'Portrait (1024×1536)',
    ]);
});

it('offers the three effort levels keyed by the exact strings Pixelforge expects', function () {
    expect(GenerationQuality::options())->toBe([
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ]);
});

/**
 * The sentence under the quality picker is the only place this app says what the three levels buy, so
 * every case has to have one - and it has to be reachable by the value the form posts, which is how the
 * detail page finds the note for a row it is not allowed to reinterpret.
 */
it('explains every effort level, keyed by the value the form posts', function () {
    $descriptions = GenerationQuality::descriptions();

    expect(array_keys($descriptions))->toBe(['low', 'medium', 'high'])
        ->and($descriptions)->not->toContain('');

    foreach ($descriptions as $value => $description) {
        expect($description)->toBe(GenerationQuality::from($value)->description());
    }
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
