<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Service\Buyer;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;

/**
 * Real MySQL schema + the real service graph with a frozen clock. Payments are inserted as rows, standing in for
 * the Phase 4 gateways and payment-officer approval that will create them.
 */
abstract class BillingTestCase extends DatabaseTestCase
{
    protected const START = '2026-12-10 08:00:00';

    protected FrozenClock $clock;
    protected ServiceFactory $services;
    private static int $userSeq = 0;
    private static int $paySeq = 0;

    protected function setUp(): void
    {
        $this->clock    = new FrozenClock(self::START);
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3));
    }

    protected static function user(string $name = 'Member'): int
    {
        $n = ++self::$userSeq;

        return self::insert('#__users', ['name' => $name . ' ' . $n, 'username' => 'u' . $n . '_' . bin2hex(random_bytes(3)), 'email' => 'u' . $n . '@example.test']);
    }

    /** @param array<string, scalar|null> $overrides */
    protected static function plan(array $overrides = []): int
    {
        static $n = 0;
        $n++;

        return self::insert('#__jsm_plans', $overrides + [
            'title' => 'Plan ' . $n, 'alias' => 'plan-' . $n . '-' . bin2hex(random_bytes(3)), 'plan_type' => 'monthly',
            'price' => '300.00', 'currency' => 'THB', 'interval_unit' => 'month', 'interval_count' => 1, 'duration_days' => null,
            'trial_days' => 0, 'is_lifetime' => 0, 'grace_days' => null, 'allow_auto_renew' => 1, 'state' => 1, 'access' => 1,
            'language' => '*', 'created' => self::START, 'modified' => self::START,
        ]);
    }

    protected static function buyer(int $userId): Buyer
    {
        return new Buyer($userId, [1, 2], null, '203.0.113.9');
    }

    protected function order(int $id): object
    {
        return $this->services->orders()->get($id);
    }

    protected function sub(int $id): object
    {
        return $this->services->subscriptions()->get($id);
    }

    /** Inserts a payment for the order (default: succeeded for the exact total) and returns its id. */
    protected function payment(int $orderId, string $status = 'succeeded', ?string $amount = null, ?string $currency = null): int
    {
        $order  = $this->order($orderId);
        $method = (int) self::$db->setQuery("SELECT id FROM jt_jsm_payment_methods WHERE plugin = 'test'")->loadResult();

        if (!$method) {
            $method = self::insert('#__jsm_payment_methods', ['plugin' => 'test', 'title' => 'Test', 'state' => 1, 'created' => self::START, 'modified' => self::START]);
        }

        $n   = ++self::$paySeq;
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        return self::insert('#__jsm_payments', [
            'payment_number' => 'PAY-' . $n . '-' . bin2hex(random_bytes(3)), 'order_id' => $orderId, 'user_id' => (int) $order->user_id,
            'payment_method_id' => $method, 'provider' => 'test', 'provider_reference' => 'ref-' . $n . '-' . bin2hex(random_bytes(4)),
            'idempotency_key' => bin2hex(random_bytes(16)), 'amount' => $amount ?? (string) $order->total,
            'currency' => $currency ?? (string) $order->currency, 'status' => $status,
            'paid_at' => $status === 'succeeded' ? $now : null, 'created' => $now, 'modified' => $now,
        ]);
    }

    /** Pays an order with a verified payment and runs fulfilment. */
    protected function pay(int $orderId): int
    {
        $paymentId = $this->payment($orderId);
        self::assertTrue($this->services->fulfilment()->onPaymentSucceeded($paymentId, 'provider', null));

        return $paymentId;
    }

    /** @return list<string> history actions of a subscription, oldest first */
    protected static function actions(int $subId): array
    {
        return self::$db->setQuery('SELECT action FROM jt_jsm_subscription_history WHERE subscription_id = ' . $subId . ' ORDER BY id')->loadColumn();
    }

    protected static function value(string $sql): mixed
    {
        return self::$db->setQuery($sql)->loadResult();
    }
}
