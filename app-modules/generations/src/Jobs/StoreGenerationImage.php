<?php

declare(strict_types=1);

namespace PromptEdit\Generations\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use PromptEdit\Generations\Models\Generation;
use PromptEdit\Pixelforge\Gateway\Http\GenerationsHttpClient;
use RuntimeException;

/**
 * Keeps this app's own copy of a picture Pixelforge will stop serving.
 *
 * A provider image url is signed and expires about a day after the generation finishes, while a history
 * page is expected to still show the picture a month later. So the bytes are fetched once and written to
 * storage, and the row records where they went.
 *
 * It runs as a job and it fetches over http rather than reusing the bytes from the SDK response, because
 * the two ways a generation finishes look nothing alike: the submit path still holds a response object,
 * while a webhook-settled generation has a url and nothing else. One code path for both is what makes a
 * generation the app only learnt about late look the same as one it watched.
 *
 * The row is re-read because a queued job may run long after the request that queued it, and the path is
 * only written once the bytes are actually on disk. A row claiming a copy that was never written turns a
 * working picture into a broken thumbnail, which is worse than admitting it was never stored.
 */
final class StoreGenerationImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public Generation $generation) {}

    public function handle(GenerationsHttpClient $generations): void
    {
        $row = $this->generation->refresh();

        if (blank($row) || filled($row->image_path) || blank($row->image_url)) {
            return;
        }

        // Past the expiry there is nothing left to fetch, and no retry can change that. Leaving the copy
        // unstored is the honest outcome - the alternative is a job that fails five times for a link the
        // provider has already revoked.
        if ($row->image_url_expires_at?->isPast() === true) {
            return;
        }

        $disk = (string) config('generations.image_disk');

        $download = Storage::disk($disk)->put(
            $path = self::path($row),
            $generations->download($row->image_url),
        );

        if (! $download) {
            throw new RuntimeException("The image disk refused to write [{$path}].");
        }

        $row->forceFill([
            'image_path' => $path,
            'image_disk' => $disk,
        ])->save();
    }

    /**
     * Where this generation's copy lives, keyed by the uuid rather than the provider's id so that two
     * rows can never overwrite each other's pictures.
     */
    public static function path(Generation $generation): string
    {
        return trim((string) config('generations.image_path'), '/') . '/' . $generation->uuid . '.png';
    }
}
