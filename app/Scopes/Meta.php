<?php

namespace App\Scopes;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use Stringable;
use Traversable;
use UnitEnum;

/**
 * Keeps a query to the rows whose meta key holds one value.
 *
 * The meta column is JSON, and a JSON comparison only matches values of the same
 * storage class: a numeric string never finds the number the same key holds, and an
 * integer never finds the text. Reading that shape off the model's own meta cast -
 * the value object that writes the column is the one that declares what each key
 * is - means a caller passes the enum, the request string or the id it has and the
 * scope hands the database the type it expects.
 *
 * A key the value object does not name (an entry in its extra bag) and a model whose
 * meta is a plain array have nothing to be read against, so only the object itself is
 * reduced to a scalar. A value that cannot represent the declared type is bound
 * unchanged, which matches nothing, exactly as the hand-written where() did.
 *
 * @example Transaction::query()->tap(new Meta('type', CreditTransactionType::Hold))->get()
 */
final readonly class Meta
{
    public function __construct(
        private string $key,
        private mixed $value,
    ) {}

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    public function __invoke(Builder $query): void
    {
        $key = Str::snake($this->key);
        $column = 'meta->' . $key;

        // A row that never carried the key and a row that carries it as null are the
        // same answer here, and json_extract reports both as null.
        if (blank($this->value)) {
            $query->whereNull($column);

            return;
        }

        $type = self::typesOf($query->getModel())[$key] ?? null;
        $values = self::valuesOf($this->value);

        if (count($values) === 1) {
            $query->where($column, '=', self::bind($values[0], $type));

            return;
        }

        // Several values mean "any of these", and whereIn() compiles an empty list into
        // a condition no row can satisfy - which is the right answer for "match none".
        $query->whereIn($column, array_map(
            static fn (mixed $value): mixed => self::bind($value, $type),
            $values,
        ));
    }

    /**
     * Reduces a value to what a binding can carry, then to the type the key stores.
     */
    private static function bind(mixed $value, ?string $type): mixed
    {
        $value = match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => (string) $value,
            default => $value,
        };

        return match ($type) {
            'int' => is_numeric($value) ? (int) $value : $value,
            'float' => is_numeric($value) ? (float) $value : $value,
            'string' => is_scalar($value) ? (string) $value : $value,
            'bool' => is_bool($value) ? (int) $value : $value,
            default => $value,
        };
    }

    /**
     * One value, or the list of values a caller offered as an "any of these".
     *
     * @return list<mixed>
     */
    private static function valuesOf(mixed $value): array
    {
        if ($value instanceof Traversable) {
            $value = iterator_to_array($value);
        } elseif ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        return is_array($value) ? array_values($value) : [$value];
    }

    /**
     * The types the model's own meta value object declares, key by key. A 'json' cast
     * names no class, which leaves the scope with nothing to align a value against.
     *
     * @return array<string, string>
     */
    private static function typesOf(Model $model): array
    {
        $cast = $model->getCasts()['meta'] ?? null;

        if (! is_string($cast) || ! class_exists($cast)) {
            return [];
        }

        $types = [];

        foreach ((new ReflectionClass($cast))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $type = $property->getType();

            if (! $type instanceof ReflectionNamedType) {
                continue;
            }

            $name = $type->isBuiltin()
                ? $type->getName()
                : self::backingType($type->getName());

            if (filled($name)) {
                $types[Str::snake($property->getName())] = $name;
            }
        }

        return $types;
    }

    /**
     * What a backed enum stores, which is what its column compares against. A property
     * typed by a plain class reaches here too, and has no backing type to report.
     */
    private static function backingType(string $enum): ?string
    {
        if (! enum_exists($enum)) {
            return null;
        }

        $backing = (new ReflectionEnum($enum))->getBackingType();

        return $backing instanceof ReflectionNamedType ? $backing->getName() : null;
    }
}
