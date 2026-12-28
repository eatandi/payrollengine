<?php

namespace Tests\Unit;

use App\Payroll\Annual;
use PHPUnit\Framework\TestCase;

final class AnnualTaxTest extends TestCase
{
    public function test_annual_income_tax_at_each_bracket_and_above(): void
    {
        foreach ([250000 => 0, 250100 => 15, 400000 => 22500, 400100 => 22520,
            800000 => 102500, 800100 => 102525, 2000000 => 402500,
            2000100 => 402530, 8000000 => 2202500, 8000100 => 2202535] as $pesos => $tax) {
            $this->assertSame($tax * 100, Annual::tax($pesos * 100));
        }
    }
}
