<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use PromptEdit\Finance\Casts\NanoMoneyCast;
use PromptEdit\Finance\Support\Money\NanoMoney;

/**
 * One UTC day of the reconciliation between Pixelforge's bill and this installation's records.
 *
 * Written by {@see \PromptEdit\Pixelforge\Support\Usage\UsageCheckRecorder} from the rows
 * `pixelforge:reconcile-usage` has already diffed, and read by the admin spend report. Nothing in here
 * recomputes anything: both sides of the comparison came from somewhere else, and a column that was
 * derived on the way in would be a second answer to the same question.
 *
 * The rows are keyed by day rather than appended, so `checked_at` is when the *statement* was last made,
 * not when the day was first looked at - which is the timestamp an operator needs in order to trust it.
 *
 * @property int $id
 * @property Carbon $date
 * @property int $provider_generations
 * @property NanoMoney $provider_cost_nanodollars
 * @property NanoMoney $recorded_cost_nanodollars
 * @property NanoMoney $drift_nanodollars
 * @property array<string, int>|null $provider_tokens
 * @property Carbon $checked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'date',
    'provider_generations',
    'provider_cost_nanodollars',
    'recorded_cost_nanodollars',
    'drift_nanodollars',
    'provider_tokens',
    'checked_at',
])]
class UsageCheck extends Model
{
    protected $table = 'pixelforge_usage_checks';

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'provider_generations' => 'integer',
            'provider_cost_nanodollars' => NanoMoneyCast::class,
            'recorded_cost_nanodollars' => NanoMoneyCast::class,
            // Signed: the same NanoMoney the command diffs with, because a drift that lost its sign would
            // turn "we billed what they did not" into "everything agrees".
            'drift_nanodollars' => NanoMoneyCast::class,
            'provider_tokens' => 'array',
            'checked_at' => 'datetime',
        ];
    }
}
