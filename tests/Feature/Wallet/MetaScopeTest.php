<?php

use App\Scopes\Meta;
use Bavix\Wallet\Models\Wallet;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;
use PromptEdit\Finance\Support\Wallet\CreditTransactionMeta;

/**
 * A JSON comparison is strict about storage classes, so a numeric string never matches
 * the number the same meta key holds: every reader had to know each key's shape and
 * clean its argument up before writing the where(). One invokable scope takes the key and
 * the value as the caller means them - an enum, a request string, an integer - and binds
 * the type the column actually stores, which it reads off the model's own meta cast.
 */
it('filters an enum key by the enum instead of by its value', function () {
    $user = creditUser();
    app(HoldCredits::class)($user, 300, 'gen-1:hold');

    $ledger = $user->getCreditLedger();

    $scoped = $ledger->query()->tap(new Meta('type', CreditTransactionType::Hold))->count();

    $this->assertSame(1, $scoped);
    $this->assertSame($ledger->query()->where('meta->type', 'hold')->count(), $scoped);
});

it('binds a numeric string as the number an int key stores', function () {
    $user = creditUser();
    app(HoldCredits::class)($user, 300, 'gen-1:hold', generationId: 12345);

    $ledger = $user->getCreditLedger();

    $this->assertSame(
        0,
        $ledger->query()->where('meta->generation_id', '12345')->count(),
        'A raw JSON comparison cannot see past its own storage class, which is the trap the scope removes.',
    );
    $this->assertSame(1, $ledger->query()->tap(new Meta('generation_id', '12345'))->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('generation_id', 12345))->count());
});

it('binds a number as the text a string key stores', function () {
    $user = creditUser();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    $wallet->withdraw(10, CreditTransactionMeta::build(CreditTransactionType::Adjustment, '12345'), false);

    $ledger = $user->getCreditLedger();

    $this->assertSame(0, $ledger->query()->where('meta->idempotency_key', 12345)->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('idempotency_key', '12345'))->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('idempotency_key', 12345))->count());
});

it('takes the property name and binds the declared type', function () {
    $user = creditUser();
    app(HoldCredits::class)($user, 300, 'gen-1:hold', generationId: 12345);

    $query = $user->getCreditLedger()->query()->tap(new Meta('generationId', '12345'));

    $this->assertSame(1, $query->count());
    $this->assertStringContainsString('json_extract', $query->toSql());
    $this->assertStringContainsString('generation_id', $query->toSql());

    $bindings = $query->getBindings();

    $this->assertSame(12345, end($bindings));
});

it('reads a null value as a meta key the row does not carry', function () {
    $user = creditUser();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    $ledger = $user->getCreditLedger();

    $this->assertSame(1, $ledger->query()->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('description', null))->count());

    $wallet->withdraw(
        10,
        CreditTransactionMeta::build(CreditTransactionType::Adjustment, 'adj:1', description: 'Goodwill'),
        false,
    );

    $this->assertSame(2, $ledger->query()->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('description', null))->count());
});

it('matches any value out of a list of enums', function () {
    $user = creditUser();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    app(HoldCredits::class)($user, 300, 'gen-1:hold');
    $wallet->withdraw(50, CreditTransactionMeta::build(CreditTransactionType::Capture, 'gen-1:capture'), false);

    $ledger = $user->getCreditLedger();

    $this->assertSame(2, $ledger->query()->tap(new Meta('type', [
        CreditTransactionType::Hold,
        CreditTransactionType::Capture,
    ]))->count());
    $this->assertSame(1, $ledger->query()->tap(new Meta('type', collect([CreditTransactionType::Hold])))->count());
});

it('filters a key the meta shape does not name', function () {
    $user = creditUser();
    app(HoldCredits::class)($user, 300, 'gen-1:hold', extraMeta: ['channel' => 'webhook']);

    $ledger = $user->getCreditLedger();

    $this->assertSame(1, $ledger->query()->tap(new Meta('channel', 'webhook'))->count());
    $this->assertSame(0, $ledger->query()->tap(new Meta('channel', 'email'))->count());
});

it('filters a model whose meta column has no value object', function () {
    $user = creditUser();
    $wallet = $user->fresh()->getWallet('credits');

    $this->assertInstanceOf(Wallet::class, $wallet);

    $this->assertSame(1, Wallet::query()->whereKey($wallet->getKey())->tap(new Meta('currency', 'USD'))->count());
    $this->assertSame(0, Wallet::query()->whereKey($wallet->getKey())->tap(new Meta('currency', 'EUR'))->count());
});
