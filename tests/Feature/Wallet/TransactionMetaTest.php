<?php

use App\Models\Transaction;
use App\Models\TransactionMeta;
use Illuminate\Support\Facades\DB;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;

/**
 * The ledger's meta column carries the business reason for a movement, and every
 * reader used to dig it out with data_get(). Casting it to TransactionMeta means a
 * caller writes $transaction->meta->type and gets the enum back, while the column
 * itself keeps the exact JSON shape the idempotency lookup queries against.
 */
it('a wallet write hands back the app transaction model', function () {
    $user = creditUser();

    $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12);

    $this->assertInstanceOf(Transaction::class, $hold);
    $this->assertSame(CreditTransactionType::Hold, $hold->meta->type);
    $this->assertSame('gen-1:hold', $hold->meta->idempotencyKey);
    $this->assertSame(12, $hold->meta->generationId);
    $this->assertNull($hold->meta->description);
});

it('keys the model does not know about stay reachable', function () {
    $user = creditUser();

    $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', extraMeta: ['provider' => 'pixelforge']);

    $this->assertSame('pixelforge', $hold->meta->get('provider'));
    $this->assertTrue($hold->meta->has('provider'));
    $this->assertNull($hold->meta->get('nothing'));
    $this->assertSame('fallback', $hold->meta->get('nothing', 'fallback'));
    $this->assertSame(['provider' => 'pixelforge'], $hold->meta->extra);
});

it('a row without meta reads as an empty shape instead of null', function () {
    $user = creditUser();
    $wallet = $user->fresh()->getWallet('credits');

    DB::table('transactions')->insert([
        'uuid' => 'raw-row-without-meta',
        'payable_type' => $wallet->getMorphClass(),
        'payable_id' => $wallet->getKey(),
        'wallet_id' => $wallet->getKey(),
        'type' => 'deposit',
        'amount' => 5,
        'confirmed' => true,
        'meta' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $transaction = Transaction::query()->where('uuid', 'raw-row-without-meta')->firstOrFail();

    $this->assertInstanceOf(TransactionMeta::class, $transaction->meta);
    $this->assertNull($transaction->meta->type);
    $this->assertNull($transaction->meta->idempotencyKey);
    $this->assertSame([], $transaction->meta->toArray());
});

it('writing an array persists the column bavix queries against', function () {
    $user = creditUser();

    $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12);
    $this->assertInstanceOf(Transaction::class, $hold);

    $hold->meta = ['type' => 'capture', 'generation_id' => 12, 'whatever' => 'x'];
    $hold->save();

    $fresh = Transaction::query()->whereKey($hold->getKey())->firstOrFail();

    $this->assertSame(CreditTransactionType::Capture, $fresh->meta->type);
    $this->assertSame(12, $fresh->meta->generationId);
    $this->assertSame(['whatever' => 'x'], $fresh->meta->extra);

    $stored = DB::table('transactions')->where('id', $hold->getKey())->value('meta');

    $this->assertIsString($stored);
    $this->assertSame('capture', json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR)['type']);
});

it('the serialised shape is the snake case one the ledger pages expect', function () {
    $user = creditUser();

    $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12);
    $this->assertInstanceOf(Transaction::class, $hold);

    $this->assertSame([
        'type' => 'hold',
        'idempotency_key' => 'gen-1:hold',
        'generation_id' => 12,
    ], $hold->meta->toArray());
    $this->assertSame('hold', json_decode($hold->toJson(), true, flags: JSON_THROW_ON_ERROR)['meta']['type']);
});

it('meta written by the bulk insert path is read from its json string', function () {
    $meta = TransactionMeta::fromRaw('{"type":"top_up","idempotency_key":"purchase:1"}');

    $this->assertSame(CreditTransactionType::TopUp, $meta->type);
    $this->assertSame('purchase:1', $meta->idempotencyKey);
});

it('an unreadable type never turns into a crash', function () {
    $this->assertNull(TransactionMeta::fromRaw(['type' => 'refunded'])->type);
    $this->assertNull(TransactionMeta::fromRaw(['type' => ['nested']])->type);
    $this->assertNull(TransactionMeta::fromRaw('not json at all')->type);
    $this->assertNull(TransactionMeta::fromRaw(null)->type);
});
