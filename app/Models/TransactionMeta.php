<?php

namespace App\Models;

use App\Models\Casts\TransactionMetaCast;
use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use PromptEdit\Finance\Enums\CreditTransactionType;

/**
 * The shape every credit ledger entry's meta column has.
 *
 * bavix only records whether money entered or left a wallet, so the business half
 * of the story rides in this column. Reading it through an object instead of
 * data_get() means a caller writes $transaction->meta->type and gets the enum back,
 * while the column itself keeps the snake_case keys the idempotency lookup queries
 * against in SQL.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class TransactionMeta implements Arrayable, Castable, JsonSerializable
{
    /**
     * The keys this class names, so everything else counts as extra.
     *
     * @var list<string>
     */
    private const array KNOWN_KEYS = ['type', 'idempotency_key', 'generation_id', 'description'];

    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public ?CreditTransactionType $type = null,
        public ?string $idempotencyKey = null,
        public ?int $generationId = null,
        public ?string $description = null,
        public array $extra = [],
    ) {}

    /**
     * Reads whatever the column holds: the JSON string a bulk insert left behind,
     * the array a write path handed over, or nothing at all. Malformed input is an
     * empty shape rather than an exception, because a ledger row must stay readable.
     */
    public static function fromRaw(mixed $raw): self
    {
        if ($raw instanceof self) {
            return $raw;
        }

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw)) {
            return new self;
        }

        return new self(
            type: self::typeOf($raw['type'] ?? null),
            idempotencyKey: isset($raw['idempotency_key']) && is_string($raw['idempotency_key']) ? $raw['idempotency_key'] : null,
            generationId: isset($raw['generation_id']) && is_numeric($raw['generation_id']) ? (int) $raw['generation_id'] : null,
            description: isset($raw['description']) && is_string($raw['description']) ? $raw['description'] : null,
            extra: array_diff_key($raw, array_flip(self::KNOWN_KEYS)),
        );
    }

    /**
     * @return class-string<CastsAttributes<TransactionMeta, array<string, mixed>|string|TransactionMeta|null>>
     */
    public static function castUsing(array $arguments): string
    {
        return TransactionMetaCast::class;
    }

    /**
     * Reads a key of the stored shape - including the extras this class knows
     * nothing about - which is what a caller wants when it is hunting for a value
     * a feature started writing after this shape was frozen.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->toArray()[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'type' => $this->type?->getKey(),
            'idempotency_key' => $this->idempotencyKey,
            'generation_id' => $this->generationId,
            'description' => $this->description,
            ...$this->extra,
        ], static fn (mixed $value): bool => filled($value));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function typeOf(mixed $value): ?CreditTransactionType
    {
        if (! $value instanceof CreditTransactionType && ! is_string($value) && ! is_int($value)) {
            return null;
        }

        return CreditTransactionType::find($value);
    }
}
