<?php

declare(strict_types=1);

namespace Jsm\Tests\Unit;

use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\PaymentStatus;
use Jsm\Component\Jsm\Administrator\Domain\PlanType;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use PHPUnit\Framework\TestCase;

final class StatusTransitionTest extends TestCase
{
    public function testOnlyActiveAndGraceAreEntitled(): void
    {
        foreach (SubscriptionStatus::cases() as $status) {
            self::assertSame(
                \in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Grace], true),
                $status->isEntitled(),
                $status->value
            );
        }
    }

    public function testSubscriptionCannotBeActivatedTwiceOrRevived(): void
    {
        self::assertFalse(SubscriptionStatus::Active->canTransitionTo(SubscriptionStatus::Active));
        self::assertFalse(SubscriptionStatus::Cancelled->canTransitionTo(SubscriptionStatus::Active));
        self::assertFalse(SubscriptionStatus::Failed->canTransitionTo(SubscriptionStatus::Active));
        self::assertTrue(SubscriptionStatus::Pending->canTransitionTo(SubscriptionStatus::Active));
        self::assertTrue(SubscriptionStatus::Expired->canTransitionTo(SubscriptionStatus::Active));
        self::assertTrue(SubscriptionStatus::Cancelled->isTerminal());
    }

    public function testPendingSubscriptionCannotSkipToGraceOrExpired(): void
    {
        self::assertFalse(SubscriptionStatus::Pending->canTransitionTo(SubscriptionStatus::Grace));
        self::assertFalse(SubscriptionStatus::Pending->canTransitionTo(SubscriptionStatus::Expired));
    }

    public function testPaymentCannotSucceedFromTerminalOrRejected(): void
    {
        foreach ([PaymentStatus::Rejected, PaymentStatus::Failed, PaymentStatus::Expired, PaymentStatus::Cancelled, PaymentStatus::Refunded] as $s) {
            self::assertFalse($s->canTransitionTo(PaymentStatus::Succeeded), $s->value);
        }

        self::assertFalse(PaymentStatus::Succeeded->canTransitionTo(PaymentStatus::Succeeded), 'no double success');
        self::assertTrue(PaymentStatus::PendingVerification->canTransitionTo(PaymentStatus::Succeeded));
        self::assertTrue(PaymentStatus::PendingVerification->canTransitionTo(PaymentStatus::Rejected));
    }

    public function testRevenueRecognition(): void
    {
        $recognised = array_filter(PaymentStatus::cases(), static fn ($s) => $s->isRevenueRecognised());
        self::assertSame([PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded], array_values($recognised));
        self::assertSame(['succeeded', 'partially_refunded'], PaymentStatus::revenueValues());
    }

    public function testOrderPaidOnlyFromPending(): void
    {
        foreach (OrderStatus::cases() as $s) {
            self::assertSame($s === OrderStatus::Pending, $s->canTransitionTo(OrderStatus::Paid), $s->value);
        }
    }

    public function testPlanTypeIntervals(): void
    {
        self::assertSame(['unit' => 'month', 'count' => 3], PlanType::Quarterly->presetInterval());
        self::assertSame(['unit' => 'year', 'count' => 1], PlanType::Annual->presetInterval());
        self::assertNull(PlanType::Lifetime->presetInterval());
        self::assertFalse(PlanType::OneTime->isRecurring());
        self::assertTrue(PlanType::Custom->isRecurring());
    }
}
