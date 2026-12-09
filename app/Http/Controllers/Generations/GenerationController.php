<?php

namespace App\Http\Controllers\Generations;

use App\Http\Controllers\Controller;
use App\Support\SelectOptions;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PromptEdit\Finance\Exceptions\InsufficientCredits;
use PromptEdit\Generations\Actions\RetryGeneration;
use PromptEdit\Generations\DataTransferObjects\GenerationPresenter;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Generations\Support\UserGenerationQuery;

class GenerationController extends Controller
{
    public function __construct(
        private readonly UserGenerationQuery $generations,
        private readonly RetryGeneration $retryGeneration,
    ) {}

    /**
     * This user's generations, newest first, with what the filtered set cost beside it.
     *
     * Both come out of `UserGenerationQuery` with the same filter for the same reason the class
     * exists: a page that lists five generations and totals fifty reads like a billing error. The
     * status filter is validated rather than guessed at, because a query parameter that stopped
     * matching would otherwise look like an empty history.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(GenerationStatus::class)],
        ]);

        $status = isset($validated['status']) ? GenerationStatus::from($validated['status']) : null;
        $statuses = $status === null ? null : [$status];

        $page = $this->generations->paginate($user, $statuses);

        return Inertia::render('generations/Index', [
            'generations' => [
                'data' => array_map(
                    static fn (Generation $generation): array => GenerationPresenter::for($generation)->toArray(),
                    $page->items(),
                ),
                'links' => [
                    // Four urls rather than the paginator's own link collection: what Laravel renders
                    // for a page slot is HTML (`&laquo;`, `&raquo;`), which a component would have to
                    // decode before it could draw a button. Page numbers come from `meta` below.
                    'first' => $page->url(1),
                    'last' => $page->url($page->lastPage()),
                    'prev' => $page->currentPage() > 1 ? $page->url($page->currentPage() - 1) : null,
                    'next' => $page->hasMorePages() ? $page->url($page->currentPage() + 1) : null,
                ],
                'meta' => [
                    'currentPage' => $page->currentPage(),
                    'from' => $page->firstItem(),
                    'lastPage' => $page->lastPage(),
                    'path' => $page->path(),
                    'perPage' => $page->perPage(),
                    'to' => $page->lastItem(),
                    'total' => $page->total(),
                ],
            ],
            'chargedCents' => $this->generations->chargedCents($user, $statuses),
            'statusOptions' => SelectOptions::fromMap(GenerationStatus::options()),
            'status' => $status?->value,
        ]);
    }

    /**
     * One generation, in the same shape the history list renders.
     */
    public function show(Request $request, Generation $generation): Response
    {
        Gate::authorize('view', $generation);

        return Inertia::render('generations/Show', [
            'generation' => GenerationPresenter::for($generation)->toArray(),
        ]);
    }

    /**
     * Buy the same picture again as a new generation.
     *
     * A retry prices today's rates rather than the ones the first attempt saw, so a row that was
     * affordable last week can be unaffordable now - and unlike the generate form, this request carries
     * no fields to validate a price against. Both refusals belong on the page as errors rather than as a
     * 500: `DomainException` says the row is not in a state to be bought again, `InsufficientCredits`
     * says the person is not, and only the second one has a way out that is not a different picture.
     */
    public function retry(Request $request, Generation $generation): RedirectResponse
    {
        Gate::authorize('retry', $generation);

        try {
            ($this->retryGeneration)($generation);
        } catch (DomainException $failure) {
            return back()->withErrors(['generation' => $failure->getMessage()]);
        } catch (InsufficientCredits $failure) {
            return back()->withErrors(['credits' => $failure->toValidationMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retry started.')]);

        return to_route('generations.index');
    }
}
