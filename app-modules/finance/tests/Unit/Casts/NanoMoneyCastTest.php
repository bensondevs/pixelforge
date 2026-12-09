<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Casts;

use Illuminate\Database\Eloquent\Model;
use PromptEdit\Finance\Casts\NanoMoneyCast;
use PromptEdit\Finance\Support\Money\NanoMoney;

function nanoMoneyCastModel(): Model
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

it('reads a bigint column as a value object', function () {
    $model = nanoMoneyCastModel();
    $model->setRawAttributes(['estimated_provider_cost_nanodollars' => '373875000']);

    $cost = $model->estimated_provider_cost_nanodollars;

    $this->assertInstanceOf(NanoMoney::class, $cost);
    $this->assertSame(373_875_000, $cost->toInt());
    $this->assertSame('0.373875000', $cost->toUsdString(9));
});

it('keeps null null', function () {
    $model = nanoMoneyCastModel();
    $model->setRawAttributes(['estimated_provider_cost_nanodollars' => null]);

    $this->assertNull($model->estimated_provider_cost_nanodollars);
    $this->assertNull($model->getAttributes()['estimated_provider_cost_nanodollars'] ?? null);
});

it('writes a value object back as an integer', function () {
    $model = nanoMoneyCastModel();
    $model->estimated_provider_cost_nanodollars = NanoMoney::fromUsdString('0.467343750');

    $this->assertSame(467_343_750, $model->getAttributes()['estimated_provider_cost_nanodollars']);
    $this->assertIsInt($model->getAttributes()['estimated_provider_cost_nanodollars']);
});

it('accepts raw nanodollars and numeric strings', function () {
    $model = nanoMoneyCastModel();
    $model->estimated_provider_cost_nanodollars = 46_125_000;
    $this->assertSame(46_125_000, $model->getAttributes()['estimated_provider_cost_nanodollars']);

    $model->estimated_provider_cost_nanodollars = '46125000';
    $this->assertSame(46_125_000, $model->getAttributes()['estimated_provider_cost_nanodollars']);
});

it('clears the attribute with null', function () {
    $model = nanoMoneyCastModel();
    $model->estimated_provider_cost_nanodollars = NanoMoney::fromCents(47);
    $model->estimated_provider_cost_nanodollars = null;

    $this->assertNull($model->getAttributes()['estimated_provider_cost_nanodollars']);
});

it('survives a round trip', function () {
    $model = nanoMoneyCastModel();
    $model->estimated_provider_cost_nanodollars = NanoMoney::fromUsdString('0.000000001');

    $fresh = nanoMoneyCastModel();
    $fresh->setRawAttributes($model->getAttributes());

    $this->assertSame(1, $fresh->estimated_provider_cost_nanodollars->toInt());
});
