<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * Immutable monetary amount held as integer minor units. Never uses floats.
 * All supported currencies use 2 decimal places (THB, USD, EUR...).
 */
final class Money
{
    private const SCALE = 100;

    private function __construct(public readonly int $minor, public readonly string $currency)
    {
    }

    public static function ofMinor(int $minor, string $currency): self
    {
        return new self($minor, self::normaliseCurrency($currency));
    }

    /** Parses a DB DECIMAL / user string like "1234.5" or "-0.05". Rejects floats and junk. */
    public static function of(string|int $amount, string $currency): self
    {
        if (\is_int($amount)) {
            return new self($amount * self::SCALE, self::normaliseCurrency($currency));
        }

        $amount = trim($amount);

        if (!preg_match('/^(-)?(\d{1,13})(?:\.(\d{1,2}))?$/', $amount, $m)) {
            throw new \InvalidArgumentException('Invalid money amount: ' . $amount);
        }

        $minor = ((int) $m[2]) * self::SCALE + (int) str_pad($m[3] ?? '', 2, '0');

        return new self($m[1] === '-' ? -$minor : $minor, self::normaliseCurrency($currency));
    }

    public static function zero(string $currency): self
    {
        return new self(0, self::normaliseCurrency($currency));
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    /** Percentage given as decimal string (e.g. "12.5"), rounded half-up to minor units. */
    public function percentage(string $percent): self
    {
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,4}))?$/', $percent, $m)) {
            throw new \InvalidArgumentException('Invalid percentage: ' . $percent);
        }

        // percent scaled by 10^4 to stay integral
        $basisPoints = ((int) $m[1]) * 10000 + (int) str_pad($m[2] ?? '', 4, '0');

        if ($basisPoints > 1000000) {
            throw new \InvalidArgumentException('Percentage above 100');
        }

        $numerator = abs($this->minor) * $basisPoints;
        $result    = intdiv($numerator + 500000, 1000000);

        return new self($this->minor < 0 ? -$result : $result, $this->currency);
    }

    public function min(self $other): self
    {
        $this->assertSameCurrency($other);

        return $this->minor <= $other->minor ? $this : $other;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor === $other->minor;
    }

    public function compare(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->minor <=> $other->minor;
    }

    /** DECIMAL(15,2)-compatible string. */
    public function toDecimal(): string
    {
        $abs = abs($this->minor);

        return ($this->minor < 0 ? '-' : '') . intdiv($abs, self::SCALE) . '.'
            . str_pad((string) ($abs % self::SCALE), 2, '0', STR_PAD_LEFT);
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new \DomainException(sprintf('Currency mismatch: %s vs %s', $this->currency, $other->currency));
        }
    }

    private static function normaliseCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException('Invalid ISO 4217 currency code: ' . $currency);
        }

        return $currency;
    }
}
