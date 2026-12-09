<?php

namespace App\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a query to the ledger rows that actually moved money.
 *
 * bavix marks a transaction unconfirmed while the movement behind it is still
 * in flight, and an unconfirmed row is a movement that has not happened yet.
 * One invokable scope means every ledger read agrees on that instead of
 * repeating the column name.
 *
 * @example Transaction::query()->tap(new Confirmed)->get()
 */
final readonly class Confirmed
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function __invoke(Builder $query): void
    {
        $query->where('confirmed', true);
    }
}
