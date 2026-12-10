<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\Bank\Gateway;

use Jsm\Component\Jsm\Administrator\Payment\GatewayCapabilities;
use Jsm\Component\Jsm\Administrator\Payment\GatewayException;
use Jsm\Component\Jsm\Administrator\Payment\PaymentContext;
use Jsm\Component\Jsm\Administrator\Payment\PaymentGatewayInterface;
use Jsm\Component\Jsm\Administrator\Payment\PaymentInstruction;
use Jsm\Component\Jsm\Administrator\Payment\RefundRequest;
use Jsm\Component\Jsm\Administrator\Payment\RefundResult;
use Jsm\Component\Jsm\Administrator\Payment\VerificationResult;
use Jsm\Component\Jsm\Administrator\Payment\WebhookEvent;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRejectedException;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;

/**
 * Bank transfer with manual verification. JSM shows the account and a payment reference; the payer transfers
 * and uploads the slip; a payment officer checks the bank statement and approves or rejects in the admin.
 * Banks offer no confirmation API here, so nothing is ever confirmed automatically.
 */
final class BankTransferGateway implements PaymentGatewayInterface
{
    public const NAME = 'bank';

    /** @param array<string, mixed> $params plugin parameters */
    public function __construct(private readonly array $params)
    {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function capabilities(): GatewayCapabilities
    {
        $currencies = array_values(array_filter(array_map(
            static fn (string $c): string => strtoupper(trim($c)),
            explode(',', (string) ($this->params['currencies'] ?? ''))
        ), static fn (string $c): bool => (bool) preg_match('/^[A-Z]{3}$/', $c)));

        return new GatewayCapabilities(true, false, false, false, true, $currencies === [] ? null : $currencies);
    }

    public function configurationErrors(): array
    {
        $errors = [];

        foreach (['bank_name' => 'PLG_JSMPAYMENT_BANK_ERR_BANK_NAME', 'account_name' => 'PLG_JSMPAYMENT_BANK_ERR_ACCOUNT_NAME', 'account_number' => 'PLG_JSMPAYMENT_BANK_ERR_ACCOUNT_NUMBER'] as $key => $error) {
            if (trim((string) ($this->params[$key] ?? '')) === '') {
                $errors[] = $error;
            }
        }

        return $errors;
    }

    public function createPayment(PaymentContext $payment): PaymentInstruction
    {
        if ($this->configurationErrors() !== []) {
            throw new GatewayException('Bank transfer is not configured');
        }

        $hours = max(1, min(720, (int) ($this->params['transfer_hours'] ?? 48)));

        return new PaymentInstruction(
            PaymentInstruction::INSTRUCTIONS,
            null,
            null,
            $payment->now->modify('+' . $hours . ' hours'),
            array_filter([
                'bank_name'      => trim((string) $this->params['bank_name']),
                'branch'         => trim((string) ($this->params['branch'] ?? '')),
                'account_name'   => trim((string) $this->params['account_name']),
                'account_number' => trim((string) $this->params['account_number']),
                'amount'         => $payment->amount->toDecimal(),
                'currency'       => $payment->amount->currency,
                'reference'      => $payment->paymentNumber,
                'instructions'   => trim((string) ($this->params['instructions'] ?? '')),
            ], static fn (string $v): bool => $v !== '')
        );
    }

    public function verifyPayment(PaymentContext $payment): VerificationResult
    {
        return VerificationResult::manual();
    }

    public function handleWebhook(WebhookRequest $request): WebhookEvent
    {
        throw new WebhookRejectedException('Bank transfer has no provider notifications');
    }

    public function refund(RefundRequest $refund): RefundResult
    {
        throw new GatewayException('Bank transfer refunds are made outside JSM and recorded by an administrator');
    }
}
