<?php

namespace App\Http\Requests\Generations;

use App\Concerns\GenerationValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

/**
 * The price-check twin of `StoreGenerationRequest`.
 *
 * It validates the same four fields with the same rules on purpose: the number on the generate page
 * has to be the number the submission will charge, and a request class that drifted from its sibling
 * would quote a price for an order that can never be placed.
 */
class EstimateGenerationRequest extends FormRequest
{
    use GenerationValidationRules;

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
     * @return list<string>
     */
    public function referenceImageUrls(): array
    {
        return array_values((array) ($this->validated('reference_images') ?? []));
    }
}
