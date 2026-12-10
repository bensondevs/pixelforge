<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PromptEdit\Finance\Contracts\ProvidesPricingSnapshot;
use PromptEdit\Finance\Support\Money\CreditFormatter;
use PromptEdit\Finance\Support\Pricing\ConfigPricingSnapshot;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;
use PromptEdit\Generations\Enums\GenerationSource;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;

/**
 * The generate screen's side of the contract: what the page is handed, and what the server does with
 * what the page sends back.
 *
 * Two properties matter more than the rest. The first is that nothing here talks to Pixelforge - the
 * web layer's job is to price the request, hold the money and hand the row to the queue, and a stray
 * HTTP call would mean a user waiting on a provider inside a request. The second is that the money
 * rule lives in exactly one place: the form's hold must equal `max_charged_cents`, which is finance's
 * worst case, so the amount quoted on the page and the amount actually parked cannot be different
 * numbers. Every refusal is checked for leaving no row behind, because a row that nobody released
 * holds credits forever.
 *
 * Estimates come from the config snapshot so the arithmetic under test is the real estimator's, not a
 * stub's, and so no test needs the network.
 */
const GENERATE_PROMPT = 'A lighthouse on a cliff at dawn, oil painting';

beforeEach(function () {
    app()->instance(ProvidesPricingSnapshot::class, new ConfigPricingSnapshot);

    Queue::fake();
    Http::preventStrayRequests();

    // The .vue files these pages render into are Part 2's work, and the blade root asks Vite to resolve
    // each one. The props are the contract being pinned here, so the asset lookup is stubbed out rather
    // than deferred to a commit that has no business touching the test suite.
    $this->withoutVite();
});

/**
 * The same worst case the estimator gives the controller, so the assertion below compares the form's
 * number with finance's rather than with a number this file remembers.
 *
 * @return array{chargedCents: int, maxChargedCents: int}
 */
function generateEstimate(
    string $prompt = GENERATE_PROMPT,
    GenerationSize $size = GenerationSize::Square,
    GenerationQuality $quality = GenerationQuality::Medium,
    int $references = 0,
): array {
    $estimate = app(PriceEstimator::class)->estimate($prompt, $size->value, $quality->value, $references);

    return [
        'chargedCents' => $estimate->chargedCents,
        'maxChargedCents' => $estimate->maxChargedCents,
    ];
}

it('redirects a guest to the login page', function () {
    $this->get(route('generations.create'))->assertRedirect(route('login'));
    $this->get(route('generations.index'))->assertRedirect(route('login'));
});

it('refuses an unverified user, who has not been given credits to spend', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertRedirect(route('verification.notice'));

    expect(Generation::count())->toBe(0);
});

it('hands the generate page the options, the quality notes, the image cap and the provider it renders', function () {
    $this->actingAs(creditUser())
        ->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('generate/Create')
            ->where('provider', 'pixelforge')
            ->where('maxReferenceImages', 4)
            ->has('sizeOptions', 3)
            ->where('sizeOptions.0.value', '1024x1024')
            ->where('sizeOptions.0.label', 'Square (1024×1024)')
            ->has('qualityOptions', 3)
            ->where('qualityOptions.1.value', 'medium')
            ->where('qualityOptions.1.label', 'Medium')
            ->has('qualityDescriptions', 3)
            ->where('qualityDescriptions.medium', GenerationQuality::Medium->description()),
        );
});

/**
 * An empty textarea is where a first visit stops, so the page is handed sentences to start from.
 *
 * The absence of the four documented keywords is the assertion that matters: the provider reads them as
 * instructions, so a starter prompt carrying one would make somebody's first picture fail on purpose.
 * The length ceiling is the textarea's own - a starter that did not fit would be truncated on insert.
 */
it('hands the generate page six starter prompts the user can make their own', function () {
    $response = $this->actingAs(creditUser())
        ->get(route('generations.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('promptSuggestions', 6));

    /** @var list<array{title: string, prompt: string}> $suggestions */
    $suggestions = $response->inertiaProps('promptSuggestions');

    foreach ($suggestions as $suggestion) {
        expect(trim($suggestion['title']))->not->toBe('')
            ->and(trim($suggestion['prompt']))->not->toBe('')
            ->and(mb_strlen($suggestion['prompt']))->toBeLessThanOrEqual(4_000)
            ->and($suggestion['prompt'])->not->toMatch('/\[(fail|slow|blocked|duplicate)\]/i');
    }
});

it('puts a csrf token in the document, which is the only way a bare fetch can be authenticated', function () {
    // The estimate card posts with `fetch`, not through Inertia, so nothing adds the header for it and
    // the token has to be readable in the page. A missing tag would not surface as a broken estimate:
    // every request would come back 419, which reads like a validation failure from the user's side.
    $response = $this->actingAs(creditUser())->get(route('generations.create'));

    preg_match('/name="csrf-token" content="([^"]*)"/', $response->getContent(), $matches);

    expect($matches[1] ?? '')->not->toBe('')->toHaveLength(40);
});

it('writes the row, holds the worst case and opens that generation', function () {
    $user = creditUser(1_000);
    $estimate = generateEstimate(references: 1);

    $response = $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['https://example.test/lighthouse.png'],
        ])
        ->assertSessionHasNoErrors();

    $generation = Generation::sole();

    // The row is what the user just paid for, so it is where they land: the history page would make them
    // find it again, and a page that lists it among everything else cannot show a picture arriving.
    $response->assertRedirect(route('generations.show', $generation->uuid));

    expect($generation->status)->toBe(GenerationStatus::Submitting)
        ->and($generation->source)->toBe(GenerationSource::Form)
        ->and($generation->prompt)->toBe(GENERATE_PROMPT)
        ->and($generation->user_id)->toBe($user->getKey())
        ->and($generation->max_charged_cents)->toBe($estimate['maxChargedCents'])
        ->and($generation->hold_cents)->toBe($generation->max_charged_cents)
        ->and($generation->reference_images)->toBe(['https://example.test/lighthouse.png']);

    // The hold is a withdrawal, so spendable money drops by exactly what the row says is at risk.
    expect($user->refresh()->getCreditBalance()->available())->toBe(1_000 - $estimate['maxChargedCents'])
        ->and($user->getCreditBalance()->reserved())->toBe($estimate['maxChargedCents']);
});

it('treats a prompt of nothing but spaces as no prompt at all', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->from(route('generations.create'))
        ->post(route('generations.store'), [
            'prompt' => '     ',
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertRedirect(route('generations.create'))
        ->assertSessionHasErrors('prompt');

    expect(Generation::count())->toBe(0)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(1_000);
});

it('refuses a prompt longer than the provider will take', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => str_repeat('a', 4_001),
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertSessionHasErrors('prompt');

    expect(Generation::count())->toBe(0);
});

it('refuses a size or a quality the provider does not offer', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '2048x2048',
            'quality' => 'medium',
        ])
        ->assertSessionHasErrors('size');

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'ultra',
        ])
        ->assertSessionHasErrors('quality');

    expect(Generation::count())->toBe(0);
});

it('refuses more reference images than the provider will fetch', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [
                'https://example.test/1.png',
                'https://example.test/2.png',
                'https://example.test/3.png',
                'https://example.test/4.png',
                'https://example.test/5.png',
            ],
        ])
        ->assertSessionHasErrors('reference_images');

    expect(Generation::count())->toBe(0);
});

it('refuses a reference image Pixelforge could not fetch, and one attached twice', function () {
    $user = creditUser();

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['ftp://example.test/lighthouse.png'],
        ])
        ->assertSessionHasErrors('reference_images.0');

    $this->actingAs($user)
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['https://example.test/a.png', 'https://example.test/a.png'],
        ])
        ->assertSessionHasErrors('reference_images.1');

    expect(Generation::count())->toBe(0);
});

it('tells the user their balance cannot cover the worst case instead of half-buying an image', function () {
    $user = creditUser(5);
    $estimate = generateEstimate();

    $this->actingAs($user)
        ->from(route('generations.create'))
        ->post(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertSessionHasErrors('credits');

    expect(Generation::count())->toBe(0)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(5)
        ->and(session('errors')->get('credits')[0])->toBe(
            'Your balance is ' . CreditFormatter::usd(5) . ', but this generation can cost up to '
            . CreditFormatter::usd($estimate['maxChargedCents']) . '. Top up your credits to continue.',
        );
});

it('refuses an unaffordable submission as a validation failure, before the money path opens', function () {
    $user = creditUser(5);
    $estimate = generateEstimate();

    // The same refusal as the test above, asked of a json client: a validation failure answers 422 with
    // the field it failed, and does not start a transaction it would have to roll back. Inertia's own
    // request still gets a redirect with the same message, which is why the test above stays as it is -
    // the two spellings of one refusal are the point.
    $this->actingAs($user)
        ->postJson(route('generations.store'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credits')
        // A json failure carries no session bag, so the wording is read from the body - and it is the
        // exception's own sentence, which is what keeps the two refusal paths telling one story.
        ->assertJsonPath('errors.credits.0', 'Your balance is ' . CreditFormatter::usd(5)
            . ', but this generation can cost up to '
            . CreditFormatter::usd($estimate['maxChargedCents'])
            . '. Top up your credits to continue.');

    expect(Generation::count())->toBe(0)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(5);

    Queue::assertNothingPushed();
});

it('still prices a request for a user with nothing in the wallet, because the quote is the warning', function () {
    // Affordability belongs to the submission alone. An estimate writes nothing and spends nothing, and
    // refusing it would leave a broke user with a form that cannot tell them what they cannot afford.
    $this->actingAs(creditUser(0))
        ->postJson(route('generations.estimate'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
        ])
        ->assertOk()
        ->assertJsonPath('maxChargedCents', generateEstimate()['maxChargedCents']);

    expect(Generation::count())->toBe(0);
});

it('prices a request without writing a row, holding money or asking the provider', function () {
    $user = creditUser(1_000);
    $estimate = generateEstimate(
        size: GenerationSize::Landscape,
        quality: GenerationQuality::High,
        references: 1,
    );

    $this->actingAs($user)
        ->postJson(route('generations.estimate'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.test/lighthouse.png'],
        ])
        ->assertOk()
        ->assertJsonPath('maxChargedCents', $estimate['maxChargedCents'])
        ->assertJsonPath('chargedCents', $estimate['chargedCents'])
        ->assertJsonPath('minChargedCents', fn ($value) => $value <= $estimate['chargedCents'])
        ->assertJsonStructure([
            'providerCostNanodollars',
            'minProviderCostNanodollars',
            'providerCostUsd',
            'chargedCents',
            'minChargedCents',
            'maxChargedCents',
            'charged',
            'minCharged',
            'breakdown' => ['input_text_tokens' => ['tokens', 'nanodollars', 'usd']],
        ]);

    expect(Generation::count())->toBe(0)
        ->and($user->refresh()->getCreditBalance()->available())->toBe(1_000);

    Http::assertNothingSent();
});

it('validates an estimate exactly like the submission it previews', function () {
    $this->actingAs(creditUser())
        ->postJson(route('generations.estimate'), [
            'prompt' => GENERATE_PROMPT,
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => ['ftp://example.test/a.png'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reference_images.0');

    $this->actingAs(creditUser())
        ->postJson(route('generations.estimate'), ['quality' => 'medium'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['prompt', 'size']);
});
