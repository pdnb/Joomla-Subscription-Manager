<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\DonationLimits;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\OrderStatus;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ThaiTaxId;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Pdf\PdfDocument;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * One-off donations. A donation is an order of type 'donation' without an order line, plus a row in
 * #__jsm_donations that keeps what the donor typed. Paying it goes through PaymentService like any order.
 */
final class DonationService
{
    /** Donations are taken in one currency, whatever the site's default for plans is. */
    public const CURRENCY = 'USD';

    private const MAX_ADDRESS_LINES = 5;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly Settings $settings
    ) {
    }

    public function limits(): DonationLimits
    {
        return DonationLimits::of($this->settings->donationMin, $this->settings->donationMax, $this->settings->donationPresets, self::CURRENCY);
    }

    /** @return list<object> the payment methods a donor may choose now; empty means donations cannot be made */
    public function methods(): array
    {
        if (!$this->settings->donationsEnabled) {
            return [];
        }

        return $this->payments->availableMethods((object) ['order_type' => OrderType::Donation->value, 'currency' => self::CURRENCY]);
    }

    /** Why nobody can donate, as a language key for staff; null when donations work. */
    public function unavailableReason(): ?string
    {
        if (!$this->settings->donationsEnabled) {
            return 'COM_JSM_DONATIONS_WARNING_DISABLED';
        }

        if ($this->methods() !== []) {
            return null;
        }

        foreach ($this->payments->methods() as $method) {
            if ($method->usable && \in_array($method->plugin, $this->settings->donationMethods, true)) {
                return 'COM_JSM_DONATIONS_WARNING_CURRENCY';
            }
        }

        return 'COM_JSM_DONATIONS_WARNING_NO_METHOD';
    }

    /**
     * Creates the pending donation order. The donor's own earlier donation orders that nothing is paying are
     * cancelled, so abandoned attempts do not pile up.
     *
     * @return int order id
     * @throws ValidationException|StateConflictException
     */
    public function place(Buyer $buyer, DonationInput $input): int
    {
        $methods = $this->methods();

        if ($methods === []) {
            throw new StateConflictException('COM_JSM_ERROR_DONATIONS_UNAVAILABLE');
        }

        $data    = $this->validate($input, array_map(static fn (object $m): string => (string) $m->plugin, $methods));
        $userId  = $buyer->userId;
        $type    = OrderType::Donation->value;
        $pending = OrderStatus::Pending->value;
        $earlier = array_map('intval', $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_orders'))
                ->where([
                    $this->db->quoteName('user_id') . ' = :uid',
                    $this->db->quoteName('order_type') . ' = :type',
                    $this->db->quoteName('status') . ' = :status',
                ])
                ->bind(':uid', $userId, ParameterType::INTEGER)
                ->bind(':type', $type)
                ->bind(':status', $pending)
                ->order($this->db->quoteName('id'))
        )->loadColumn());

        return $this->tx->run(function () use ($buyer, $data, $earlier): int {
            // Lock them all before looking for payments, so none can start in between.
            $open = [];

            foreach ($earlier as $id) {
                if ($this->tx->lock('#__jsm_orders', $id)?->status === OrderStatus::Pending->value) {
                    $open[] = $id;
                }
            }

            foreach ($open as $id) {
                if (!$this->orders->hasPaymentInFlight($id)) {
                    $this->orders->close($id, OrderStatus::Cancelled, AuditLogService::ACTOR_USER, $buyer->userId, 'replaced by a new donation');
                }
            }

            $amount  = $data['amount'];
            $orderId = $this->orders->createDonation($buyer->userId, $amount, $buyer->ipAddress);
            $row     = (object) [
                'order_id'      => $orderId,
                'user_id'       => $buyer->userId,
                'donor_name'    => $data['name'],
                'donor_country' => $data['country'],
                'tax_id'        => $data['tax_id'],
                'address'       => $data['address'],
                'amount'        => $amount->toDecimal(),
                'currency'      => $amount->currency,
                'created'       => $this->clock->now()->format(DateRange::DB_FORMAT),
            ];
            $this->db->insertObject('#__jsm_donations', $row, 'id');

            // Personal details stay out of the audit log: the donation row holds them.
            $this->audit->record('donation.placed', 'donation', (int) $row->id, AuditLogService::ACTOR_USER, $buyer->userId, null, [
                'order_id' => $orderId,
                'amount'   => $amount->toDecimal(),
                'currency' => $amount->currency,
                'country'  => $data['country'],
            ]);

            return $orderId;
        });
    }

    /** The donation behind an order, or null. */
    public function forOrder(int $orderId): ?object
    {
        return $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_donations'))
                ->where($this->db->quoteName('order_id') . ' = :id')->bind(':id', $orderId, ParameterType::INTEGER)
        )->loadObject() ?: null;
    }

    /**
     * Everything typed for the receipt must be text the PDF writer can print (see PdfDocument::isPrintable()).
     *
     * @param list<string> $methods
     * @return array{amount: Money, name: string, country: string, tax_id: string, address: string}
     * @throws ValidationException
     */
    private function validate(DonationInput $input, array $methods): array
    {
        $errors = [];
        $amount = null;

        try {
            $limits = $this->limits();
            $amount = $limits->parse($input->amount);
            $limits->assertAmount($amount);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }

        $name = trim(preg_replace('/\s+/', ' ', $input->name) ?? '');

        if ($name === '' || mb_strlen($name) > 255) {
            $errors['name'] = 'COM_JSM_ERROR_DONATION_NAME';
        } elseif (!PdfDocument::isPrintable($name)) {
            $errors['name'] = 'COM_JSM_ERROR_DONATION_NAME_CHARACTERS';
        }

        $country = strtoupper(trim($input->country));

        if (!Countries::exists($country)) {
            $errors['country'] = 'COM_JSM_ERROR_DONATION_COUNTRY';
        }

        $taxId = '';

        if ($country === 'TH') {
            $taxId = preg_replace('/[\s-]+/', '', $input->taxId) ?? '';

            if (!ThaiTaxId::isValid($taxId)) {
                $errors['tax_id'] = 'COM_JSM_ERROR_DONATION_TAX_ID';
            }
        }

        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $input->address) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        $address = implode("\n", $lines);

        if ($lines === [] || \count($lines) > self::MAX_ADDRESS_LINES || mb_strlen($address) > 500) {
            $errors['address'] = 'COM_JSM_ERROR_DONATION_ADDRESS';
        } elseif (!PdfDocument::isPrintable(implode(' ', $lines))) {
            $errors['address'] = 'COM_JSM_ERROR_DONATION_ADDRESS_CHARACTERS';
        }

        if (!\in_array($input->method, $methods, true)) {
            $errors['method'] = 'COM_JSM_ERROR_PAYMENT_METHOD_UNAVAILABLE';
        }

        if ($errors !== [] || $amount === null) {
            throw new ValidationException($errors);
        }

        return ['amount' => $amount, 'name' => $name, 'country' => $country, 'tax_id' => $taxId, 'address' => $address];
    }
}
