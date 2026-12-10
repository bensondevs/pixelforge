<?php

namespace App\Http\Controllers\Generations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generations\StoreGenerationRequest;
use App\Support\PromptSuggestions;
use App\Support\SelectOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Generations\Actions\SubmitGeneration;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

class GenerateController extends Controller
{
    public function __construct(private readonly SubmitGeneration $submitGeneration) {}

    /**
     * Show the form that buys a picture.
     *
     * The picker options come from the enums rather than from this file, so a fourth size is one case
     * added to `GenerationSize` and not an edit here, and the cap is read from the same config value
     * `SubmitGeneration` enforces - the form must not offer a fifth image that the action would refuse
     * after the money had moved. The quality notes travel next to the qualities for the same reason:
     * one list of levels, one sentence per level, both from the same source.
     */
    public function __invoke(Request $request): Response
    {
        return Inertia::render('generate/Create', [
            'sizeOptions' => SelectOptions::fromMap(GenerationSize::options()),
            'qualityOptions' => SelectOptions::fromMap(GenerationQuality::options()),
            'qualityDescriptions' => GenerationQuality::descriptions(),
            'promptSuggestions' => PromptSuggestions::all(),
            'maxReferenceImages' => (int) config('generations.max_reference_images'),
            'provider' => (string) config('generations.provider'),
        ]);
    }

    /**
     * Commit the user's credits to a generation and open the page where the picture will appear.
     */
    public function store(StoreGenerationRequest $request): RedirectResponse
    {
        try {
            $generation = ($this->submitGeneration)(
                user: $request->user(),
                prompt: $request->prompt(),
                size: $request->size(),
                quality: $request->quality(),
                referenceImageUrls: $request->referenceImageUrls(),
            );
        } catch (InsufficientCredits $failure) {
            // Its own field, because the fix is a top-up rather than a different prompt, and the
            // message already carries both numbers.
            return back()->withInput()->withErrors(['credits' => $failure->toValidationMessage()]);
        } catch (InvalidArgumentException $failure) {
            // Anything else the action refuses was not expressible as a rule - a prompt that is blank
            // once trimmed, an image list the cap rejected - and belongs on the generation as a whole.
            return back()->withInput()->withErrors(['generation' => $failure->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Generation started.'),
        ]);

        // The detail page arms the poller on a `submitting` row, so the picture arrives on the screen the
        // user is already looking at rather than in a history list they have to find their way into.
        return to_route('generations.show', $generation->uuid);
    }
}
