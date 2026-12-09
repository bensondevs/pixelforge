<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * bavix/laravel-wallet wallets, one per user (slug "credits"). `balance` is
 * decimal(64, 0): an exact integer count of minor units, which for us is whole
 * cents. `decimal_places` stays at the package default of 2, so the model can
 * hand the UI either the integer (balanceInt) or a formatted string (balance).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('wallet.wallet.table', 'wallets'), static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->morphs('holder');
            $table->string('name');
            $table->string('slug')
                ->index();
            $table->uuid()
                ->unique();
            $table->string('description')
                ->nullable();
            $table->json('meta')
                ->nullable();
            $table->decimal('balance', 64, 0)
                ->default(0);
            $table->unsignedSmallInteger('decimal_places')
                ->default(2);
            $table->timestamps();
            $table->softDeletesTz();

            $table->unique(['holder_type', 'holder_id', 'slug']);
        });

        Schema::table(config('wallet.transaction.table', 'transactions'), static function (Blueprint $table): void {
            $table->foreign('wallet_id')
                ->references('id')
                ->on(config('wallet.wallet.table', 'wallets'))
                ->onDelete('cascade');
        });
    }
};
