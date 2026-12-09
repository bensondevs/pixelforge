<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every call the module made to Pixelforge, one row each.
 *
 * The log exists because the provider is asynchronous and bills by token: when an image costs
 * something nobody expected, the answer is in what was sent and what came back. That makes the
 * table a copy of production traffic, so the columns are written to be safe to keep - the
 * recorder masks the api key, drops the image bytes and truncates the rest at a configured
 * limit. Nothing here is a foreign key to the generations table on purpose: a request is logged
 * even when the row it belongs to could not be written, and a failed insert must never cascade
 * back into the call it was recording.
 *
 * `(kind, created_at)` is the index the admin filter uses - "all pricing fetches from last
 * week" - without dragging the whole log through a sort.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pixelforge_outbounds', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('kind', 32)->index();
            $table->string('method', 8);
            $table->text('url');
            $table->json('request_headers')->nullable();
            $table->json('request_body')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_headers')->nullable();
            $table->text('response_body')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('exception')->nullable();
            $table->string('provider_generation_id', 64)->nullable()->index();
            $table->timestamps();

            $table->index(['kind', 'created_at']);
        });
    }
};
