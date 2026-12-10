<?php

namespace App\Http\Controllers\Generations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Generations\InspectReferenceImageRequest;
use App\Support\ReferenceImageInspector;

/**
 * Whether the address in this request serves a picture, as JSON, without writing anything.
 *
 * The plain-array answer is the same shape `EstimateController` documents and for the same reason: the
 * generate page checks an address the moment typing pauses, and an Inertia round trip would re-render
 * the form to update one line of text under a field.
 *
 * The url comes back in the body because four rows can be checked at once and the page has to know
 * which verdict belongs to which one.
 */
class InspectReferenceImageController extends Controller
{
    public function __construct(private readonly ReferenceImageInspector $inspector) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(InspectReferenceImageRequest $request): array
    {
        $url = $request->imageUrl();

        $inspection = $this->inspector->inspect($url);
        $inspection['url'] = $url;

        return $inspection;
    }
}
