<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use PromptEdit\Generations\Actions\ApplyGenerationState;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use Throwable;

/**
 * Asks Pixelforge about the generations whose webhook never arrived.
 *
 * Deliveries are documented as at-least-once, which is how a lost one is described in advance. A row
 * left `queued` with a hold against it is the worst state this application can reach: the user can
 * neither spend the held credits nor get them back, and nothing will move the row again by itself. So
 * a scheduled command finds every row that should have progressed by now and hands the provider's
 * answer to the same writer a webhook uses - one settle path, one money path, whichever of the two
 * happened to notice first.
 *
 * It asks with `GET /v1/generations/{id}` and nothing else. The create endpoint is not idempotent in
 * the way that matters here: re-running a generation would bill a second picture to answer a question
 * one GET settles, and the row already holds the id to ask with.
 *
 * The window matters as much as the query. Rows touched inside it are left alone, which is what keeps
 * the command's request count proportional to the number of stuck generations rather than to the
 * number of generations, and lets it run every minute without becoming the reason a rate limit trips.
 */
final class SyncStaleGenerations extends Command
{
    protected $signature = 'generations:sync-stale
            {--limit=50 : The most generations to ask the api about in one run}';

    protected $description = 'Poll Pixelforge for generations that should have moved by now';

    public function handle(GenerationsHttpClient $generations, ApplyGenerationState $apply): int
    {
        $cutoff = now()->subSeconds(max(1, (int) config('generations.stale_after_seconds', 120)));
        $limit = max(1, (int) $this->option('limit'));

        $candidates = $this->candidates($cutoff, $limit);
        $asked = 0;
        $finished = 0;
        $running = 0;
        $refused = 0;
        $unsent = 0;
        $unreachable = 0;

        foreach ($candidates as $row) {
            $providerId = $row->provider_generation_id;

            // Nothing to ask with. This is a submission the provider has not accepted yet, or one whose
            // own job is still retrying - and that job will settle the row without help, so the command
            // says why it passed rather than quietly reporting a clean run.
            if (! is_string($providerId) || blank($providerId)) {
                $unsent++;

                continue;
            }

            try {
                $state = $generations->retrieve($providerId);
            } catch (Throwable $failure) {
                $unreachable++;
                $this->components->error("Generation [{$row->uuid}] could not be read: " . $failure->getMessage());

                continue;
            }

            $asked++;

            if (! $apply($row, $state)) {
                $refused++;

                continue;
            }

            $state->isTerminal() ? $finished++ : $running++;
        }

        if ($unsent > 0) {
            $this->line("  {$unsent} skipped: no Pixelforge generation id yet, so there was nothing to ask.");
        }

        $this->components->info(
            "{$candidates->count()} stale generation(s) considered: {$asked} asked, {$finished} finished, "
            . "{$running} still running, {$refused} already ahead, {$unreachable} unreadable."
        );

        // A row this command could not read stays stale and is retried on the next run, so the run
        // itself is not a failure: exiting non-zero would turn one deleted generation into an alert.
        return self::SUCCESS;
    }

    /**
     * The rows worth asking about: still moving, or finished without ever being priced.
     *
     * The second half is the narrow hole the settle path leaves open on purpose. A payload that says
     * `succeeded` but carries no rates cannot be billed, and the row stays finished-but-unsettled rather
     * than being billed a guess. Without revisiting it, those held credits would be held forever - which
     * is why `succeeded` appears in a query for things that may still move.
     *
     * Both stale tests are ORed rather than ANDed because a row that has never been synced has no
     * `last_synced_at` at all, and `NULL < cutoff` is not true. Ordering by the same coalesced moment
     * means the longest-waiting generation is asked about first when the limit cuts the batch.
     *
     * Statuses are bound as cases, not as strings: the query builder unwraps each one to its value,
     * so the derived in-progress list cannot drift from the column's contents out of sight here.
     *
     * @return Collection<int, Generation>
     */
    private function candidates(CarbonImmutable $cutoff, int $limit): Collection
    {
        return Generation::query()
            ->where(function (Builder $query): void {
                $query->whereIn('status', GenerationStatus::inProgressCases())
                    ->orWhere(function (Builder $unsettled): void {
                        $unsettled->where('status', GenerationStatus::Succeeded)
                            ->whereNull('settled_at');
                    });
            })
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where(function (Builder $neverSynced) use ($cutoff): void {
                    $neverSynced->whereNull('last_synced_at')
                        ->where('created_at', '<', $cutoff);
                })
                    ->orWhere('last_synced_at', '<', $cutoff);
            })
            ->orderByRaw('coalesce(last_synced_at, created_at)')
            ->limit($limit)
            ->get();
    }
}
