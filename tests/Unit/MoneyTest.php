<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testParsesDecimalStringsWithoutFloat(): void
    {
        self::assertSame(123450, Money::of('1234.5', 'thb')->minor);
        self::assertSame('THB', Money::of('1', 'thb')->currency);
        self::assertSame('0.10', Money::of('0.1', 'THB')->toDecimal());
        self::assertSame('-0.05', Money::of('-0.05', 'THB')->toDecimal());
        self::assertSame('500.00', Money::of(500, 'THB')->toDecimal());
    }

    /** @return iterable<array{string}> */
    public static function invalidAmounts(): iterable
    {
        yield ['1.234'];
        yield ['1e3'];
        yield ['abc'];
        yield [''];
        yield ['1,000.00'];
        yield ['0x10'];
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidAmounts(string $amount): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::of($amount, 'THB');
    }

    public function testRejectsInvalidCurrency(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::of('1.00', 'BAHT');
    }

    public function testArithmeticAndCurrencyGuard(): void
    {
        $a = Money::of('10.10', 'THB');
        self::assertSame('30.30', $a->add(Money::of('20.20', 'THB'))->toDecimal());
        self::assertSame('-10.10', Money::zero('THB')->subtract($a)->toDecimal());

        $this->expectException(\DomainException::class);
        $a->add(Money::of('1.00', 'USD'));
    }

    public function testPercentageRoundsHalfUp(): void
    {
        self::assertSame('33.33', Money::of('99.99', 'THB')->percentage('33.333')->toDecimal());
        self::assertSame('0.01', Money::of('0.05', 'THB')->percentage('10')->toDecimal()); // 0.005 -> 0.01
        self::assertSame('100.00', Money::of('100.00', 'THB')->percentage('100')->toDecimal());
        self::assertSame('12.35', Money::of('98.80', 'THB')->percentage('12.5')->toDecimal());
    }

    public function testPercentageAbove100Rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::of('10.00', 'THB')->percentage('100.01');
    }

    public function testComparison(): void
    {
        $a = Money::of('5.00', 'THB');
        $b = Money::of('7.00', 'THB');
        self::assertSame($a, $a->min($b));
        self::assertSame(-1, $a->compare($b));
        self::assertTrue($a->equals(Money::of('5', 'THB')));
        self::assertTrue(Money::zero('THB')->isZero());
    }
}
