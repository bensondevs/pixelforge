<?php

namespace App\Http\Requests\Generations;

use App\Concerns\GenerationValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Finance\Support\Pricing\PriceEstimator;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

class StoreGenerationRequest extends FormRequest
{
    use GenerationValidationRules;

    /**
     * Everyone signed in and verified may ask for a picture; what stops an order they cannot pay for is
     * this request's own affordability check and then the hold inside `SubmitGeneration`, not a gate on
     * the route.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->generationRules();
    }

    /**
     * The one money question a field rule cannot ask: what this request would cost.
     *
     * It belongs after the rules rather than among them because it needs a size, a quality and a prompt
     * that have already been proved to be real values - pricing a `size` that failed `Rule::enum()` would
     * be pricing nothing. The arithmetic is the same call `SubmitGeneration` makes, including the trimmed
     * prompt, the counted images and the choice of the *worst* case over the expected one, since the worst
     * case is the amount the hold parks. The form therefore cannot refuse a generation the action would
     * have accepted, nor accept one whose transaction it would have rolled back.
     *
     * Refusing here means nothing was written and no balance was touched. The controller still catches
     * the same exception, because two submissions can clear this check against the same balance and only
     * one of them can be the one that gets to spend it.
     *
     * The estimate route deliberately does not carry this rule: a quote spends nothing, and a broke user
     * is exactly the reader who needs to see the number they cannot cover.
     *
     * `PriceEstimator` is a parameter of this method rather than of the closure it returns, because the
     * framework resolves and invokes `after()` once, at registration, and calls the closure it gets back
     * with nothing but the validator.
     */
    public function after(PriceEstimator $estimator): callable
    {
        return function (Validator $validator) use ($estimator): void {
            $user = $this->user();

            // Nothing priceable, or nobody to price it for: the field errors already say why, and
            // `validated()` refuses to hand back data for a request that failed.
            if ($validator->errors()->isNotEmpty() || ! $user instanceof User) {
                return;
            }

            $required = $estimator->estimate(
                prompt: $this->prompt(),
                size: $this->size()->value,
                quality: $this->quality()->value,
                referenceImages: count($this->referenceImageUrls()),
            )->maxChargedCents;

            $available = $user->getCreditBalance()->available();

            if ($available < $required) {
                // Its own field, shared with the controller's catch: the fix is a top-up rather than a
                // different prompt. The wording comes from the exception rather than being written twice.
                $validator->errors()->add(
                    'credits',
                    (new InsufficientCredits(requiredCents: $required, availableCents: $available))
                        ->toValidationMessage(),
                );
            }
        };
    }

    public function prompt(): string
    {
        return (string) $this->validated('prompt');
    }

    public function size(): GenerationSize
    {
        return GenerationSize::from((string) $this->validated('size'));
    }

    public function quality(): GenerationQuality
    {
        return GenerationQuality::from((string) $this->validated('quality'));
    }

    /**
     * The attached pictures in the order the user put them in, which is the order Pixelforge bills
     * them in.
     *
     * @return list<string>
     */
    public function referenceImageUrls(): array
    {
        return array_values((array) ($this->validated('reference_images') ?? []));
    }
}
