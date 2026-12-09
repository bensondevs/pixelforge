<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('wallet.transfer.table', 'transfers'), static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('from_id');
            $table->unsignedBigInteger('to_id');
            $table->enum('status', ['exchange', 'transfer', 'paid', 'refund', 'gift'])
                ->default('transfer');
            $table->enum('status_last', ['exchange', 'transfer', 'paid', 'refund', 'gift'])
                ->nullable();
            $table->unsignedBigInteger('deposit_id');
            $table->unsignedBigInteger('withdraw_id');
            $table->decimal('discount', 64, 0)
                ->default(0);
            $table->decimal('fee', 64, 0)
                ->default(0);
            $table->json('extra')
                ->nullable();
            $table->uuid()
                ->unique();
            $table->timestamps();
            $table->softDeletesTz();

            $table->index('from_id');
            $table->index('to_id');

            $table->foreign('deposit_id')
                ->references('id')
                ->on(config('wallet.transaction.table', 'transactions'))
                ->onDelete('cascade');

            $table->foreign('withdraw_id')
                ->references('id')
                ->on(config('wallet.transaction.table', 'transactions'))
                ->onDelete('cascade');
        });
    }
};
