<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Jsm\Component\Jsm\Administrator\Service\DonationInput;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Jsm\Component\Jsm\Administrator\Service\ReportService;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Plugin\JsmPayment\Bank\Gateway\BankTransferGateway;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\Jwt;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\TwoCTwoPGateway;
use Jsm\Tests\Support\FakeHttpClient;
use Jsm\Tests\Support\FakeMailSender;

/**
 * Donations from the form's values to the receipt, through the real 2C2P adapter with scripted HTTP answers. The
 * site's default currency is THB throughout: donations are USD whatever it is.
 */
final class DonationTest extends PaymentTestCase
{
    private const SECRET   = 'ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789ABCDEF0123456789';
    private const MERCHANT = 'JT01';
    private const PAY_URL  = 'https://sandbox-pgw-ui.2c2p.com/payment/4.1/#/token/donate';

    private FakeHttpClient $http;
    private FakeMailSender $mailer;

    protected function setUp(): void
    {
        parent::setUp();

        self::$db->setQuery('DELETE FROM jt_jsm_receipts')->execute();
        self::$db->setQuery("UPDATE jt_jsm_sequences SET value = 0 WHERE name IN ('receipt', 'donation_receipt')")->execute();
        self::$db->setQuery("UPDATE jt_jsm_payment_methods SET state = 1 WHERE plugin = 'twoctwop'")->execute();
        $this->http   = new FakeHttpClient();
        $this->mailer = new FakeMailSender();
        $this->build();
    }

    /** @param array<string, mixed> $settings */
    private function build(array $settings = [], string $currencies = 'THB,USD'): void
    {
        $registry = new GatewayRegistry([
            new TwoCTwoPGateway(['mode' => 'sandbox', 'merchant_id' => self::MERCHANT, 'secret_key' => self::SECRET, 'currencies' => $currencies], $this->http, 'https://site.test/notify'),
            new BankTransferGateway(['bank_name' => 'Test Bank', 'account_name' => 'JSM Co.', 'account_number' => '123-4-56789-0']),
        ]);
        $settings += ['donationsEnabled' => true, 'privateStoragePath' => $this->storage, 'slipMaxKb' => 1024];
        $this->services = new ServiceFactory(self::$db, $this->clock, new Settings(...$settings), $registry, mailSource: $this->mailer);
    }

    private static function input(string $amount = '75', string $name = 'Somchai Jaidee', string $country = 'TH', string $taxId = '1-1017-00230-70-8', string $address = "99 Phutthamonthon 4 Road\n\n  Salaya,  Nakhon Pathom 73170 ", string $method = 'twoctwop'): DonationInput
    {
        return new DonationInput($amount, $name, $country, $taxId, $address, $method);
    }

    private function place(int $userId, ?DonationInput $input = null): int
    {
        return $this->services->donations()->place(self::buyer($userId), $input ?? self::input());
    }

    /** @return array<string, string> the validation errors of a refused donation */
    private function refused(DonationInput $input): array
    {
        $before = (int) self::value('SELECT COUNT(*) FROM jt_jsm_orders');

        try {
            $this->place(self::user(), $input);
            self::fail('the donation should have been refused');
        } catch (ValidationException $e) {
            self::assertSame($before, (int) self::value('SELECT COUNT(*) FROM jt_jsm_orders'), 'no order for a refused donation');

            return $e->errors;
        }
    }

    private function donation(int $orderId): object
    {
        return $this->services->donations()->forOrder($orderId) ?? throw new \LogicException('no donation');
    }

    /** @return array{payment: object, invoice: string} */
    private function start(int $orderId, int $userId): array
    {
        $this->http->respond(200, $this->signed(['webPaymentUrl' => self::PAY_URL, 'paymentToken' => 'donate', 'respCode' => '0000', 'respDesc' => 'Success']));
        $payment = $this->startPayment($orderId, $userId, 'twoctwop')['payment'];

        return ['payment' => $payment, 'invoice' => TwoCTwoPGateway::invoiceNo((string) $payment->payment_number)];
    }

    /** Pays a placed donation through a signed 2C2P notification. */
    private function payThrough2c2p(int $orderId, int $userId, float $amount): int
    {
        $started = $this->start($orderId, $userId);
        $this->http->respond(200, $this->signed(['merchantID' => self::MERCHANT, 'invoiceNo' => $started['invoice'], 'amount' => $amount, 'currencyCode' => 'USD', 'tranRef' => 'TR' . $orderId, 'respCode' => '0000', 'respDesc' => 'x']));
        $result = $this->services->webhooks()->receive('twoctwop', $this->notification($started['invoice'], $amount));
        self::assertSame([200, 'processed'], [$result['status'], $result['message']]);

        return (int) $started['payment']->id;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function signed(array $payload): array
    {
        return ['payload' => Jwt::encode($payload, self::SECRET)];
    }

    private function notification(string $invoice, float $amount): WebhookRequest
    {
        $payload = ['merchantID' => self::MERCHANT, 'invoiceNo' => $invoice, 'respCode' => '0000', 'tranRef' => 'TR', 'amount' => $amount];

        return new WebhookRequest(json_encode($this->signed($payload), JSON_THROW_ON_ERROR), ['content-type' => 'application/json'], $this->clock->now());
    }

    private static function pdfText(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);

        return implode('', array_map(static fn (string $s): string => (string) @gzuncompress($s), $m[1]));
    }

    public function testDonationIsPaidOnceAndGetsItsOwnReceiptSeries(): void
    {
        $uid     = self::user();
        $orderId = $this->place($uid);
        $order   = $this->order($orderId);

        self::assertSame(['donation', 'pending', '75.00', 'USD', null, null], [$order->order_type, $order->status, $order->total, $order->currency, $order->member_id, $order->subscription_id]);
        self::assertNull($this->services->orders()->itemOrNull($orderId));
        $donation = $this->donation($orderId);
        self::assertSame(
            ['Somchai Jaidee', 'TH', '1101700230708', "99 Phutthamonthon 4 Road\nSalaya, Nakhon Pathom 73170", null],
            [$donation->donor_name, $donation->donor_country, $donation->tax_id, $donation->address, $donation->payment_id]
        );

        $paymentId = $this->payThrough2c2p($orderId, $uid, 75.0);
        $sent      = Jwt::decode((string) json_decode((string) $this->http->requests[0]['body'], true)['payload'], self::SECRET);

        self::assertSame(['USD', 'Donation'], [$sent['currencyCode'], $sent['description']]);
        self::assertSame(['paid', 'USD'], [$this->order($orderId)->status, $this->services->payments()->get($paymentId)->currency]);
        self::assertSame($paymentId, (int) $this->donation($orderId)->payment_id);

        $receipt = self::$db->setQuery('SELECT * FROM jt_jsm_receipts WHERE payment_id = ' . $paymentId)->loadObject();
        self::assertSame(
            ['D000001', 'donation', '75.00', 'USD', 'Somchai Jaidee', 'Thailand', '1101700230708', "99 Phutthamonthon 4 Road\nSalaya, Nakhon Pathom 73170", 'Donation'],
            [$receipt->receipt_number, $receipt->series, $receipt->amount, $receipt->currency, $receipt->payer_name, $receipt->payer_country, $receipt->payer_tax_id, $receipt->payer_address, $receipt->description]
        );

        $pdf = self::pdfText($this->services->receipts()->render((int) $receipt->id));

        foreach (['(DONATION RECEIPT)', '(Receipt REF. No. D000001)', '(Tax ID:)', '(1101700230708)', '(99 Phutthamonthon 4 Road)', '(Seventy-Five Dollars)'] as $expected) {
            self::assertStringContainsString($expected, $pdf);
        }

        // A repeated confirmation changes nothing.
        self::assertFalse($this->services->fulfilment()->onPaymentSucceeded($paymentId, 'provider', null));
        self::assertSame(1, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts WHERE order_id = ' . $orderId));

        // The donor gets the donation receipt mail with the PDF, and no subscription mail.
        self::assertSame(['donation_receipt'], self::$db->setQuery('SELECT event FROM jt_jsm_notifications WHERE user_id = ' . $uid . ' ORDER BY id')->loadColumn());
        $this->services->notifications()->send();
        $message = array_values(array_filter($this->mailer->sent, static fn ($m): bool => $m->templateId === 'com_jsm.donation_receipt'));
        self::assertSame(['receipt_D000001.pdf'], array_keys($message[0]->attachments));
        self::assertNotNull($this->services->receipts()->get((int) $receipt->id)->emailed_at);

        // My orders lists plan orders only; the payment and its receipt are under My payments.
        self::assertSame([], $this->services->orders()->listForUser($uid));
        self::assertSame([$paymentId], array_map(static fn (object $p): int => (int) $p->id, $this->services->payments()->listForUser($uid)));
    }

    public function testMembershipReceiptsKeepTheirOwnSequence(): void
    {
        $member = function (): string {
            [, $orderId] = $this->pendingOrder();

            return (string) self::value('SELECT receipt_number FROM jt_jsm_receipts WHERE payment_id = ' . $this->pay($orderId));
        };

        self::assertSame('000001', $member());
        $uid = self::user();
        $this->payThrough2c2p($this->place($uid), $uid, 75.0);
        self::assertSame('000002', $member());
        $this->payThrough2c2p($this->place($uid), $uid, 75.0);
        self::assertSame(['D000001', 'D000002'], self::$db->setQuery("SELECT receipt_number FROM jt_jsm_receipts WHERE series = 'donation' ORDER BY seq")->loadColumn());
    }

    public function testDonationReceiptsAreIssuedEvenWithMembershipReceiptsOff(): void
    {
        $this->build(['receiptsEnabled' => false, 'donationReceiptPrefix' => 'DN-', 'donationReceiptStart' => 40]);
        $uid = self::user();
        $this->payThrough2c2p($this->place($uid), $uid, 75.0);

        self::assertSame(['DN-000040'], self::$db->setQuery('SELECT receipt_number FROM jt_jsm_receipts')->loadColumn());
    }

    public function testFormValuesAreValidatedOnTheServer(): void
    {
        self::assertSame(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_MIN'], $this->refused(self::input('9.99')));
        self::assertSame(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_MAX'], $this->refused(self::input('50000.01')));
        self::assertSame(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT_MIN'], $this->refused(self::input('-20')));

        foreach (['10.001', '1,000', '1e3', ''] as $amount) {
            self::assertSame(['amount' => 'COM_JSM_ERROR_DONATION_AMOUNT'], $this->refused(self::input($amount)), $amount);
        }

        self::assertSame(['name' => 'COM_JSM_ERROR_DONATION_NAME_CHARACTERS'], $this->refused(self::input(name: 'محمد علي')));
        self::assertSame(['name' => 'COM_JSM_ERROR_DONATION_NAME'], $this->refused(self::input(name: '   ')));
        self::assertSame(['address' => 'COM_JSM_ERROR_DONATION_ADDRESS_CHARACTERS'], $this->refused(self::input(address: '99 🏠 Road')));
        self::assertSame(['address' => 'COM_JSM_ERROR_DONATION_ADDRESS'], $this->refused(self::input(address: "1\n2\n3\n4\n5\n6")));
        self::assertSame(['country' => 'COM_JSM_ERROR_DONATION_COUNTRY'], $this->refused(self::input(country: 'ZZ')));
        self::assertSame(['tax_id' => 'COM_JSM_ERROR_DONATION_TAX_ID'], $this->refused(self::input(taxId: '')));
        self::assertSame(['tax_id' => 'COM_JSM_ERROR_DONATION_TAX_ID'], $this->refused(self::input(taxId: '1101700230706')));
        self::assertSame(['method' => 'COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE'], $this->refused(self::input(method: 'bank')), 'bank is not allowed for donations');

        // Outside Thailand there is no tax ID, and whatever was typed is not kept.
        $orderId = $this->place(self::user(), self::input(country: 'ID', taxId: 'whatever'));
        self::assertSame(['ID', ''], [$this->donation($orderId)->donor_country, $this->donation($orderId)->tax_id]);
    }

    public function testOnlyAllowedMethodsThatAcceptUsdAreOffered(): void
    {
        $plugins = fn (): array => array_map(static fn (object $m): string => $m->plugin, $this->services->donations()->methods());

        self::assertSame(['twoctwop'], $plugins());
        self::assertNull($this->services->donations()->unavailableReason());

        // Plans still see every method.
        [, $orderId] = $this->pendingOrder();
        self::assertContains('bank', array_map(static fn (object $m): string => $m->plugin, $this->services->payments()->availableMethods($this->order($orderId))));

        $this->build(['donationMethods' => ['twoctwop', 'bank', 'offline']]);
        self::assertSame(['bank', 'twoctwop'], array_values(array_intersect(['bank', 'twoctwop'], $plugins())));
        self::assertNotContains('offline', $plugins());

        $this->build([], 'THB');
        self::assertSame([], $plugins());
        self::assertSame('COM_JSM_DONATIONS_WARNING_CURRENCY', $this->services->donations()->unavailableReason());

        try {
            $this->place(self::user());
            self::fail('no method, no donation');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_DONATIONS_UNAVAILABLE', $e->getMessage());
        }

        $this->build(['donationMethods' => ['promptpay']]);
        self::assertSame('COM_JSM_DONATIONS_WARNING_NO_METHOD', $this->services->donations()->unavailableReason());

        $this->build(['donationsEnabled' => false]);
        self::assertSame([], $plugins());
        self::assertSame('COM_JSM_DONATIONS_WARNING_DISABLED', $this->services->donations()->unavailableReason());
    }

    public function testAnotherUsersDonationIsNotFound(): void
    {
        $orderId = $this->place(self::user());
        $other   = self::user();

        foreach ([
            fn () => $this->services->orders()->getForUser($orderId, $other),
            fn () => $this->startPayment($orderId, $other, 'twoctwop'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('another user must not see the donation');
            } catch (NotFoundException $e) {
                self::assertSame('COM_JSM_ERROR_ORDER_NOT_FOUND', $e->getMessage());
            }
        }
    }

    public function testAbandonedDonationsAreClosedAndUnpaidOnesExpire(): void
    {
        $uid    = self::user();
        $first  = $this->place($uid);
        $second = $this->place($uid);

        self::assertSame(['cancelled', 'pending'], [$this->order($first)->status, $this->order($second)->status]);

        // One with a payment under way is left alone.
        $this->start($second, $uid);
        $third = $this->place($uid);
        self::assertSame(['pending', 'pending'], [$this->order($second)->status, $this->order($third)->status]);

        $this->clock->advance('+73 hours');
        $this->services->orders()->expireDue();
        self::assertSame('expired', $this->order($third)->status);
    }

    public function testReportsKeepDonationsApartFromMembershipRevenue(): void
    {
        $this->clock->advance('+200 days'); // a range no other test pays in
        $zone  = new \DateTimeZone('UTC');
        $day   = $this->clock->now()->format('Y-m-d');
        $range = ReportService::range($day, $day, $zone);

        [, $orderId] = $this->pendingOrder('300.00');
        $this->pay($orderId);
        $uid   = self::user();
        $first = $this->payThrough2c2p($this->place($uid), $uid, 75.0);
        $this->payThrough2c2p($this->place($uid, self::input('25', country: 'US')), $uid, 25.0);
        $this->place(self::user()); // never paid: counted nowhere
        $this->services->refunds()->refund($first, 900, '10.00', 'Goodwill', '2C2P-RF-D1');

        $reports = $this->services->reports();
        self::assertSame(
            ['currency' => 'USD', 'count' => 2, 'donors' => 1, 'gross' => '100.00', 'refunded' => '10.00', 'net' => '90.00', 'average' => '50.00'],
            $reports->donationTotals($range)
        );
        self::assertSame([['period' => $day, 'currency' => 'USD', 'payments' => 2, 'gross' => '100.00', 'refunded' => '10.00', 'net' => '90.00']], $reports->donationsByPeriod($range, $zone, 'day'));

        self::assertSame(['THB'], array_column($reports->revenue($range), 'currency'), 'membership revenue has no donations');
        self::assertSame(['THB'], array_column($reports->revenueByPeriod($range, $zone, 'day'), 'currency'));
        self::assertSame(['THB'], array_column($reports->revenueByMethod($range), 'currency'));
        self::assertSame(['THB'], array_column($reports->revenueByPlan($range), 'currency'));
        self::assertSame([], $reports->refundsMade($range));
        self::assertSame(['THB'], array_values(array_unique(array_column($reports->paymentsByStatus($range), 'currency'))));
        self::assertArrayNotHasKey('USD', $this->services->dashboardStats($zone)->revenueByCurrency($range));

        $rows = iterator_to_array($reports->export('donations', $range, $zone), false);
        self::assertCount(3, $rows);
        self::assertSame('receipt_number', $rows[0][0]);
        self::assertCount(\count($rows[0]), $rows[1]);
        self::assertCount(2, iterator_to_array($reports->export('donations-by-period', $range, $zone, 'day'), false));
    }

    public function testAdminListSearchesFiltersAndTotals(): void
    {
        $this->clock->advance('+400 days');
        $zone = new \DateTimeZone('Asia/Bangkok');
        $day  = $this->clock->now()->setTimezone($zone)->format('Y-m-d');
        $uid  = self::user();
        $paid = $this->place($uid, self::input(name: 'Zed Unique'));
        $this->payThrough2c2p($paid, $uid, 75.0);
        $open = $this->place(self::user());

        $filter = ['date_from' => $day, 'date_to' => $day, 'ordering' => 'd.id', 'direction' => 'DESC'];
        $orders = static fn (array $f): array => array_map(static fn (object $r): int => (int) $r->order_id, self::$db->setQuery(ListQueries::donations(self::$db, $f, $zone))->loadObjectList());

        self::assertSame([$open, $paid], $orders($filter));
        self::assertSame([$paid], $orders($filter + ['search' => 'zed']));
        self::assertSame([$paid], $orders($filter + ['search' => 'D000001']));
        self::assertSame([$paid], $orders($filter + ['status' => 'paid']));
        self::assertSame([$open], $orders($filter + ['status' => 'pending']));
        self::assertSame([], $orders(['date_to' => '2026-01-01']));

        $sums = self::$db->setQuery(ListQueries::donationSums(self::$db, $filter, $zone))->loadObjectList();
        self::assertSame([['USD', 1, '75.00']], array_map(static fn (object $s): array => [$s->currency, (int) $s->donations, $s->net], $sums));
    }
}
