<?php

namespace App\Http\Controllers\Generations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generations\EstimateGenerationRequest;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;

/**
 * What this request would cost, as JSON, without writing anything.
 *
 * This is the only page-adjacent route in the app that answers with a plain array rather than a
 * redirect or an Inertia page, and it has to be: the generate page re-prices on every pause in
 * typing, and an Inertia round trip would re-render the whole page to update four numbers.
 *
 * Nothing here is computed a second time. `PriceEstimator` is the same service `SubmitGeneration`
 * uses, fed by the same snapshot, which is what lets the page promise the number it shows - and why
 * this method contains no arithmetic of its own.
 */
class EstimateController extends Controller
{
    public function __construct(private readonly PriceEstimator $estimator) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(EstimateGenerationRequest $request): array
    {
        return $this->estimator->estimate(
            prompt: $request->prompt(),
            size: $request->size()->value,
            quality: $request->quality()->value,
            referenceImages: count($request->referenceImageUrls()),
        )->toArray();
    }
}
