<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** The smallest and largest donation and the preset buttons, all in one currency. */
final class DonationLimits
{
    /**
     * @param list<Money> $presets within the limits
     */
    private function __construct(public readonly Money $min, public readonly Money $max, public readonly array $presets)
    {
    }

    /**
     * @param string    $min     decimal amount
     * @param string    $max     decimal amount, raised to $min when lower
     * @param list<int> $presets whole amounts; those outside the limits are dropped
     */
    public static function of(string $min, string $max, array $presets, string $currency): self
    {
        $low  = Money::of($min, $currency);
        $high = Money::of($max, $currency);
        $high = $high->compare($low) < 0 ? $low : $high;

        $buttons = array_values(array_filter(
            array_map(static fn (int $amount): Money => Money::of($amount, $currency), $presets),
            static fn (Money $m): bool => $m->compare($low) >= 0 && $m->compare($high) <= 0
        ));

        return new self($low, $high, $buttons);
    }

    /**
     * What the donor typed or picked: digits with at most two decimals, within the limits.
     *
     * @throws ValidationException
     */
    public function parse(string $input): Money
    {
        try {
            $amount = Money::of(trim($input), $this->min->currency);
        } catch (\InvalidArgumentException) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT']);
        }

        $this->assertAmount($amount);

        return $amount;
    }

    /** @throws ValidationException */
    public function assertAmount(Money $amount): void
    {
        if ($amount->currency !== $this->min->currency) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT']);
        }

        if ($amount->compare($this->min) < 0) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_MIN']);
        }

        if ($amount->compare($this->max) > 0) {
            throw new ValidationException(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_MAX']);
        }
    }
}
