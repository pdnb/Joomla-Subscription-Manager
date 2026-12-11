<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\VerificationOutcome;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;

final class PaymentServiceTest extends PaymentTestCase
{
    // ------------------------------------------------------------------ manual: bank transfer / PromptPay

    public function testBankTransferNeedsSlipAndOfficerApproval(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payments        = $this->services->payments();
        $started         = $this->startPayment($orderId, $uid, 'bank');
        $payment         = $started['payment'];
        $subId           = (int) $this->order($orderId)->subscription_id;

        self::assertSame(PaymentInstruction::INSTRUCTIONS, $started['instruction']?->type);
        self::assertSame(['pending', '300.00', 'THB', '2026-12-12 08:00:00'], [$payment->status, $payment->amount, $payment->currency, $payment->expires_at]);
        self::assertMatchesRegularExpression('/^JSM-P261210-[0-9A-F]{8}$/', $payment->payment_number);
        self::assertSame('123-4-56789-0', PaymentService::instructions($payment)['account_number']);
        self::assertSame((int) $payment->id, (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id, 'same method resumes the open payment');

        $payments->submitSlip((int) $payment->id, $uid, self::png(), '../../evil<slip>.png', true);
        $payment = $payments->get((int) $payment->id);

        self::assertSame('pending_verification', $payment->status);
        self::assertSame('evil_slip_.png', $payment->slip_original_name, 'directory parts and markup are stripped');
        self::assertMatchesRegularExpression('#^slips/\d{4}/\d{2}/[0-9a-f]{32}\.png$#', $payment->slip_path);
        self::assertFileExists($payments->storage()->absolute($payment->slip_path));
        self::assertFileExists($this->storage . '/.htaccess', 'private storage is closed to the web');
        self::assertSame('pending', $this->sub($subId)->status, 'a submitted slip grants nothing');
        self::assertSame('pending', $this->order($orderId)->status);

        foreach (['299.99', '300.01', 'abc'] as $wrong) {
            try {
                $payments->approve((int) $payment->id, 900, 'checked', $wrong);
                self::fail('amount ' . $wrong . ' must be refused');
            } catch (ValidationException $e) {
                self::assertContains($e->errors['amount'], ['COM_JSM_ERROR_PAYMENT_AMOUNT_MISMATCH', 'COM_JSM_ERROR_PAYMENT_AMOUNT_INVALID']);
            }
        }

        self::assertSame(PaymentService::FULFILLED, $payments->approve((int) $payment->id, 900, 'seen on statement', '300'));

        $payment = $payments->get((int) $payment->id);
        self::assertSame(['succeeded', '900', 'seen on statement'], [$payment->status, (string) $payment->verified_by, $payment->verification_note]);
        self::assertSame('paid', $this->order($orderId)->status);
        self::assertSame('active', $this->sub($subId)->status);
        self::assertSame(['charge', 'succeeded', '300.00'], [$payments->transactions((int) $payment->id)[0]->type, $payments->transactions((int) $payment->id)[0]->status, $payments->transactions((int) $payment->id)[0]->amount]);
        self::assertSame(['payment.created', 'payment.slip_submitted', 'payment.approved'], self::audits((int) $payment->id));

        $this->expectException(StateConflictException::class);
        $payments->approve((int) $payment->id, 900, 'again', '300.00');
    }

    /** Admin payment lists name the payment method by its title, not by the plugin element (e.g. "twoctwop"). */
    public function testAdminPaymentListsNameTheMethodByTitle(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $this->startPayment($orderId, $uid, 'bank');
        $title    = (string) self::$db->setQuery("SELECT title FROM jt_jsm_payment_methods WHERE plugin = 'bank'")->loadResult();
        $memberId = (int) $this->order($orderId)->member_id;

        self::assertNotSame('', $title);
        self::assertSame($title, $this->services->orders()->payments($orderId)[0]->method_title, 'order page');
        self::assertSame($title, $this->services->members()->getDetail($memberId)['payments'][0]->method_title, 'member page');
    }

    public function testRejectionNeedsReasonAndLeavesOrderPayable(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $payments        = $this->services->payments();
        $id              = (int) $this->startPayment($orderId, $uid, 'promptpay')['payment']->id;
        $payments->submitSlip($id, $uid, self::png('r'), 'slip.png', true);

        try {
            $payments->reject($id, 900, '  ');
            self::fail('reason required');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_REJECT_REASON', $e->errors['note']);
        }

        try {
            $this->startPayment($orderId, $uid, 'bank');
            self::fail('a slip under review blocks a new payment');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_UNDER_REVIEW', $e->getMessage());
        }

        $payments->reject($id, 900, 'Slip shows a different amount');

        self::assertSame(['rejected', 'Slip shows a different amount'], [$payments->get($id)->status, $payments->get($id)->failure_reason]);
        self::assertSame('pending', $this->order($orderId)->status);
        self::assertContains('payment.rejected', self::audits($id));
        self::assertSame('pending', $this->startPayment($orderId, $uid, 'bank')['payment']->status, 'the member can pay again');
    }

    public function testPromptPayQrCarriesTheOrderTotal(): void
    {
        [$uid, $orderId] = $this->pendingOrder('1234.50');
        $started         = $this->startPayment($orderId, $uid, 'promptpay');
        $display         = PaymentService::instructions($started['payment']);

        self::assertSame(PaymentInstruction::QR, $started['instruction']?->type);
        self::assertStringContainsString('54071234.50', $display['qr_payload'], 'tag 54 holds the server-side amount');
        self::assertSame('2026-12-10 08:30:00', $started['payment']->expires_at);
        self::assertSame('qr', PaymentService::instructionType($started['payment']));
    }

    public function testSwitchingManualMethodCancelsTheOpenOne(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $first           = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;
        $second          = (int) $this->startPayment($orderId, $uid, 'promptpay')['payment']->id;

        self::assertNotSame($first, $second);
        self::assertSame('cancelled', $this->services->payments()->get($first)->status);

        $this->services->payments()->cancelByUser($second, $uid);
        self::assertSame('cancelled', $this->services->payments()->get($second)->status);
    }

    public function testMembersCannotTouchOthersOrdersOrPayments(): void
    {
        [$owner, $orderId] = $this->pendingOrder();
        $intruder          = self::user('Intruder');
        $id                = (int) $this->startPayment($orderId, $owner, 'bank')['payment']->id;
        $payments          = $this->services->payments();

        foreach ([
            fn () => $this->startPayment($orderId, $intruder, 'bank'),
            fn () => $payments->getForUser($id, $intruder),
            fn () => $payments->submitSlip($id, $intruder, self::png(), 's.png', true),
            fn () => $payments->cancelByUser($id, $intruder),
            fn () => $payments->resumeUrl($id, $intruder),
            fn () => $payments->getForUser($id, 0),
        ] as $i => $attempt) {
            try {
                $attempt();
                self::fail('attempt ' . $i . ' must be refused');
            } catch (NotFoundException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $payments->listForUser($intruder));
        self::assertCount(1, $payments->listForUser($owner));
        self::assertSame('pending', $payments->get($id)->status);
    }

    public function testSlipsMustBeRealImagesOrPdfs(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $id              = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;
        $fake            = (string) tempnam(sys_get_temp_dir(), 'slip');
        file_put_contents($fake, '<?php echo "pwned";');

        foreach ([[$fake, true, 'COM_JSM_ERROR_SLIP_TYPE'], [$fake, false, 'COM_JSM_ERROR_SLIP_UPLOAD']] as [$path, $upload, $error]) {
            try {
                $this->services->payments()->submitSlip($id, $uid, $path, 'slip.php', $upload);
                self::fail('must be refused');
            } catch (ValidationException $e) {
                self::assertSame($error, $e->errors['slip']);
            }
        }

        $big = (string) tempnam(sys_get_temp_dir(), 'slip');
        file_put_contents($big, '%PDF-1.4' . str_repeat('x', 2 * 1024 * 1024));

        try {
            $this->services->payments()->submitSlip($id, $uid, $big, 'big.pdf', true);
            self::fail('over the size limit');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_ERROR_SLIP_SIZE', $e->errors['slip']);
        }

        self::assertSame('pending', $this->services->payments()->get($id)->status);
        @unlink($fake);
        @unlink($big);
    }

    public function testDuplicateSlipIsFlaggedForTheOfficer(): void
    {
        $slip = self::png('d');
        $copy = (string) tempnam(sys_get_temp_dir(), 'slip');
        copy($slip, $copy);

        [$u1, $o1] = $this->pendingOrder();
        [$u2, $o2] = $this->pendingOrder();
        $p1        = (int) $this->startPayment($o1, $u1, 'bank')['payment']->id;
        $p2        = (int) $this->startPayment($o2, $u2, 'bank')['payment']->id;
        $this->services->payments()->submitSlip($p1, $u1, $slip, 'a.png', true);
        $this->services->payments()->submitSlip($p2, $u2, $copy, 'b.png', true);

        $after = (string) self::value("SELECT new_values FROM jt_jsm_audit_logs WHERE action = 'payment.slip_submitted' AND entity_id = " . $p2);
        self::assertStringContainsString($this->services->payments()->get($p1)->payment_number, $after);
    }

    public function testApprovalAfterTheOrderWasPaidElsewhereKeepsMoneyForRefund(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $payments        = $this->services->payments();
        $id              = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;
        $payments->submitSlip($id, $uid, self::png('u'), 's.png', true);
        $this->pay($orderId); // paid through another route meanwhile

        self::assertSame(PaymentService::UNAPPLIED, $payments->approve($id, 900, 'arrived', '300.00'));
        self::assertSame('succeeded', $payments->get($id)->status, 'the money arrived; it stays recorded for a refund');
        self::assertStringContainsString('"payment_id":' . $id, (string) self::value("SELECT new_values FROM jt_jsm_audit_logs WHERE action = 'order.payment_rejected' AND entity_id = " . $orderId));
        self::assertSame(['create', 'activate'], self::actions((int) $this->order($orderId)->subscription_id), 'not activated twice');
    }

    // ------------------------------------------------------------------ provider-confirmed (hosted checkout)

    public function testHostedPaymentIsPaidOnlyWhenProviderDataMatches(): void
    {
        [$uid, $orderId] = $this->pendingOrder('300.00');
        $payments        = $this->services->payments();
        $started         = $this->startPayment($orderId, $uid, 'gateway');
        $id              = (int) $started['payment']->id;

        self::assertSame(PaymentInstruction::REDIRECT, $started['instruction']?->type);
        self::assertStringStartsWith('cs_test_', (string) $started['payment']->provider_reference);
        self::assertSame('2026-12-10 09:00:00', $started['payment']->expires_at);

        try {
            $payments->approve($id, 900, 'looks paid', '300.00');
            self::fail('an officer cannot approve a provider payment');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_PROVIDER_CONFIRMS', $e->getMessage());
        }

        self::assertSame(PaymentService::NONE, $payments->reconcile($id, 'system', null), 'still pending at the provider');
        self::assertSame('https://pay.example.test/resume', $payments->resumeUrl($id, $uid));

        $this->hosted->outcome        = VerificationOutcome::Paid;
        $this->hosted->reportedAmount = Money::of('3.00', 'THB');
        self::assertSame(PaymentService::MISMATCH, $payments->reconcile($id, 'provider', null));

        $this->hosted->reportedAmount = Money::of('300.00', 'USD');
        self::assertSame(PaymentService::MISMATCH, $payments->reconcile($id, 'provider', null));

        $this->hosted->reportedAmount    = null;
        $this->hosted->reportedReference = 'cs_test_someone_else';
        self::assertSame(PaymentService::MISMATCH, $payments->reconcile($id, 'provider', null));

        $this->hosted->reportedReference = null;
        $this->hosted->reportedClient    = 'JSM-P000000-OTHER';
        self::assertSame(PaymentService::MISMATCH, $payments->reconcile($id, 'provider', null));

        self::assertSame('pending', $payments->get($id)->status);
        self::assertSame('pending', $this->order($orderId)->status);
        self::assertSame(4, (int) self::value("SELECT COUNT(*) FROM jt_jsm_audit_logs WHERE action = 'payment.verification_mismatch' AND entity_id = " . $id));

        $this->hosted->reportedClient = null;
        self::assertSame(PaymentService::FULFILLED, $payments->reconcile($id, 'provider', null));
        self::assertSame(PaymentService::ALREADY, $payments->reconcile($id, 'provider', null));
        self::assertSame(['succeeded', 'paid'], [$payments->get($id)->status, $this->order($orderId)->status]);
        self::assertSame('pi_' . $id, $payments->transactions($id)[0]->provider_reference);
        self::assertCount(1, $payments->transactions($id));
        self::assertSame(['create', 'activate'], self::actions((int) $this->order($orderId)->subscription_id));
    }

    public function testOpenHostedPaymentBlocksASecondPayment(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $first           = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;

        try {
            $this->startPayment($orderId, $uid, 'bank');
            self::fail('an open checkout may still be paid');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_IN_PROGRESS', $e->getMessage());
        }

        $this->hosted->outcome = VerificationOutcome::Expired;
        $second                = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;

        self::assertSame('expired', $this->services->payments()->get($first)->status);
        self::assertNotSame($first, $second);
    }

    public function testMoneyArrivingForAClosedPaymentIsKeptForRefund(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $payments        = $this->services->payments();
        $id              = (int) $this->startPayment($orderId, $uid, 'gateway')['payment']->id;

        $this->hosted->outcome = VerificationOutcome::Expired;
        $payments->reconcile($id, 'system', null);
        self::assertSame('expired', $payments->get($id)->status);

        $this->hosted->outcome = VerificationOutcome::Paid;
        self::assertSame(PaymentService::LATE, $payments->reconcile($id, 'provider', null));
        self::assertSame('expired', $payments->get($id)->status);
        self::assertSame('unapplied', $payments->transactions($id)[0]->status);
        self::assertSame('pending', $this->order($orderId)->status);
        self::assertContains('payment.late_success', self::audits($id));
    }

    public function testProviderOutageFailsThePaymentCleanly(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $this->hosted->unreachable = true;

        try {
            $this->startPayment($orderId, $uid, 'gateway');
            self::fail('provider error must surface');
        } catch (StateConflictException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_PROVIDER', $e->getMessage());
        }

        self::assertSame('failed', (string) self::value('SELECT status FROM jt_jsm_payments WHERE order_id = ' . $orderId));
        self::assertSame('pending', $this->order($orderId)->status);
    }

    // ------------------------------------------------------------------ methods and expiry

    public function testOnlyUsableMethodsAreOffered(): void
    {
        [, $orderId] = $this->pendingOrder();
        $payments    = $this->services->payments();
        $methodId    = (int) self::value("SELECT id FROM jt_jsm_payment_methods WHERE plugin = 'promptpay'");

        self::assertSame(['bank', 'promptpay', 'gateway'], array_map(static fn (object $m): string => $m->plugin, $payments->availableMethods($this->order($orderId))));

        $payments->setMethodState($methodId, false, 900);
        self::assertNotContains('promptpay', array_map(static fn (object $m): string => $m->plugin, $payments->availableMethods($this->order($orderId))));

        $orphan = self::insert('#__jsm_payment_methods', ['plugin' => 'missing', 'title' => 'Missing', 'state' => 0, 'created' => self::START, 'modified' => self::START]);

        try {
            $payments->setMethodState($orphan, true, 900);
            self::fail('a method without an enabled plugin cannot be published');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_PAYMENT_METHOD_PLUGIN_DISABLED', $e->errors['method']);
        }

        try {
            $this->startPayment($orderId, (int) $this->order($orderId)->user_id, 'promptpay');
            self::fail('unpublished method');
        } catch (ValidationException $e) {
            self::assertSame('COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE', $e->errors['method']);
        }

        $payments->setMethodState($methodId, true, 900);
    }

    public function testExpiryHonoursSlipGrace(): void
    {
        [$uid, $orderId] = $this->pendingOrder();
        $payments        = $this->services->payments();
        $bank            = (int) $this->startPayment($orderId, $uid, 'bank')['payment']->id;

        $this->clock->advance('+49 hours'); // window (48 h) over, slip grace (24 h) running
        $payments->expireDue();
        self::assertSame('pending', $payments->get($bank)->status);

        $payments->submitSlip($bank, $uid, self::png('g'), 'late.png', true);
        self::assertSame('pending_verification', $payments->get($bank)->status, 'a late slip within grace is accepted');

        [$u2, $o2] = $this->pendingOrder();
        $other     = (int) $this->startPayment($o2, $u2, 'bank')['payment']->id;
        $this->clock->advance('+73 hours');
        self::assertGreaterThanOrEqual(1, $payments->expireDue());
        self::assertSame('expired', $payments->get($other)->status);
        self::assertSame('pending_verification', $payments->get($bank)->status, 'a slip under review never expires');

        $result = $this->services->maintenance()->run('system', null);
        self::assertArrayHasKey('payments_expired', $result);
    }
}
