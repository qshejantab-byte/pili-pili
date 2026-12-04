<?php

namespace Tests\Unit;

use App\Support\Qty;
use App\Support\StockUnits;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Phase 8: units and exact quantity arithmetic (no floating point anywhere). */
class QtyTest extends TestCase
{
    public function test_quantities_convert_exactly_between_compatible_units(): void
    {
        $this->assertSame(1_000_000, Qty::parse('1', 'kg'), '1 kg = 1 000 g = 1 000 000 thousandths of a gram');
        $this->assertSame(Qty::parse('1000', 'g'), Qty::parse('1', 'kg'));
        $this->assertSame(Qty::parse('1000', 'ml'), Qty::parse('1', 'l'));
        $this->assertSame(Qty::parse('2.5', 'kg'), Qty::parse('2,5', 'kg'), 'a French decimal comma is accepted');
        $this->assertSame('1.25', Qty::format(Qty::parse('1250', 'g'), 'kg'));
        $this->assertSame('0.005', Qty::format(Qty::parse('5', 'g'), 'kg'));
        $this->assertSame('-0.4', Qty::format(-Qty::parse('400', 'g'), 'kg'));
        $this->assertSame('12', Qty::format(Qty::parse('12', 'bottle'), 'bottle'));
    }

    public function test_decimal_sums_are_exact(): void
    {
        $this->assertNotSame(0.3, 0.1 + 0.2, 'floating point would be wrong here');
        $this->assertSame(Qty::parse('0.3', 'kg'), Qty::parse('0.1', 'kg') + Qty::parse('0.2', 'kg'));
        $this->assertSame('1500.000', Qty::toDb(Qty::parse('1.5', 'kg')));
        $this->assertSame(1_500_000, Qty::fromDb('1500.000'));
        $this->assertSame(-400_000, Qty::fromDb('-400.000'));
        $this->assertSame(500, Qty::fromDb('0.500'));
    }

    public function test_incompatible_units_never_convert(): void
    {
        $this->assertTrue(StockUnits::canConvert('kg', 'g'));
        $this->assertTrue(StockUnits::canConvert('ml', 'l'));
        $this->assertFalse(StockUnits::canConvert('kg', 'l'));
        $this->assertFalse(StockUnits::canConvert('bottle', 'pcs'), 'a bottle is not a piece');
        $this->assertFalse(StockUnits::canConvert('kg', 'crate'));
        $this->assertSame(['g', 'kg'], StockUnits::compatible('kg'));
        $this->assertSame(['portion'], StockUnits::compatible('portion'));
    }

    public function test_bad_or_too_precise_input_is_refused(): void
    {
        foreach (['', 'abc', '1.2.3', '1e3', '12345678901'] as $bad) {
            try {
                Qty::parse($bad, 'kg');
                $this->fail("accepted [{$bad}]");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('not_a_quantity', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('too_precise');
        Qty::parse('0.0001', 'g'); // finer than a thousandth of a gram
    }
}
