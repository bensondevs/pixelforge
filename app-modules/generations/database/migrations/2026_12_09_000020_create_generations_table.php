<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per image this app asked Pixelforge to make, and the only place its money story lives.
 *
 * The row is deliberately wide. A generation is written by four callers that never speak to each
 * other - the queued submit job, the SDK's own wait loop, a webhook that may arrive first, and the
 * stale-sync command - so it has to hold the provider's answer, our estimate of the cost, the
 * settled cost, the hold that covers it, and the timestamps that show which of those writers actually
 * got here. Everything that would otherwise be inferred from timing lives in a column instead,
 * because "was this generation already charged?" cannot depend on reading a log.
 *
 * Two decisions worth stating: the estimate is frozen at submit time (the pricing table moves, and a
 * user who was quoted $0.47 must not be billed against tomorrow's rates), and the provider's image
 * URL is stored alongside a copy of our own, because the provider link dies within a day and the
 * history page outlives it.
 *
 * `event_sequence` is a local write counter, not a provider timestamp: Pixelforge's generation object
 * has no `updated_at`, so the ordering that matters here is "how many times has something recorded
 * state onto this row", which is what lets an admin viewer and a same-rank rewrite agree.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', static function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('model', 64);
            $table->string('provider_generation_id', 64)->nullable();
            $table->string('idempotency_key', 36)->unique();
            $table->string('status', 16);
            $table->string('source', 16);
            $table->text('prompt');
            $table->string('size', 16);
            $table->string('quality', 16);
            $table->json('reference_images')->nullable();
            $table->json('metadata')->nullable();

            // Two possible pictures: the copy this app downloaded, and the provider's link with the
            // moment it stops working. A row can have neither, one, or (briefly) both.
            $table->string('image_path')->nullable();
            $table->string('image_disk', 32)->nullable();
            $table->string('image_url')->nullable();
            $table->timestampTz('image_url_expires_at')->nullable();

            // The token counts and the per-token rates as the provider reported them, kept together
            // because the charge is recomputed from these two and must stay reproducible.
            $table->json('usage')->nullable();
            $table->json('rates')->nullable();
            $table->string('provider_error_code', 64)->nullable();
            $table->text('provider_error_message')->nullable();

            $table->unsignedInteger('event_sequence')->default(0);

            $table->bigInteger('estimated_provider_cost_nanodollars')->nullable();
            $table->bigInteger('provider_cost_nanodollars')->nullable();
            $table->unsignedInteger('estimated_charged_cents')->nullable();
            $table->unsignedInteger('max_charged_cents')->nullable();
            $table->unsignedInteger('charged_cents')->nullable();
            $table->unsignedInteger('hold_cents')->nullable();

            $table->timestampTz('hold_released_at')->nullable();
            $table->timestampTz('settled_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestamps();

            // The provider's id is the only thing a webhook can match a row by, and the same
            // generation must never exist twice - so the pair is unique, while a nullable
            // provider_generation_id still allows rows that predate the create response.
            $table->unique(['provider', 'provider_generation_id']);
            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }
};
