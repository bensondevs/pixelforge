<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * bavix/laravel-wallet purchases (the cart/checkout helper). Unused by this app,
 * but the package resolves the model, so the table ships with the rest of the
 * schema rather than failing at runtime if a transfer is ever recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('wallet.purchase.table', 'wallet_purchases'), static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('transfer_id')
                ->unique();
            $table->unsignedBigInteger('from_id');
            $table->unsignedBigInteger('to_id');
            $table->enum('status', ['exchange', 'transfer', 'paid', 'refund', 'gift'])
                ->default('transfer');
            $table->timestamps();

            $table->foreign('transfer_id')
                ->references('id')
                ->on(config('wallet.transfer.table', 'transfers'))
                ->onDelete('cascade');

            $table->index(['from_id', 'to_id', 'status', 'id'], 'wallet_purchases_from_to_status_id');
            $table->index(['to_id', 'status', 'id'], 'wallet_purchases_to_status_id');
        });
    }
};
