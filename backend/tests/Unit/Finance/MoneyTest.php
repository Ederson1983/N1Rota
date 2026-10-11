<?php

namespace Tests\Unit\Finance;

use App\Domain\Finance\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function test_addition_is_exact(): void
    {
        $this->assertSame('0.30', Money::add('0.10', '0.20'));
        $this->assertSame('200.00', Money::add('187.35', '12.65'));
    }

    public function test_addition_without_values_is_zero(): void
    {
        $this->assertSame('0.00', Money::add());
    }

    public function test_normalization_from_database_values(): void
    {
        $this->assertSame('0.00', Money::normalize(null));
        $this->assertSame('12.50', Money::normalize('12.5'));
        $this->assertSame('150.750', Money::normalize('150.75', 3));
        $this->assertSame('7.00', Money::normalize(7));
    }
}
