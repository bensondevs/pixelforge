<?php

namespace Tests\Feature\Wallet;

use App\Models\Transaction;
use App\Models\TransactionMeta;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use PromptEdit\Finance\Actions\Wallet\HoldCredits;
use PromptEdit\Finance\Actions\Wallet\TopUpCredits;
use PromptEdit\Finance\Enums\CreditTransactionType;
use Tests\TestCase;

/**
 * The ledger's meta column carries the business reason for a movement, and every
 * reader used to dig it out with data_get(). Casting it to TransactionMeta means a
 * caller writes $transaction->meta->type and gets the enum back, while the column
 * itself keeps the exact JSON shape the idempotency lookup queries against.
 */
class TransactionMetaTest extends TestCase
{
    use RefreshDatabase;

    private function user(int $balanceCents = 1_000): User
    {
        $user = User::factory()->create();

        if ($balanceCents > 0) {
            app(TopUpCredits::class)($user, $balanceCents, "purchase:{$user->id}");
        }

        return $user;
    }

    #[Test]
    public function a_wallet_write_hands_back_the_app_transaction_model(): void
    {
        $user = $this->user();

        $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12);

        $this->assertInstanceOf(Transaction::class, $hold);
        $this->assertSame(CreditTransactionType::Hold, $hold->meta->type);
        $this->assertSame('gen-1:hold', $hold->meta->idempotencyKey);
        $this->assertSame(12, $hold->meta->generationId);
        $this->assertNull($hold->meta->description);
    }

    #[Test]
    public function keys_the_model_does_not_know_about_stay_reachable(): void
    {
        $user = $this->user();

        $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', extraMeta: ['provider' => 'pixelforge']);

        $this->assertSame('pixelforge', $hold->meta->get('provider'));
        $this->assertTrue($hold->meta->has('provider'));
        $this->assertNull($hold->meta->get('nothing'));
        $this->assertSame('fallback', $hold->meta->get('nothing', 'fallback'));
        $this->assertSame(['provider' => 'pixelforge'], $hold->meta->extra);
    }

    #[Test]
    public function a_row_without_meta_reads_as_an_empty_shape_instead_of_null(): void
    {
        $user = $this->user();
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
    }

    #[Test]
    public function writing_an_array_persists_the_column_bavix_queries_against(): void
    {
        $user = $this->user();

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
    }

    #[Test]
    public function the_serialised_shape_is_the_snake_case_one_the_ledger_pages_expect(): void
    {
        $user = $this->user();

        $hold = app(HoldCredits::class)($user, 47, 'gen-1:hold', generationId: 12);
        $this->assertInstanceOf(Transaction::class, $hold);

        $this->assertSame([
            'type' => 'hold',
            'idempotency_key' => 'gen-1:hold',
            'generation_id' => 12,
        ], $hold->meta->toArray());
        $this->assertSame('hold', json_decode($hold->toJson(), true, flags: JSON_THROW_ON_ERROR)['meta']['type']);
    }

    #[Test]
    public function meta_written_by_the_bulk_insert_path_is_read_from_its_json_string(): void
    {
        $meta = TransactionMeta::fromRaw('{"type":"top_up","idempotency_key":"purchase:1"}');

        $this->assertSame(CreditTransactionType::TopUp, $meta->type);
        $this->assertSame('purchase:1', $meta->idempotencyKey);
    }

    #[Test]
    public function an_unreadable_type_never_turns_into_a_crash(): void
    {
        $this->assertNull(TransactionMeta::fromRaw(['type' => 'refunded'])->type);
        $this->assertNull(TransactionMeta::fromRaw(['type' => ['nested']])->type);
        $this->assertNull(TransactionMeta::fromRaw('not json at all')->type);
        $this->assertNull(TransactionMeta::fromRaw(null)->type);
    }
}
