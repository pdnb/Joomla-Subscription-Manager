<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;


/**
 * A gateway that can save a payment method during checkout and charge it later without the payer
 * (automatic renewal). Gateways without this capability use the manual renewal workflow: JSM issues a renewal
 * order and the member pays it.
 *
 * capabilities()->recurring must be true for JSM to use it; a gateway may implement the interface and still
 * report false when the administrator has not enabled saving payment methods.
 */
interface RecurringGatewayInterface extends PaymentGatewayInterface
{
    /**
     * Charges the saved method off-session. Declines are a result (Failed / RequiresAction), not an exception.
     *
     * @throws GatewayException on transport or provider errors whose outcome is unknown; the caller retries with
     *                          the same idempotency key
     */
    public function chargeSaved(SavedMethodCharge $charge): ChargeResult;
}
