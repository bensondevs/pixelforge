<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the provider says it billed, against what this installation wrote down - one row per UTC day.
 *
 * `pixelforge:reconcile-usage` could already print the comparison, and a printed comparison is worth
 * exactly as much as the morning it was printed in. Persisting it is what lets the admin report answer
 * "did we drift last Tuesday" without calling the api during a page render, and lets a check that runs
 * at 00:20 be read at 15:00 by somebody who was asleep when it ran.
 *
 * `date` is unique because the row is a statement about a day, not a log of runs: the provider restates
 * usage rows and the local ledger gets backfilled, so the second run over a day has to revise the first.
 * Two rows for one day would make every sum over this table wrong, quietly.
 *
 * `drift_nanodollars` is signed and follows the command's convention - provider minus recorded. Positive
 * means Pixelforge billed money nobody was charged for here, negative means we charged for a picture the
 * provider's bill does not contain. Those are different investigations, and a signed column is the only
 * way to tell them apart after the fact.
 *
 * `provider_tokens` is null rather than a row of zeros for a day the provider never mentioned, which is
 * the same difference the command prints: a day nobody billed is not a day that cost nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pixelforge_usage_checks', static function (Blueprint $table): void {
            $table->id();
            $table->date('date')->unique();
            $table->unsignedInteger('provider_generations')->default(0);
            $table->unsignedBigInteger('provider_cost_nanodollars')->default(0);
            $table->unsignedBigInteger('recorded_cost_nanodollars')->default(0);
            $table->bigInteger('drift_nanodollars');
            $table->json('provider_tokens')->nullable();
            $table->timestamp('checked_at');
            $table->timestamps();

            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pixelforge_usage_checks');
    }
};
