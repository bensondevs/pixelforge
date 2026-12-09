<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Casts;

use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use PromptEdit\Finance\Casts\NanoMoneyCast;
use PromptEdit\Finance\Support\NanoMoney;

class NanoMoneyCastTest extends TestCase
{
    private function model(): Model
    {
        return new class extends Model
        {
            protected function casts(): array
            {
                return [
                    'estimated_provider_cost_nanodollars' => NanoMoneyCast::class,
                ];
            }
        };
    }

    public function test_it_reads_a_bigint_column_as_a_value_object(): void
    {
        $model = $this->model();
        $model->setRawAttributes(['estimated_provider_cost_nanodollars' => '373875000']);

        $cost = $model->estimated_provider_cost_nanodollars;

        $this->assertInstanceOf(NanoMoney::class, $cost);
        $this->assertSame(373_875_000, $cost->toInt());
        $this->assertSame('0.373875000', $cost->toUsdString(9));
    }

    public function test_it_keeps_null_null(): void
    {
        $model = $this->model();
        $model->setRawAttributes(['estimated_provider_cost_nanodollars' => null]);

        $this->assertNull($model->estimated_provider_cost_nanodollars);
        $this->assertNull($model->getAttributes()['estimated_provider_cost_nanodollars'] ?? null);
    }

    public function test_it_writes_a_value_object_back_as_an_integer(): void
    {
        $model = $this->model();
        $model->estimated_provider_cost_nanodollars = NanoMoney::fromUsdString('0.467343750');

        $this->assertSame(467_343_750, $model->getAttributes()['estimated_provider_cost_nanodollars']);
        $this->assertIsInt($model->getAttributes()['estimated_provider_cost_nanodollars']);
    }

    public function test_it_accepts_raw_nanodollars_and_numeric_strings(): void
    {
        $model = $this->model();
        $model->estimated_provider_cost_nanodollars = 46_125_000;
        $this->assertSame(46_125_000, $model->getAttributes()['estimated_provider_cost_nanodollars']);

        $model->estimated_provider_cost_nanodollars = '46125000';
        $this->assertSame(46_125_000, $model->getAttributes()['estimated_provider_cost_nanodollars']);
    }

    public function test_it_clears_the_attribute_with_null(): void
    {
        $model = $this->model();
        $model->estimated_provider_cost_nanodollars = NanoMoney::fromCents(47);
        $model->estimated_provider_cost_nanodollars = null;

        $this->assertNull($model->getAttributes()['estimated_provider_cost_nanodollars']);
    }

    public function test_it_survives_a_round_trip(): void
    {
        $model = $this->model();
        $model->estimated_provider_cost_nanodollars = NanoMoney::fromUsdString('0.000000001');

        $fresh = $this->model();
        $fresh->setRawAttributes($model->getAttributes());

        $this->assertSame(1, $fresh->estimated_provider_cost_nanodollars->toInt());
    }
}
