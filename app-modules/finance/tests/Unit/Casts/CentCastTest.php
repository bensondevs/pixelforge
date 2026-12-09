<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Unit\Casts;

use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;
use PromptEdit\Finance\Casts\CentCast;

class CentCastTest extends TestCase
{
    private function model(): Model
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

    public function test_it_reads_and_writes_whole_cents(): void
    {
        $model = $this->model();
        $model->setRawAttributes(['charged_cents' => '47']);

        $this->assertSame(47, $model->charged_cents);

        $model->charged_cents = 120;
        $this->assertSame(120, $model->getAttributes()['charged_cents']);
    }

    public function test_it_accepts_numeric_strings_and_keeps_null(): void
    {
        $model = $this->model();
        $model->charged_cents = '4673';
        $this->assertSame(4_673, $model->getAttributes()['charged_cents']);

        $model->charged_cents = null;
        $this->assertNull($model->getAttributes()['charged_cents']);
    }

    public function test_it_formats_cents_for_credit_displays(): void
    {
        $this->assertSame('0.00', CentCast::formatCredits(0));
        $this->assertSame('0.05', CentCast::formatCredits(5));
        $this->assertSame('10.50', CentCast::formatCredits(1_050));
        $this->assertSame('1,234.56', CentCast::formatCredits(123_456));
        $this->assertSame('-0.47', CentCast::formatCredits(-47));
    }

    public function test_formatting_never_invents_precision_it_does_not_have(): void
    {
        // A cent is the smallest unit a user can be charged, so 1 is $0.01.
        $this->assertSame('0.01', CentCast::formatCredits(1));
        $this->assertSame('0.99', CentCast::formatCredits(99));
    }
}
