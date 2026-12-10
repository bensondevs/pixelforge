<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * The history screen, and the two rules a list of money-spending rows has to keep.
 *
 * The first is scope: everything on the page belongs to the signed-in user, and a uuid from someone
 * else's history is a 403 rather than a picture. The second is that the total and the rows are the
 * same query - a page that lists five generations and reports what fifty cost looks like a billing
 * error and is indistinguishable from one at a glance - so `chargedCents` is asserted against the
 * rows on screen, filter included.
 *
 * Both money columns travel with every row because an unsettled generation genuinely has two stories
 * to tell: what was held and what was charged.
 */
beforeEach(function () {
    app()->instance(ProvidesPricingSnapshot::class, new ConfigPricingSnapshot);

    Queue::fake();
    Http::preventStrayRequests();

    // As on the generate page: the history's .vue files land with Part 2, and only their props are
    // under test here, so the Vite resolution the blade root performs is stubbed rather than waited for.
    $this->withoutVite();
});

it('redirects a guest away from the history', function () {
    $this->get(route('generations.index'))->assertRedirect(route('login'));

    $this->get(route('generations.show', Generation::factory()->create()))->assertRedirect(route('login'));
});

it('lists the user’s own generations newest first, each with both money columns', function () {
    $user = creditUser();
    $succeeded = Generation::factory()->for($user, 'user')->succeeded()->create();
    Generation::factory()->for($user, 'user')->failed()->create();

    // Created last, so it is the newest row and the one the page has to lead with - the ordering is
    // created_at with id as the tiebreak, and these three land inside one second.
    $queued = Generation::factory()->for($user, 'user')->queued()->create();

    Generation::factory()->succeeded()->create();

    $this->actingAs($user)
        ->get(route('generations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('generations/Index')
            ->has('generations.data', 3)
            ->where('generations.data.0.uuid', $queued->uuid)
            ->where('generations.data.0.prompt', $queued->prompt)
            ->where('generations.meta.total', 3)
            ->where('generations.meta.currentPage', 1)
            ->where('generations.links.prev', null)
            ->where('generations.links.next', null)
            ->where('generations.data.0.inProgress', true)
            ->where('generations.data.0.estimated.chargedCents', $queued->estimated_charged_cents)
            ->where('generations.data.0.actual.chargedCents', null)
            ->where('chargedCents', $succeeded->charged_cents)
            ->has('statusOptions', 5)
            ->where('status', null),
        );
});

it('moves to the second page of a history longer than one screen', function () {
    $user = creditUser();

    foreach (range(1, 21) as $ignored) {
        Generation::factory()->for($user, 'user')->queued()->create();
    }

    $this->actingAs($user)
        ->get(route('generations.index', ['page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 1)
            ->where('generations.meta.currentPage', 2)
            ->where('generations.meta.lastPage', 2)
            ->where('generations.meta.from', 21)
            ->where('generations.meta.total', 21)
            ->where('generations.links.prev', fn ($url) => is_string($url) && str_contains($url, 'page=1'))
            ->where('generations.links.next', null)
            // The total is the whole set, not the twenty rows on the first screen - which is the one
            // way this number can be checked against the twenty above it.
            ->where('chargedCents', 0),
        );
});

it('filters the history by status and totals only what the filter shows', function () {
    $user = creditUser();
    $failed = Generation::factory()->for($user, 'user')->failed()->create();
    $succeeded = Generation::factory()->for($user, 'user')->succeeded()->create();

    $this->actingAs($user)
        ->get(route('generations.index', ['status' => 'failed']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('status', 'failed')
            ->has('generations.data', 1)
            ->where('generations.data.0.uuid', $failed->uuid)
            // A refused generation was never captured, so the filtered total is nothing at all - the
            // succeeded row outside this filter must not leak its 7 cents into it.
            ->where('chargedCents', 0),
        );

    $this->actingAs($user)
        ->get(route('generations.index', ['status' => 'succeeded']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('generations.data', 1)
            ->where('generations.data.0.uuid', $succeeded->uuid)
            ->where('chargedCents', $succeeded->charged_cents),
        );
});

it('refuses a status that is not one of the states a generation can be in', function () {
    $user = creditUser();
    Generation::factory()->for($user, 'user')->succeeded()->create();

    $this->actingAs($user)
        ->get(route('generations.index', ['status' => 'finished']))
        ->assertRedirect()
        ->assertSessionHasErrors('status');
});

it('shows one generation with the parameters and the money the detail page renders', function () {
    $user = creditUser();
    $generation = Generation::factory()->for($user, 'user')->succeeded()->create([
        'reference_images' => ['https://example.test/fox.png'],
    ]);

    $this->actingAs($user)
        ->get(route('generations.show', $generation))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('generations/Show')
            ->where('generation.uuid', $generation->uuid)
            ->where('generation.prompt', $generation->prompt)
            ->where('generation.referenceImages', ['https://example.test/fox.png'])
            ->where('generation.status', 'succeeded')
            ->where('generation.statusLabel', 'Succeeded')
            ->where('generation.size', '1024x1024')
            ->where('generation.sizeLabel', 'Square (1024×1024)')
            ->where('generation.quality', 'medium')
            ->where('generation.qualityDescription', GenerationQuality::Medium->description())
            ->where('generation.image.stored', false)
            ->where('generation.actual.costUsd', '0.055370000')
            ->where('generation.actual.charged', '$0.07')
            ->where('generation.markupPercent', 25)
            ->where('generation.user', null),
        );
});

it('404s a uuid that is not a generation and 403s one that belongs to someone else', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->get(route('generations.show', '00000000-0000-4000-8000-000000000000'))
        ->assertNotFound();

    $other = Generation::factory()->succeeded()->create();

    $this->actingAs($user)
        ->get(route('generations.show', $other))
        ->assertForbidden();
});

it('retries a finished generation as a new row that the user pays for again', function () {
    $user = creditUser(1_000);
    $first = Generation::factory()->for($user, 'user')->failed()->create([
        'reference_images' => ['https://example.test/fox.png'],
    ]);

    $worstCase = app(PriceEstimator::class)->estimate(
        $first->prompt,
        $first->size->value,
        $first->quality->value,
        1,
    )->maxChargedCents;

    $this->actingAs($user)
        ->post(route('generations.retry', $first))
        ->assertRedirect(route('generations.index'))
        ->assertSessionHasNoErrors();

    $retry = Generation::query()->whereKeyNot($first->getKey())->sole();

    expect($retry->source)->toBe(GenerationSource::Retry)
        ->and($retry->status)->toBe(GenerationStatus::Submitting)
        ->and($retry->prompt)->toBe($first->prompt)
        ->and($retry->size)->toBe(GenerationSize::Square)
        ->and($retry->quality)->toBe(GenerationQuality::Medium)
        ->and($retry->reference_images)->toBe(['https://example.test/fox.png'])
        ->and($retry->getKey())->not->toBe($first->getKey())
        ->and($retry->uuid)->not->toBe($first->uuid);

    expect($user->refresh()->getCreditBalance()->available())->toBe(1_000 - $worstCase);

    // The original row keeps its own story: a retry is a second generation, not an edit of the first.
    expect($first->refresh()->source)->toBe(GenerationSource::Form);
});

it('refuses to retry a generation that has not finished', function () {
    $user = creditUser(1_000);
    $running = Generation::factory()->for($user, 'user')->queued()->create();

    $this->actingAs($user)
        ->post(route('generations.retry', $running))
        ->assertSessionHasErrors('generation');

    expect(Generation::count())->toBe(1)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(1_000);
});

it('forbids retrying a generation that is not yours', function () {
    $user = creditUser(1_000);
    $foreign = Generation::factory()->failed()->create();

    $this->actingAs($user)
        ->post(route('generations.retry', $foreign))
        ->assertForbidden();

    expect(Generation::count())->toBe(1)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(1_000);
});

it('tells a broke owner to top up rather than failing the retry button', function () {
    $user = creditUser(5);
    $first = Generation::factory()->for($user, 'user')->succeeded()->create();

    // `RetryGeneration` documents that it can throw `InsufficientCredits`, and a retry is a plain
    // `Request` rather than a FormRequest, so nothing prices the click beforehand: the refusal has to be
    // caught here, or an empty wallet turns a button into a 500 - on the one page whose whole job is
    // showing somebody what they already spent.
    $this->actingAs($user)
        ->post(route('generations.retry', $first))
        ->assertRedirect()
        ->assertSessionHasErrors('credits');

    expect(Generation::count())->toBe(1)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(5);

    Queue::assertNothingPushed();
});

it('keeps an unverified user out of the history', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->get(route('generations.index'))
        ->assertRedirect(route('verification.notice'));
});
