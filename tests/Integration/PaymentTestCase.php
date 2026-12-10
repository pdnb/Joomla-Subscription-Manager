<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Plugin\JsmPayment\Bank\Gateway\BankTransferGateway;
use Jsm\Plugin\JsmPayment\PromptPay\Gateway\PromptPayGateway;
use Jsm\Tests\Support\FakeHostedGateway;

/**
 * Real schema and services with the real bank / PromptPay gateways and a scripted hosted gateway. Slips go to a
 * temporary private directory.
 */
abstract class PaymentTestCase extends BillingTestCase
{
    protected FakeHostedGateway $hosted;
    protected string $storage;

    protected function setUp(): void
    {
        $this->clock   = new FrozenClock(self::START);
        $this->hosted  = new FakeHostedGateway();
        $this->storage = sys_get_temp_dir() . '/jsm-slips-' . bin2hex(random_bytes(4));
        $registry      = new GatewayRegistry([
            new BankTransferGateway(['bank_name' => 'Test Bank', 'account_name' => 'JSM Co.', 'account_number' => '123-4-56789-0', 'transfer_hours' => 48]),
            new PromptPayGateway(['proxy_type' => 'mobile', 'proxy_id' => '0801234567', 'account_name' => 'JSM Co.', 'qr_expiry_minutes' => 30]),
            $this->hosted,
        ]);
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings('THB', 3, 72, 'JSM', 7, 3, $this->storage, 1024), $registry);

        self::$db->setQuery("UPDATE jt_jsm_payment_methods SET state = 1 WHERE plugin IN ('bank', 'promptpay', 'gateway')")->execute();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storage)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }

            rmdir($this->storage);
        }
    }

    /**
     * A pending order of a fresh member.
     *
     * @return array{0: int, 1: int} [userId, orderId]
     */
    protected function pendingOrder(string $price = '300.00'): array
    {
        $uid = self::user();

        return [$uid, $this->services->checkout()->placeOrder(self::buyer($uid), self::plan(['price' => $price]), '', false)];
    }

    /** @return array{payment: object, instruction: ?\Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction} */
    protected function startPayment(int $orderId, int $userId, string $plugin): array
    {
        return $this->services->payments()->start($orderId, $userId, $plugin, static fn (string $n): array => ['https://site.test/ok/' . $n, 'https://site.test/cancel/' . $n]);
    }

    /** A temporary PNG standing in for an uploaded slip. */
    protected static function png(string $seed = 'a'): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'slip');
        $img  = imagecreatetruecolor(4, 4);
        imagecolorallocate($img, \ord($seed[0]), 10, 10);
        imagestring($img, 1, 0, 0, $seed, 0xFFFFFF);
        imagepng($img, $path);

        return $path;
    }

    /** @return list<string> audit actions recorded for a payment, oldest first */
    protected static function audits(int $paymentId): array
    {
        return self::$db->setQuery("SELECT action FROM jt_jsm_audit_logs WHERE entity_type = 'payment' AND entity_id = " . $paymentId . ' ORDER BY id')->loadColumn();
    }
}
