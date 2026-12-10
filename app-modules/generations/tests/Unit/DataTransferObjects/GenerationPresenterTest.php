<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Tests\Unit\DataTransferObjects;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Generations\DataTransferObjects\GenerationPresenter;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The row as the history page needs it, including the part the row cannot say.
 *
 * Pixelforge's image URL lives for a day, so a generation has two possible pictures: the copy this
 * app stored and the provider's own link, which may already be dead. Deciding between them is the
 * presenter's job, because the alternative is the same three-branch logic in every page that lists a
 * generation - and the branch that gets forgotten is the one that shows a broken image.
 */
function generation(array $attributes = []): Generation
{
    return new Generation(array_merge([
        'uuid' => (string) Str::uuid(),
        'user_id' => 1,
        'provider' => 'pixelforge',
        'model' => 'pixelforge-image-1',
        'status' => GenerationStatus::Succeeded,
        'prompt' => 'a red fox',
        'size' => GenerationSize::Landscape,
        'quality' => GenerationQuality::High,
        'estimated_provider_cost_nanodollars' => NanoMoney::fromUsdString('0.373875000'),
        'estimated_charged_cents' => 47,
        'max_charged_cents' => 47,
    ], $attributes));
}

it('prefers the copy this app stored over the provider link', function () {
    Storage::fake('public');

    $row = generation(['image_disk' => 'public', 'image_path' => 'generations/fox.png']);

    $presented = GenerationPresenter::for($row)->toArray();

    expect($presented['image']['url'])->toEndWith('/storage/generations/fox.png')
        ->and($presented['image']['stored'])->toBeTrue()
        ->and($presented['image']['expired'])->toBeFalse();
});

it('falls back to the provider url and says when that link has died', function () {
    $alive = GenerationPresenter::for(generation([
        'image_url' => 'https://pixelforge.test/img/alive.png',
        'image_url_expires_at' => now()->addHours(6),
    ]))->toArray();

    expect($alive['image']['url'])->toBe('https://pixelforge.test/img/alive.png')
        ->and($alive['image']['stored'])->toBeFalse()
        ->and($alive['image']['expired'])->toBeFalse();

    // The rare case that still has to render something: the store job has not run and the link is
    // already gone, so the page gets a null url plus the flag that tells it why.
    $dead = GenerationPresenter::for(generation([
        'image_url' => 'https://pixelforge.test/img/gone.png',
        'image_url_expires_at' => now()->subMinute(),
    ]))->toArray();

    expect($dead['image']['url'])->toBeNull()
        ->and($dead['image']['expired'])->toBeTrue();
});

it('shows an unsettled generation as an estimate with nothing actual yet', function () {
    $presented = GenerationPresenter::for(generation([
        'status' => GenerationStatus::Processing,
        'hold_cents' => 47,
    ]))->toArray();

    expect($presented['estimated'])->toBe([
        'costNanodollars' => 373_875_000,
        'costUsd' => '0.373875000',
        'chargedCents' => 47,
        'charged' => '$0.47',
        'maxChargedCents' => 47,
    ])->and($presented['actual']['chargedCents'])->toBeNull()
        ->and($presented['actual']['costNanodollars'])->toBeNull()
        ->and($presented['status'])->toBe('processing')
        ->and($presented['inProgress'])->toBeTrue();
});

it('puts the estimate and the settled charge side by side', function () {
    $presented = GenerationPresenter::for(generation([
        'provider_cost_nanodollars' => NanoMoney::fromUsdString('0.210000000'),
        'charged_cents' => 27,
        'hold_cents' => 47,
        'settled_at' => now(),
    ]))->toArray();

    expect($presented['actual'])->toBe([
        'costNanodollars' => 210_000_000,
        'costUsd' => '0.210000000',
        'chargedCents' => 27,
        'charged' => '$0.27',
    ])->and($presented['markupPercent'])->toBe((int) config('finance.markup_percent'));
});

it('carries the failure the provider reported, and nothing invented around it', function () {
    $presented = GenerationPresenter::for(generation([
        'status' => GenerationStatus::Failed,
        'provider_error_code' => 'content_policy_violation',
        'provider_error_message' => 'The prompt was refused.',
        'charged_cents' => null,
    ]))->toArray();

    expect($presented['error'])->toBe([
        'code' => 'content_policy_violation',
        'message' => 'The prompt was refused.',
    ])->and($presented['statusLabel'])->toBe('Failed')
        ->and($presented['inProgress'])->toBeFalse();
});

it('names the sizes and qualities the way the page labels them', function () {
    $presented = GenerationPresenter::for(generation())->toArray();

    expect($presented['size'])->toBe('1536x1024')
        ->and($presented['sizeLabel'])->toBe(GenerationSize::Landscape->label())
        ->and($presented['quality'])->toBe('high')
        ->and($presented['qualityLabel'])->toBe(GenerationQuality::High->label())
        // The detail page explains the setting the way the form does, and the sentence lives on the enum
        // rather than being repeated here: one copy, and a withdrawn level stops being described.
        ->and($presented['qualityDescription'])->toBe(GenerationQuality::High->description())
        ->and($presented['uuid'])->toBeString()
        ->and($presented['user'])->toBeNull();
});

it('carries what the user actually asked for, which is the only part of a row a person recognises', function () {
    // Status and money describe what happened to a generation; the prompt says which one this was. A
    // history page without it lists twenty anonymous rows and sends people into each one to remember
    // what they had typed, and the reference pictures belong beside it for the same reason - the
    // estimate's own breakdown charges tokens for them.
    $presented = GenerationPresenter::for(generation([
        'prompt' => 'a red fox on a roof',
        'reference_images' => ['https://example.test/fox.png'],
    ]))->toArray();

    expect($presented['prompt'])->toBe('a red fox on a roof')
        ->and($presented['referenceImages'])->toBe(['https://example.test/fox.png']);
});

it('dates the row so a list can say how long ago it happened', function () {
    $asked = now()->subHours(5);

    $row = generation(['completed_at' => $asked->addMinutes(41)]);

    // Written on the instance rather than through the helper because `created_at` is not in the model's
    // fillable list - a saved row gets it from the insert, and this is the same attribute Eloquent would
    // have set, arriving the same way.
    $row->created_at = $asked;

    $presented = GenerationPresenter::for($row)->toArray();

    // Both leave as ISO-8601, the spelling every other timestamp in this app uses, because a page formats
    // them in the reader's own zone and cannot do that with a zone-less string.
    expect($presented['createdAt'])->toBe($asked->format(DATE_ATOM))
        ->and($presented['completedAt'])->toBe($row->completed_at->format(DATE_ATOM));
});

it('says nothing about when a row that never finished was done', function () {
    $presented = GenerationPresenter::for(generation([
        'status' => GenerationStatus::Queued,
    ]))->toArray();

    // A null here is not "long ago", it is "has not happened", and a gallery that turned it into today's
    // date would put an unfinished generation at the top as though it had just landed.
    expect($presented['completedAt'])->toBeNull()
        ->and($presented['createdAt'])->toBeNull();
});
