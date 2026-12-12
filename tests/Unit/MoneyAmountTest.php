<?php

namespace Tests\Unit;

use App\Support\MoneyAmount;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyAmountTest extends TestCase
{
    #[DataProvider('validMoneyAmounts')]
    public function test_money_is_converted_to_integer_minor_units(string $input, int $expected): void
    {
        $this->assertSame($expected, MoneyAmount::toMinorUnits($input));
    }

    public static function validMoneyAmounts(): array
    {
        return [
            'whole amount' => ['1', 100],
            'one kobo' => ['0.01', 1],
            'single decimal' => ['1.5', 150],
            'zero amount' => ['0.00', 0],
            'maximum supported input' => ['999999999999.99', 99999999999999],
        ];
    }

    #[DataProvider('invalidMoneyAmounts')]
    public function test_invalid_money_formats_are_rejected(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyAmount::toMinorUnits($input);
    }

    public static function invalidMoneyAmounts(): array
    {
        return [
            'negative' => ['-1.00'],
            'three decimal places' => ['1.001'],
            'comma separator' => ['1,000.00'],
            'scientific notation' => ['1e3'],
            'leading decimal point' => ['.50'],
            'trailing decimal point' => ['1.'],
            'whitespace' => [' 1.00'],
        ];
    }

    public function test_percentages_use_integer_basis_points(): void
    {
        $this->assertSame(1250, MoneyAmount::toBasisPoints('12.50'));
        $this->assertSame(1, MoneyAmount::toBasisPoints('0.01'));
        $this->assertSame(10000, MoneyAmount::toBasisPoints('100.00'));
        $this->assertSame('12.50', MoneyAmount::formatBasisPoints(1250));
    }

    public function test_minor_units_are_formatted_without_floating_point_arithmetic(): void
    {
        $this->assertSame('0.01', MoneyAmount::formatMinorUnits(1));
        $this->assertSame('150.00', MoneyAmount::formatMinorUnits(15000));
        $this->assertSame('999999999999.99', MoneyAmount::formatMinorUnits(99999999999999));
    }
}
