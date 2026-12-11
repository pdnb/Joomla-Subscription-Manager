<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Service\CheckoutService;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;

final class SubscriptionLifecycleTest extends BillingTestCase
{
    /** @return array{int, int} [user id, subscription id] of a paid, active subscription */
    private function subscribed(int $planId, bool $autoRenew = false): array
    {
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $planId, '', $autoRenew);
        $this->pay($orderId);

        return [$uid, (int) $this->order($orderId)->subscription_id];
    }

    public function testEarlyRenewalStacksOnTheCurrentPeriod(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan());

        $this->clock->advance('+20 days');
        $orderId = $this->services->checkout()->renew(self::buyer($uid), $subId);
        self::assertSame($orderId, $this->services->checkout()->renew(self::buyer($uid), $subId), 'one open renewal order');
        self::assertSame(['renewal', 'pending'], [$this->order($orderId)->order_type, $this->order($orderId)->status]);
        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->end_date, 'nothing changes before payment');

        $this->pay($orderId);
        $sub = $this->sub($subId);

        self::assertSame(['active', '2027-02-10 08:00:00', '1'], [$sub->status, $sub->end_date, (string) $sub->renewal_count]);
        self::assertSame(['create', 'activate', 'renew'], self::actions($subId));
    }

    public function testRenewalKeepsTheBillingDayAfterAShortMonth(): void
    {
        $this->clock->advance('+52 days'); // 2027-01-31 08:00
        [$uid, $subId] = $this->subscribed(self::plan());
        self::assertSame('2027-02-28 08:00:00', $this->sub($subId)->end_date);

        $this->pay($this->services->checkout()->renew(self::buyer($uid), $subId));
        self::assertSame('2027-03-31 08:00:00', $this->sub($subId)->end_date, 'back on the 31st, not drifting to the 28th');
    }

    public function testOneTimePlanRenewsByItsDuration(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan(['plan_type' => 'one_time', 'interval_unit' => null, 'duration_days' => 30, 'price' => '500.00']));
        self::assertSame('2027-01-09 08:00:00', $this->sub($subId)->end_date);

        $this->pay($this->services->checkout()->renew(self::buyer($uid), $subId));
        self::assertSame('2027-02-08 08:00:00', $this->sub($subId)->end_date);
    }

    public function testGracePeriodThenExpiryAndRenewalFromEachState(): void
    {
        [$uidA, $a] = $this->subscribed(self::plan());
        [$uidB, $b] = $this->subscribed(self::plan());
        [, $c]      = $this->subscribed(self::plan(['grace_days' => 0]));

        $this->clock->advance('+32 days'); // 2027-01-11 08:00, one day past the end
        $this->services->subscriptions()->processLifecycle(3);

        self::assertSame(['grace', '2027-01-13 08:00:00'], [$this->sub($a)->status, $this->sub($a)->grace_end]);
        self::assertSame('expired', $this->sub($c)->status, 'a plan with 0 grace days expires at once');

        // Paying during grace continues from the old end date: no gap and no lost days.
        $this->pay($this->services->checkout()->renew(self::buyer($uidA), $a));
        self::assertSame(['active', '2027-02-10 08:00:00', null], [$this->sub($a)->status, $this->sub($a)->end_date, $this->sub($a)->grace_end]);

        $this->clock->advance('+3 days'); // past B's grace end
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('expired', $this->sub($b)->status);
        self::assertSame(['create', 'activate', 'grace', 'expire'], self::actions($b));

        // Paying after expiry starts a new period now.
        $this->clock->advance('+6 days'); // 2027-01-20 08:00
        $this->pay($this->services->checkout()->renew(self::buyer($uidB), $b));
        self::assertSame(['active', '2027-02-20 08:00:00'], [$this->sub($b)->status, $this->sub($b)->end_date]);

        $before = self::actions($a);
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame($before, self::actions($a), 'lifecycle processing is idempotent');
    }

    public function testCancelAtPeriodEndKeepsAccessUntilTheEnd(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan(), true);
        self::assertSame('active', $this->sub($subId)->auto_renew_status);

        $this->services->subscriptions()->cancelAtPeriodEnd($subId, $uid);
        $sub = $this->sub($subId);
        self::assertSame(['active', '1', 'cancelled', null], [$sub->status, (string) $sub->cancel_at_period_end, $sub->auto_renew_status, $sub->next_billing_at]);

        $this->services->subscriptions()->undoCancel($subId, $uid);
        self::assertSame('0', (string) $this->sub($subId)->cancel_at_period_end);
        $this->services->subscriptions()->cancelAtPeriodEnd($subId, $uid);

        $this->clock->advance('+15 days');
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('active', $this->sub($subId)->status, 'still paid up');

        $this->clock->advance('+17 days');
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('cancelled', $this->sub($subId)->status, 'no grace after a cancellation');

        try {
            $this->services->subscriptions()->cancelAtPeriodEnd($subId, self::user());
            self::fail('Other members cannot cancel it');
        } catch (NotFoundException) {
        }
    }

    public function testUpgradeChargesTheDifferenceAndStartsANewPeriodOnPayment(): void
    {
        $monthly       = self::plan(['price' => '300.00']);
        $annual        = self::plan(['plan_type' => 'annual', 'interval_unit' => 'year', 'price' => '3000.00']);
        [$uid, $subId] = $this->subscribed($monthly);

        $this->clock->advance('+10 days'); // 21 of 31 days unused
        $preview = $this->services->checkout()->previewPlanChange(self::buyer($uid), $subId, $annual);
        self::assertSame([CheckoutService::UPGRADE, '203.22', '2796.78'], [$preview['direction'], $preview['credit']->toDecimal(), $preview['total']->toDecimal()]);

        $change = $this->services->checkout()->changePlan(self::buyer($uid), $subId, $annual);
        self::assertSame(CheckoutService::UPGRADE, $change['direction']);
        $order = $this->order((int) $change['order_id']);
        self::assertSame(['upgrade', '3000.00', '203.22', '2796.78'], [$order->order_type, $order->subtotal, $order->discount_total, $order->total]);
        self::assertSame((string) $monthly, (string) $this->sub($subId)->plan_id, 'unchanged until paid');

        $this->pay((int) $change['order_id']);
        $sub = $this->sub($subId);
        self::assertSame([(string) $annual, '2026-12-20 08:00:00', '2027-12-20 08:00:00'], [(string) $sub->plan_id, $sub->start_date, $sub->end_date]);

        $history = self::$db->setQuery("SELECT from_plan_id, to_plan_id FROM jt_jsm_subscription_history WHERE action = 'upgrade' AND subscription_id = " . $subId)->loadObject();
        self::assertSame([(string) $monthly, (string) $annual], [(string) $history->from_plan_id, (string) $history->to_plan_id]);
    }

    public function testDowngradeIsScheduledForTheNextRenewal(): void
    {
        $annual        = self::plan(['plan_type' => 'annual', 'interval_unit' => 'year', 'price' => '3000.00']);
        $monthly       = self::plan(['price' => '300.00']);
        [$uid, $subId] = $this->subscribed($annual);

        $this->clock->advance('+1 day');
        $change = $this->services->checkout()->changePlan(self::buyer($uid), $subId, $monthly);
        self::assertSame(['direction' => CheckoutService::DOWNGRADE, 'order_id' => null], $change);
        self::assertSame([(string) $annual, (string) $monthly], [(string) $this->sub($subId)->plan_id, (string) $this->sub($subId)->pending_plan_id]);

        $orderId = $this->services->checkout()->renew(self::buyer($uid), $subId);
        self::assertSame(['downgrade', '300.00'], [$this->order($orderId)->order_type, $this->order($orderId)->total]);

        $this->pay($orderId);
        $sub = $this->sub($subId);
        self::assertSame([(string) $monthly, null, '2027-12-10 08:00:00', '2028-01-10 08:00:00'], [(string) $sub->plan_id, $sub->pending_plan_id, $sub->start_date, $sub->end_date]);
        self::assertSame(['create', 'activate', 'change_scheduled', 'downgrade'], self::actions($subId));
    }

    public function testWithdrawnPlanChangeAndChangeGuards(): void
    {
        $annual        = self::plan(['plan_type' => 'annual', 'interval_unit' => 'year', 'price' => '3000.00']);
        $monthly       = self::plan(['price' => '300.00']);
        $usd           = self::plan(['price' => '10.00', 'currency' => 'USD']);
        [$uid, $subId] = $this->subscribed($annual);

        $this->services->checkout()->changePlan(self::buyer($uid), $subId, $monthly);
        $renewal = $this->services->checkout()->renew(self::buyer($uid), $subId);
        $this->services->subscriptions()->clearScheduledChange($subId, $uid);

        self::assertNull($this->sub($subId)->pending_plan_id);
        self::assertSame('cancelled', $this->order($renewal)->status, 'the downgrade order is withdrawn with the change');

        foreach ([[$annual, 'COM_JSM_ERROR_PLAN_CHANGE_SAME'], [$usd, 'COM_JSM_ERROR_PLAN_CHANGE_CURRENCY']] as [$target, $key]) {
            try {
                $this->services->checkout()->changePlan(self::buyer($uid), $subId, $target);
                self::fail('Change to plan ' . $target . ' must be refused');
            } catch (ValidationException $e) {
                self::assertSame(['plan_id' => $key], $e->errors);
            }
        }
    }

    public function testAutoRenewalIssuesOneOrderAndGivesUpAfterRepeatedFailures(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan(), true);
        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->next_billing_at);

        $open = fn (): int => (int) self::value("SELECT COUNT(*) FROM jt_jsm_orders WHERE status = 'pending' AND order_type = 'renewal' AND subscription_id = " . $subId);

        $this->clock->advance('+20 days'); // 11 days before billing, outside the 7-day lead
        $this->services->maintenance()->run();
        self::assertSame(0, $open());

        $this->clock->advance('+5 days');
        $result = $this->services->maintenance()->run();
        self::assertGreaterThanOrEqual(1, $result['renewals_issued']);
        self::assertSame(1, $open());

        $this->services->maintenance()->run();
        self::assertSame(1, $open(), 'the workflow never issues a second open renewal order');
        self::assertSame('2027-01-10 08:00:00', $this->sub($subId)->end_date, 'an issued order extends nothing');

        for ($i = 1; $i <= 3; $i++) {
            $this->services->subscriptions()->recordRenewalFailure($subId, 3, 'card declined');
        }

        $sub = $this->sub($subId);
        self::assertSame(['3', 'failed', null], [(string) $sub->renewal_attempts, $sub->auto_renew_status, $sub->next_billing_at]);

        // Turning it back on resets the counter; paying the open order renews and clears failures.
        $this->services->subscriptions()->setAutoRenew($subId, $uid, true);
        self::assertSame(['active', '0'], [$this->sub($subId)->auto_renew_status, (string) $this->sub($subId)->renewal_attempts]);
    }

    public function testAutoRenewOnlyWhereThePlanAllowsIt(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan(['allow_auto_renew' => 0]), true);
        self::assertSame('off', $this->sub($subId)->auto_renew_status, 'the checkout preference is ignored');

        try {
            $this->services->subscriptions()->setAutoRenew($subId, $uid, true);
            self::fail('Plan does not allow auto-renewal');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_SUBSCRIPTION_AUTORENEW_UNAVAILABLE', $e->getMessage());
        }
    }

    public function testAdminActionsWithStaleScreenProtection(): void
    {
        [$uid, $subId] = $this->subscribed(self::plan());
        $version       = (int) $this->sub($subId)->version;

        $this->services->subscriptions()->suspend($subId, 'fraud review', 9, $version);
        self::assertSame('suspended', $this->sub($subId)->status);
        self::assertFalse((bool) (new \Jsm\Component\Jsm\Administrator\Service\MemberPortalService(self::$db))->getOverview($uid)['entitled']);

        try {
            $this->services->subscriptions()->resume($subId, 9, $version);
            self::fail('A stale version must be refused');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_SUBSCRIPTION_STALE', $e->getMessage());
        }

        $this->services->subscriptions()->resume($subId, 9, null);
        self::assertSame('active', $this->sub($subId)->status);

        $renewal = $this->services->checkout()->renew(self::buyer($uid), $subId);

        try {
            $this->services->subscriptions()->cancelNow($subId, '   ', 9, null);
            self::fail('A reason is required');
        } catch (ValidationException) {
        }

        $this->services->subscriptions()->cancelNow($subId, 'requested by phone', 9, null);
        self::assertSame(['cancelled', 'cancelled'], [$this->sub($subId)->status, $this->order($renewal)->status]);

        try {
            $this->services->fulfilment()->onPaymentSucceeded($this->payment($renewal), 'provider', null);
            self::fail('A cancelled subscription is never revived by a late payment');
        } catch (StateConflictException) {
        }

        self::assertSame('cancelled', $this->sub($subId)->status);
        self::assertSame(1, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'subscription.cancel' AND actor_id = 9 AND entity_id = " . $subId));
    }

    public function testFreeTrialConvertsThroughTheRenewalWorkflow(): void
    {
        $plan    = self::plan(['trial_days' => 7, 'price' => '300.00']);
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', true);
        $subId   = (int) $this->order($orderId)->subscription_id;

        $this->clock->advance('+1 day'); // trial ends in 6 days: within the lead time
        $this->services->maintenance()->run();
        $renewal = (int) self::value("SELECT id FROM jt_jsm_orders WHERE status = 'pending' AND subscription_id = " . $subId);
        self::assertSame('300.00', $this->order($renewal)->total, 'full price after the trial');

        $this->pay($renewal);
        self::assertSame('2027-01-17 08:00:00', $this->sub($subId)->end_date, 'first paid month follows the trial');
    }
    public function testMemberActionsAreScopedToTheOwner(): void
    {
        $owner  = self::user();
        $other  = self::user();
        $target = self::plan(['title' => 'Scoped target', 'price' => '900.00']);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($owner), self::plan(), '', true);
        $this->pay($orderId);
        $subId  = (int) $this->order($orderId)->subscription_id;
        $before = $this->sub($subId);
        $subs   = $this->services->subscriptions();
        $co     = $this->services->checkout();
        $buyer  = self::buyer($other);

        $calls = [
            'renew'        => fn () => $co->renew($buyer, $subId),
            'cancel'       => fn () => $subs->cancelAtPeriodEnd($subId, $other),
            'undo'         => fn () => $subs->undoCancel($subId, $other),
            'autorenew'    => fn () => $subs->setAutoRenew($subId, $other, false),
            'preview'      => fn () => $co->previewPlanChange($buyer, $subId, $target),
            'change'       => fn () => $co->changePlan($buyer, $subId, $target),
            'clear change' => fn () => $subs->clearScheduledChange($subId, $other),
            'read'         => fn () => $subs->getForUser($subId, $other),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail($name . ': another member must not act on the subscription');
            } catch (NotFoundException) {
            }
        }

        $after = $this->sub($subId);
        self::assertSame((int) $before->version, (int) $after->version, 'nothing changed');
        self::assertSame($before->auto_renew_status, $after->auto_renew_status);
        self::assertSame([], $this->services->orders()->openForSubscription($subId));
    }

    /** Rebuilds the services with a Bangkok site zone and the clock at $now. */
    private function bangkokAt(string $now): void
    {
        $this->clock    = new FrozenClock($now);
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3, siteTimezone: 'Asia/Bangkok'));
    }

    /** @param array<string, scalar|null> $overrides */
    private static function fixedPlan(array $overrides = []): int
    {
        return self::plan($overrides + ['plan_type' => 'annual', 'interval_unit' => 'year', 'interval_count' => 1, 'price' => '1200.00', 'fixed_end_month' => 12, 'fixed_end_day' => 31]);
    }

    public function testFixedEndPlanEndsOnTheNextDateAndRenewsByWholeYears(): void
    {
        $this->bangkokAt('2026-11-15 03:00:00');
        $planId  = self::fixedPlan();
        $uid     = self::user();
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $planId, '', false);

        $item = self::$db->setQuery('SELECT fixed_end_month, fixed_end_day FROM jt_jsm_order_items WHERE order_id = ' . $orderId)->loadObject();
        self::assertSame(['12', '31'], [(string) $item->fixed_end_month, (string) $item->fixed_end_day], 'order item snapshot');

        $this->pay($orderId);
        $subId = (int) $this->order($orderId)->subscription_id;
        self::assertSame('2026-12-31 16:59:59', $this->sub($subId)->end_date);

        $this->pay($this->services->checkout()->renew(self::buyer($uid), $subId));
        self::assertSame('2027-12-31 16:59:59', $this->sub($subId)->end_date, 'renewal while active adds one year');

        // Let it lapse, then renew late: the J3 rule applies again from the payment date.
        $this->bangkokAt('2028-03-01 03:00:00');
        $this->services->subscriptions()->processLifecycle(3);
        $this->services->subscriptions()->processLifecycle(3);
        self::assertSame('expired', $this->sub($subId)->status);

        $this->pay($this->services->checkout()->renew(self::buyer($uid), $subId));
        self::assertSame('2028-12-31 16:59:59', $this->sub($subId)->end_date);
    }

    public function testEditingThePlanAfterOrderingKeepsTheOrderedFixedEnd(): void
    {
        $this->bangkokAt('2026-11-15 03:00:00');
        $planId  = self::fixedPlan();
        $orderId = $this->services->checkout()->placeOrder(self::buyer(self::user()), $planId, '', false);

        self::$db->setQuery('UPDATE jt_jsm_plans SET fixed_end_month = NULL, fixed_end_day = NULL WHERE id = ' . $planId)->execute();
        $this->pay($orderId);

        self::assertSame('2026-12-31 16:59:59', $this->sub((int) $this->order($orderId)->subscription_id)->end_date);
    }

    public function testQuoteShowsTheEndDateOnlyForFixedEndPlans(): void
    {
        $this->bangkokAt('2026-11-15 03:00:00');
        $buyer = self::buyer(self::user());

        $fixed = $this->services->checkout()->quote($buyer, self::fixedPlan());
        self::assertSame('2026-12-31 16:59:59', $fixed['ends_on']?->format('Y-m-d H:i:s'));

        self::assertNull($this->services->checkout()->quote($buyer, self::plan())['ends_on']);

        $trial = $this->services->checkout()->quote($buyer, self::fixedPlan(['trial_days' => 14]));
        self::assertSame('2026-11-29 03:00:00', $trial['ends_on']?->format('Y-m-d H:i:s'));
    }
}
