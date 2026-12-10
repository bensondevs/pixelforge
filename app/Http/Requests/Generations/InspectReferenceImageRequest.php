<?php

namespace App\Http\Requests\Generations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The one address the image probe is allowed to fetch.
 *
 * `authorize()` is true because the route already carries `auth` and `verified` - the same arrangement
 * `EstimateGenerationRequest` accepts, where the group is the policy.
 *
 * The accessor is `imageUrl()` rather than the shorter `url()`: that method already means "the url of
 * this request" to the framework, and `fullUrl()` builds on it, so shadowing it here would quietly
 * rewrite where a redirect back would land.
 */
class InspectReferenceImageRequest extends FormRequest
{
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
        return [
            // The same scheme list `reference_images.*` enforces on a submission, so nothing can be
            // probed that the form would refuse to send, and the same length ceiling.
            'url' => ['required', 'string', 'url:http,https', 'max:2048'],
        ];
    }

    public function imageUrl(): string
    {
        return trim((string) $this->validated('url'));
    }
}
