<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;


/** Outcome of a merchant-initiated charge of a saved payment method. */
enum ChargeStatus: string
{
    /** Money taken; verify amount and apply. */
    case Succeeded = 'succeeded';
    /** Accepted but not final; the payment is reconciled later (webhook or next run). */
    case Processing = 'processing';
    /** Refused by the provider or the issuer. */
    case Failed = 'failed';
    /** The payer must authenticate or act; automatic charging cannot complete it. */
    case RequiresAction = 'requires_action';
}
