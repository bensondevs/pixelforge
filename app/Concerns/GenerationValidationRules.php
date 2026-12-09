<?php

namespace App\Concerns;

use Illuminate\Validation\Rule;
use PromptEdit\Generations\Enums\GenerationQuality;
use PromptEdit\Generations\Enums\GenerationSize;

/**
 * The rules a generation request has to satisfy, in one place because the estimate and the submission
 * are the same question asked twice.
 *
 * Both routes price the very same request, so they must accept the very same inputs: if the estimate
 * were looser than the submission, the page would quote a price for something that cannot actually be
 * ordered, and if it were stricter the live quote would vanish for prompts that generate perfectly
 * well. Nothing here trims the prompt: the framework's global `TrimStrings` middleware has already
 * done it before the rules run, which is what makes a prompt of nothing but spaces fail `required`
 * rather than reaching `SubmitGeneration`, where a blank prompt is a billing failure.
 *
 * The keywords this app documents - `[fail]`, `[slow]`, `[blocked]`, `[duplicate]` - are ordinary
 * prompt text as far as validation goes and are never stripped: they change what the provider does,
 * so dropping them would silently change what the user paid for.
 */
trait GenerationValidationRules
{
    /**
     * Get the validation rules that apply to a generation request.
     *
     * @return array<string, array<int, mixed|string>>
     */
    protected function generationRules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::enum(GenerationSize::class)],
            'quality' => ['required', Rule::enum(GenerationQuality::class)],
            'reference_images' => [
                'nullable',
                'array',
                'max:' . (int) config('generations.max_reference_images'),
            ],
            'reference_images.*' => [
                'string',
                'url:http,https',
                'distinct',
            ],
        ];
    }
}
