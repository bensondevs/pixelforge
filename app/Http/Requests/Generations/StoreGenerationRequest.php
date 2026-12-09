<?php

namespace App\Http\Requests\Generations;

use App\Concerns\GenerationValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

class StoreGenerationRequest extends FormRequest
{
    use GenerationValidationRules;

    /**
     * Everyone signed in and verified may ask for a picture; what stops an order they cannot pay for
     * is the hold inside `SubmitGeneration`, not a gate on the route.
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
