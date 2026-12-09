<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every delivery Pixelforge pushed at us, including the ones we refused.
 *
 * Webhooks are the source of truth for a generation's state, so the question "why does this row say
 * succeeded?" has to be answerable from evidence rather than memory. That means writing the row
 * before the signature is checked and before the generation is matched: a probe we rejected and an
 * event that arrived for a generation we could not find are both things somebody will need to see
 * later, and a table that only holds successes cannot answer a support ticket about a failure.
 *
 * `event_id` is unique because Pixelforge documents at-least-once delivery, and the only honest
 * dedupe is the one the database enforces - a check-then-insert here would race two deliveries of
 * the same event and settle a generation twice. It is a string rather than a uuid because the
 * provider's own ids are `evt_`-prefixed tokens it never promises to be ulids.
 *
 * The foreign key is nullOnDelete rather than cascade: when a user's history is deleted, the events
 * that describe what the provider did stay, because they are also the audit trail for the money.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generation_webhook_events', static function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->string('type', 64);
            $table->unsignedTinyInteger('delivery_attempt')->nullable();
            $table->foreignId('generation_id')->nullable()->constrained('generations')->nullOnDelete();
            $table->json('payload');
            $table->boolean('signature_valid')->default(false);
            $table->string('outcome', 24);
            $table->text('error')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('applied_at')->nullable();

            $table->index(['outcome', 'received_at']);
        });
    }
};
