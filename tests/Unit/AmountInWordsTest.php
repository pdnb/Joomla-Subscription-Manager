<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\AmountInWords;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmountInWordsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function cases(): iterable
    {
        yield 'seventy-five' => ['75.00', 'USD', 'Seventy-Five Dollars'];
        yield 'one dollar' => ['1.00', 'USD', 'One Dollar'];
        yield 'one thirty' => ['130.00', 'USD', 'One Hundred Thirty Dollars'];
        yield 'with cents' => ['1250.50', 'USD', 'One Thousand Two Hundred Fifty Dollars and Fifty Cents'];
        yield 'one cent' => ['0.01', 'USD', 'Zero Dollars and One Cent'];
        yield 'million' => ['1000000.00', 'USD', 'One Million Dollars'];
        yield 'teen' => ['19.00', 'USD', 'Nineteen Dollars'];
        yield 'compound' => ['2001021.00', 'USD', 'Two Million One Thousand Twenty-One Dollars'];
        yield 'negative' => ['-5.00', 'USD', 'Minus Five Dollars'];
        yield 'thb whole' => ['75.00', 'THB', 'Seventy-Five THB'];
        yield 'thb fraction' => ['75.50', 'THB', 'Seventy-Five and 50/100 THB'];
        yield 'thb small fraction' => ['3.05', 'THB', 'Three and 05/100 THB'];
    }

    #[DataProvider('cases')]
    public function testSpellsAmounts(string $amount, string $currency, string $expected): void
    {
        self::assertSame($expected, AmountInWords::of(Money::of($amount, $currency)));
    }
}
