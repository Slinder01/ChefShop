<?php

namespace Tests\Unit;

use App\Services\Payroll;
use PHPUnit\Framework\TestCase;

class PayrollTest extends TestCase
{
    public function test_allowances_and_deductions_produce_currency_rounded_net_pay(): void
    {
        $row = Payroll::calculate((object)['id'=>'chef-1','name'=>'Nadia','base'=>14400.25],1600.30,150.25,201.39);
        self::assertSame(16150.80,$row['gross']);
        self::assertSame(15949.41,$row['net']);
    }
}
