<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\FrozenClock;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Jsm\Component\Jsm\Administrator\Service\Settings;
use Jsm\Tests\Support\FakeMailSender;

/** Receipts: numbering, snapshot, idempotency, e-mail with the PDF and ownership checks. */
final class ReceiptTest extends BillingTestCase
{
    private static int $affiliationField;
    private static int $countryField;
    private static int $otherField;

    private FakeMailSender $mailer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$affiliationField = self::insert('#__fields', ['context' => 'com_users.user', 'name' => 'affiliation', 'state' => 1]);
        self::$countryField     = self::insert('#__fields', ['context' => 'com_users.user', 'name' => 'country_of_citizenship', 'state' => 1]);
        self::$otherField       = self::insert('#__fields', ['context' => 'com_content.article', 'name' => 'affiliation', 'state' => 1]);
    }

    protected function setUp(): void
    {
        self::$db->setQuery('DELETE FROM jt_jsm_receipts')->execute();
        self::$db->setQuery("DELETE FROM jt_jsm_notifications WHERE event = 'receipt'")->execute();
        self::$db->setQuery("UPDATE jt_jsm_sequences SET value = 0 WHERE name = 'receipt'")->execute();
        $this->mailer = new FakeMailSender();
        $this->build(self::START);
    }

    /** @param array<string, mixed> $settings */
    private function build(string $now, array $settings = []): void
    {
        $this->clock    = new FrozenClock($now);
        $this->services = new ServiceFactory(
            self::$db,
            $this->clock,
            new Settings(...($settings + ['siteTimezone' => 'Asia/Bangkok', 'receiptStart' => 1085])),
            mailSource: $this->mailer
        );
    }

    /** A paid order of a one-off plan.
     *
     * @return array{0: int, 1: int, 2: int} [userId, orderId, paymentId]
     */
    private function purchase(string $price = '75.00', int $years = 1, string $currency = 'USD'): array
    {
        $uid  = self::user('Agus Pitoyo');
        $plan = self::plan([
            'plan_type' => 'annual', 'interval_unit' => 'year', 'interval_count' => $years, 'price' => $price, 'currency' => $currency,
            'fixed_end_month' => 12, 'fixed_end_day' => 31, 'title' => 'Membership ' . $years . 'y',
        ]);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);

        return [$uid, $orderId, $this->pay($orderId)];
    }

    private function receiptFor(int $paymentId): object
    {
        return self::$db->setQuery('SELECT * FROM jt_jsm_receipts WHERE payment_id = ' . $paymentId)->loadObject();
    }

    public function testPaidOrderGetsOneNumberedReceiptWithFrozenDetails(): void
    {
        $uid  = self::user('Agus Pitoyo');
        $name = (string) self::value('SELECT name FROM jt_users WHERE id = ' . $uid);
        self::$db->setQuery("UPDATE jt_users SET email = 'agus@ugm.test' WHERE id = " . $uid)->execute();
        self::$db->setQuery("INSERT INTO jt_fields_values (field_id, item_id, value) VALUES (" . self::$affiliationField . ", '" . $uid . "', 'Center for Population Studies'), (" . self::$countryField . ", '" . $uid . "', 'Indonesia'), (" . self::$otherField . ", '" . $uid . "', 'WRONG CONTEXT')")->execute();
        $plan    = self::plan(['plan_type' => 'annual', 'interval_unit' => 'year', 'interval_count' => 3, 'price' => '75.00', 'currency' => 'USD', 'fixed_end_month' => 12, 'fixed_end_day' => 31]);
        $orderId = $this->services->checkout()->placeOrder(self::buyer($uid), $plan, '', false);
        $payment = $this->pay($orderId);

        $r = $this->receiptFor($payment);
        self::assertSame('001085', $r->receipt_number);
        self::assertSame('1085', (string) $r->seq);
        self::assertSame('2026-12-10', $r->issued_on);
        self::assertSame('jsm', $r->source);
        self::assertSame([$uid, $orderId], [(int) $r->user_id, (int) $r->order_id]);
        self::assertSame([$name, 'agus@ugm.test', 'Center for Population Studies', 'Indonesia'], [$r->payer_name, $r->payer_email, $r->payer_affiliation, $r->payer_country]);
        self::assertSame(['75.00', 'USD'], [$r->amount, $r->currency]);
        self::assertSame('Membership fee for 3 years (2026 - 2028)', $r->description);
        self::assertSame(1, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts WHERE order_id = ' . $orderId));

        // Later profile changes do not alter the issued receipt.
        self::$db->setQuery("UPDATE jt_users SET name = 'Renamed', email = 'new@x.test' WHERE id = " . $uid)->execute();
        self::assertSame('agus@ugm.test', $this->services->receipts()->get((int) $r->id)->payer_email);
    }

    public function testMissingFieldValuesPrintBlankAndOneYearReadsLikeJ3(): void
    {
        [, , $payment] = $this->purchase('75.00', 1);
        $r = $this->receiptFor($payment);

        self::assertSame(['', ''], [$r->payer_affiliation, $r->payer_country]);
        self::assertSame('Membership fee for 1 year (2026)', $r->description);
    }

    public function testIssueDateIsInTheSiteTimeZone(): void
    {
        $this->build('2026-12-10 20:00:00'); // 03:00 on the 11th in Bangkok
        [, , $payment] = $this->purchase();

        self::assertSame('2026-12-11', $this->receiptFor($payment)->issued_on);
    }

    public function testNumbersAreConsecutiveAndNeverReused(): void
    {
        [, , $p1] = $this->purchase();
        [, , $p2] = $this->purchase();

        self::assertSame(['001085', '001086'], [$this->receiptFor($p1)->receipt_number, $this->receiptFor($p2)->receipt_number]);

        // Re-running fulfilment for the same payment neither fails nor issues a second receipt.
        self::assertFalse($this->services->fulfilment()->onPaymentSucceeded($p2, 'provider', null));
        self::assertSame(2, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts'));
        self::assertSame((int) $this->receiptFor($p2)->id, $this->services->receipts()->issueForPayment($p2));
        self::assertSame(2, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts'));

        // The start option only raises the counter.
        $this->build(self::START, ['receiptStart' => 5]);
        [, , $p3] = $this->purchase();
        self::assertSame('001087', $this->receiptFor($p3)->receipt_number);
        $this->build(self::START, ['receiptStart' => 5000]);
        [, , $p4] = $this->purchase();
        self::assertSame('005000', $this->receiptFor($p4)->receipt_number);
    }

    public function testZeroTotalOrdersAndDisabledReceiptsIssueNothing(): void
    {
        $uid  = self::user();
        $free = self::plan(['plan_type' => 'lifetime', 'price' => '0.00', 'interval_unit' => null, 'is_lifetime' => 1]);
        $this->services->checkout()->placeOrder(self::buyer($uid), $free, '', false);
        self::assertSame(0, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts'));

        $this->build(self::START, ['receiptsEnabled' => false]);
        $this->purchase();
        self::assertSame(0, (int) self::value('SELECT COUNT(*) FROM jt_jsm_receipts'));
        self::assertSame(0, (int) self::value("SELECT COUNT(*) FROM jt_jsm_notifications WHERE event = 'receipt'"));
    }

    public function testReceiptEmailCarriesThePdfAndRecordsDelivery(): void
    {
        [$uid, , $payment] = $this->purchase();
        $r = $this->receiptFor($payment);

        $note = self::$db->setQuery("SELECT * FROM jt_jsm_notifications WHERE event = 'receipt' AND related_id = " . (int) $r->id)->loadObject();
        self::assertSame(['receipt', 'receipt:' . $r->id, 'queued', 'com_jsm.receipt'], [$note->related_type, $note->dedupe_key, $note->status, $note->template_id]);
        $tags = json_decode((string) $note->data, true);
        self::assertSame(['001085', '75.00 USD', 'Membership fee for 1 year (2026)'], [$tags['receipt_number'], $tags['amount'], $tags['description']]);

        $this->services->notifications()->send();
        $message = array_values(array_filter($this->mailer->sent, static fn ($m): bool => $m->templateId === 'com_jsm.receipt'))[0];

        self::assertSame(['receipt_001085.pdf'], array_keys($message->attachments));
        self::assertStringStartsWith('%PDF', $message->attachments['receipt_001085.pdf']);
        self::assertNotNull($this->services->receipts()->get((int) $r->id)->emailed_at);

        // Resending queues a new notification (and a second PDF) each time.
        self::assertTrue($this->services->receipts()->resend((int) $r->id, 1));
        $this->services->notifications()->send();
        self::assertSame(2, (int) self::value("SELECT COUNT(*) FROM jt_jsm_notifications WHERE event = 'receipt' AND status = 'sent' AND user_id = " . $uid));
    }

    public function testAdminListSearchesAndFiltersByDate(): void
    {
        [, , $p1] = $this->purchase();
        [, , $p2] = $this->purchase();
        self::$db->setQuery("UPDATE jt_jsm_receipts SET issued_on = '2026-03-05', payer_name = 'Zed Unique' WHERE payment_id = " . $p1)->execute();

        $ids = static fn (array $f): array => array_map(
            static fn (object $r): string => $r->receipt_number,
            self::$db->setQuery(ListQueries::receipts(self::$db, $f))->loadObjectList()
        );

        self::assertSame(['001086', '001085'], $ids(['direction' => 'DESC', 'ordering' => 'r.seq']));
        self::assertSame(['001085'], $ids(['search' => 'zed']));
        self::assertSame(['001085'], $ids(['search' => '001085']));
        self::assertSame(['001085'], $ids(['date_to' => '2026-03-05']));
        self::assertSame(['001086'], $ids(['date_from' => '2026-03-06']));
        self::assertSame(['001085'], $ids(['date_from' => '2026-03-05', 'date_to' => '2026-03-05']));
        self::assertSame([], $ids(['source' => 'j3']));
        self::assertSame($p2, (int) self::$db->setQuery(ListQueries::receipts(self::$db, ['search' => '001086']))->loadObject()->payment_id);
    }

    public function testOnlyTheOwnerCanDownload(): void
    {
        [$uid, , $payment] = $this->purchase();
        $id = (int) $this->receiptFor($payment)->id;

        $file = $this->services->receipts()->downloadForUser($id, $uid);
        self::assertSame('receipt_001085.pdf', $file['name']);
        self::assertStringStartsWith('%PDF', $file['bytes']);

        $this->expectException(NotFoundException::class);
        $this->services->receipts()->downloadForUser($id, self::user('Someone else'));
    }
}
