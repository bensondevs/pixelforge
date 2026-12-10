<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use LogicException;
use PromptEdit\Generations\Enums\GenerationStatus;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\Contracts\WatchesProviderGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\Generation as PixelforgeGeneration;
use PromptEdit\Pixelforge\DataTransferObjects\Generations\WatchedGeneration;
use PromptEdit\Pixelforge\Support\Watching\HttpGenerationWatcher;

/**
 * Looks here before it asks the api.
 *
 * `PixelforgeImageGateway` polls this seam in a loop until a generation stops moving. Its default
 * implementation is a GET per iteration, which was the right answer while polling was the only way to
 * learn anything. A webhook delivery writes the same row, so for the many generations that finish while
 * the wait loop is sleeping, the next request asks for news this application is already holding - and
 * that is a request volume that grows with traffic rather than with lost deliveries.
 *
 * The condition for staying quiet is the row being terminal *and* carrying rates, not merely being
 * terminal. A wait loop that stops has to be able to settle, and `succeeded` with no rates is a row that
 * knows a picture exists but not what it cost - the payload the settle path deliberately refuses to
 * price. So that row still sends the request, and the stale-sync command is what revisits it later.
 *
 * The answer is rebuilt as the provider's own object rather than returned as a flag, because the caller
 * reads cost, image and error off it. A row that answered only "yes, finished" would end the wait and
 * leave the money unrecorded.
 */
final readonly class DatabaseThenHttpGenerationWatcher implements WatchesProviderGeneration
{
    public function __construct(private HttpGenerationWatcher $http) {}

    public function terminalState(string $providerGenerationId): WatchedGeneration
    {
        $row = Generation::query()
            ->where('provider_generation_id', $providerGenerationId)
            ->first();

        if ($row instanceof Generation && $row->isTerminal() && filled($row->rates)) {
            $payload = $this->wire($row);

            $generation = PixelforgeGeneration::fromResponse($payload);

            return new WatchedGeneration(generation: $generation);
        }

        return $this->http->terminalState($providerGenerationId);
    }

    /**
     * The row as the wire payload it was written from.
     *
     * Keys and formats follow the documented generation object exactly - `toResponseArray()` is the
     * reference - so a rebuilt row and a fresh response are indistinguishable downstream. The status is
     * the one part that cannot be copied straight out of the column: this app's lifecycle starts one
     * state earlier than the provider's, and `submitting` has no word on the wire. It cannot reach here
     * (that state is not terminal), and saying so loudly is better than mapping it onto a guess.
     *
     * @return array<string, mixed>
     */
    private function wire(Generation $row): array
    {
        return [
            'id' => (string) $row->provider_generation_id,
            'object' => 'generation',
            'status' => match ($row->status) {
                GenerationStatus::Succeeded => 'succeeded',
                GenerationStatus::Failed => 'failed',
                default => throw new LogicException(
                    "Generation [{$row->uuid}] is not terminal, so it has no provider status to report.",
                ),
            },
            'prompt' => $row->prompt,
            'size' => $row->size->value,
            'quality' => $row->quality->value,
            'reference_images' => $row->referenceImageUrls(),
            'metadata' => $row->metadata ?? [],
            'image_url' => $row->image_url,
            'image_url_expires_at' => self::timestamp($row->image_url_expires_at),
            'usage' => $row->usage,
            'rates' => $row->rates,
            'error' => blank($row->provider_error_code)
                ? null
                : ['code' => $row->provider_error_code, 'message' => $row->provider_error_message],
            // The provider's clock was stored, so it is handed back rather than this row's created_at:
            // a caller that compares moments must compare the same ones an http answer would have given.
            'created_at' => self::timestamp($row->submitted_at ?? $row->created_at),
            'started_at' => self::timestamp($row->started_at),
            'completed_at' => self::timestamp($row->completed_at),
        ];
    }

    /**
     * Back into the Zulu form the api sent, so a rebuilt row is textually a fresh response.
     *
     * Takes any moment rather than naming one class, because the app reads dates as CarbonImmutable while
     * the row's docblocks say Carbon; converting here beats making a caller know which one a cast handed
     * back.
     */
    private static function timestamp(?DateTimeInterface $moment): ?string
    {
        if (blank($moment)) {
            return null;
        }

        return CarbonImmutable::instance($moment)
            ->timezone('UTC')
            ->format('Y-m-d\TH:i:s\Z');
    }
}
