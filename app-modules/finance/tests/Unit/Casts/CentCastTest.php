<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Casts;

use Illuminate\Database\Eloquent\Model;
use PromptEdit\Finance\Casts\CentCast;

function centCastModel(): Model
{
    return new class extends Model
    {
        protected function casts(): array
        {
            return [
                'charged_cents' => CentCast::class,
            ];
        }
    };
}

it('reads and writes whole cents', function () {
    $model = centCastModel();
    $model->setRawAttributes(['charged_cents' => '47']);

    $this->assertSame(47, $model->charged_cents);

    $model->charged_cents = 120;
    $this->assertSame(120, $model->getAttributes()['charged_cents']);
});

it('accepts numeric strings and keeps null', function () {
    $model = centCastModel();
    $model->charged_cents = '4673';
    $this->assertSame(4_673, $model->getAttributes()['charged_cents']);

    $model->charged_cents = null;
    $this->assertNull($model->getAttributes()['charged_cents']);
});

it('formats cents for credit displays', function () {
    expect(CentCast::formatCredits(0))->toBe('0.00')
        ->and(CentCast::formatCredits(5))->toBe('0.05')
        ->and(CentCast::formatCredits(1_050))->toBe('10.50')
        ->and(CentCast::formatCredits(123_456))->toBe('1,234.56')
        ->and(CentCast::formatCredits(-47))->toBe('-0.47');
});

it('formatting never invents precision it does not have', function () {
    // A cent is the smallest unit a user can be charged, so 1 is $0.01.
    expect(CentCast::formatCredits(1))->toBe('0.01')
        ->and(CentCast::formatCredits(99))->toBe('0.99');
});
